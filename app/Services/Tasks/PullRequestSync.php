<?php

namespace App\Services\Tasks;

use App\Jobs\LearnFromMergedTask;
use App\Models\JiraProjectLink;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Services\AuditLogger;
use App\Services\GitHub\GitHubApp;
use App\Services\GitLab\GitLabClient;
use App\Services\GitLab\GitLabProvider;
use App\Services\Jira\JiraFollowThrough;
use App\Services\Repositories\RepositoryNotes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Keeps a task in step with its pull request: merged means done, closed without merging means
 * stopped. GitHub tells Pilot by webhook; viewing a task also checks, in case a webhook was missed.
 * GitLab merge requests are only checked that way, since Pilot has no GitLab webhooks.
 */
class PullRequestSync
{
    public const POSTPONE_SECONDS = 30;

    public function __construct(
        private readonly GitHubApp $github,
        private readonly AuditLogger $audit,
        private readonly JiraFollowThrough $followThrough,
        private readonly PullRequestFeedback $feedback,
        private readonly GitLabClient $gitlab,
        private readonly GitLabProvider $gitlabRepositories,
        private readonly ChatImages $images,
    ) {}

    /** Called for a pull_request "closed" webhook. Returns the number of tasks updated. */
    public function closed(int $githubRepositoryId, int $number, bool $merged, ?string $mergedAt, ?string $by): int
    {
        // Any status short of finished: a follow-up plan may be in review or being written.
        $tasks = Task::query()
            ->whereNotIn('status', Task::FINISHED)
            ->where('pull_request_number', $number)
            ->whereHas('repository', fn ($q) => $q->where('github_repository_id', $githubRepositoryId))
            ->get();

        foreach ($tasks as $task) {
            $this->finish($task, $merged, $mergedAt ? Carbon::parse($mergedAt) : now(), $by);
        }

        return $tasks->count();
    }

    /** Called for a pull_request "ready_for_review" or "converted_to_draft" webhook. Returns the number of tasks updated. */
    public function draftChanged(int $githubRepositoryId, int $number, bool $draft): int
    {
        return Task::query()
            ->whereNotIn('status', Task::FINISHED)
            ->where('pull_request_number', $number)
            ->whereHas('repository', fn ($q) => $q->where('github_repository_id', $githubRepositoryId))
            ->update(['pull_request_draft' => $draft]);
    }

    /** Looks the pull request up on GitHub at most every couple of minutes per task. */
    /**
     * Holds off the next check for a short while. Just after a message is sent the chat refreshes
     * itself until the agent replies, and that refresh runs the check without keeping the page waiting.
     */
    public function postpone(Task $task): void
    {
        Cache::put("pilot:pr-check:{$task->id}", true, now()->addSeconds(self::POSTPONE_SECONDS));
    }

    public function refresh(Task $task): void
    {
        if (! $task->hasOpenPullRequest() || ! $task->repository || (! $task->repository->isGitLab() && ! $this->github->isConfigured())) {
            return;
        }

        if (! Cache::add("pilot:pr-check:{$task->id}", true, now()->addMinutes(2))) {
            return;
        }

        $repository = $task->repository()->with('installation')->first();

        if ($repository->isGitLab()) {
            $this->refreshMergeRequest($task, $repository);

            return;
        }

        try {
            $pr = $this->github->pullRequest((int) $repository->installation->installation_id, $repository->full_name, $task->pull_request_number);
        } catch (Throwable $e) {
            // Only a convenience check; the page must still load if GitHub is slow or down.
            Log::info('Pull request check failed', ['task_id' => $task->id, 'error' => $e->getMessage()]);

            return;
        }

        if ($pr && $pr['state'] === 'closed') {
            $this->finish($task, $pr['merged'], $pr['merged_at'] ? Carbon::parse($pr['merged_at']) : now(), $pr['merged_by']);

            return;
        }

        if (! $pr) {
            return;
        }

        // Upsun can be set to build previews only once a pull request is ready for review, so the task page says which it is.
        $this->rememberDraft($task, $pr['draft']);

        if (! $pr['head_sha']) {
            return;
        }

        if ($pr['mergeable'] === false) {
            // GitHub sends no pull request event when the base branch moves, so conflicts are noticed here.
            $base = $pr['base_ref'] ?? $repository->pullRequestBase();

            try {
                // So a failed attempt is tried again once the base branch has moved on.
                $baseSha = $this->github->branchHead((int) $repository->installation->installation_id, $repository->full_name, $base);
            } catch (Throwable) {
                $baseSha = null;
            }

            $this->feedback->conflicts($task, $pr['head_sha'], $base, $baseSha);
        } elseif ($pr['mergeable'] === null) {
            // GitHub is still working out whether it merges, and answers within seconds: look again
            // on the next visit rather than leaving conflicts unnoticed for the usual two minutes.
            Cache::forget("pilot:pr-check:{$task->id}");
        }

        // Checks are read here too, so the task shows failures even when no webhook arrives.
        $this->feedback->checkHead($task, $pr['head_sha']);

        // Reviews and comments too, so none are missed when GitHub doesn't send the webhook.
        $this->feedback->catchUp($task->refresh());
    }

    /** Checks every open pull request Pilot opened, for merges and conflicts nobody has looked at. Returns how many were checked. */
    public function refreshOpen(): int
    {
        // A deleted project's pull requests are left alone, so conflicts there are never resolved and pushed.
        $tasks = Task::query()->whereNotNull('pull_request_number')->whereNotNull('branch')->whereNotIn('status', Task::FINISHED)
            ->whereHas('project')->get();

        $tasks->each(fn (Task $task) => $this->refresh($task));

        return $tasks->count();
    }

    /** Merge conflicts are left to people on GitLab, so only merging and closing are picked up. */
    private function refreshMergeRequest(Task $task, ProjectRepository $repository): void
    {
        try {
            $mergeRequest = $this->gitlab->mergeRequest($this->gitlabRepositories->connection($repository), $repository->gitlab_project_id, $task->pull_request_number);
        } catch (Throwable $e) {
            Log::info('Merge request check failed', ['task_id' => $task->id, 'error' => $e->getMessage()]);

            return;
        }

        if ($mergeRequest && in_array($mergeRequest['state'], ['merged', 'closed'], true)) {
            $merged = $mergeRequest['state'] === 'merged';
            $this->finish($task, $merged, $merged && $mergeRequest['merged_at'] ? Carbon::parse($mergeRequest['merged_at']) : now(), $mergeRequest['merged_by']);

            return;
        }

        if ($mergeRequest) {
            $this->rememberDraft($task, $mergeRequest['draft']);
        }
    }

    private function rememberDraft(Task $task, bool $draft): void
    {
        if ($task->pull_request_draft !== $draft) {
            $task->update(['pull_request_draft' => $draft]);
        }
    }

    private function finish(Task $task, bool $merged, Carbon $at, ?string $by): void
    {
        $finished = DB::transaction(function () use ($task, $merged, $at, $by): bool {
            $fresh = Task::query()->lockForUpdate()->find($task->id);

            if (! $fresh || $fresh->pull_request_number === null || in_array($fresh->status, Task::FINISHED, true)) {
                return false;
            }

            $fresh->update([
                'status' => $merged ? Task::STATUS_MERGED : Task::STATUS_PR_CLOSED,
                'merged_at' => $merged ? $at : null,
                // Nothing is left to do once merged, so it leaves the task list; it can still be restored.
                'archived_at' => $merged ? ($fresh->archived_at ?? now()) : $fresh->archived_at,
            ]);

            $who = $by ? " by @{$by}" : '';
            $gitlab = $fresh->repository?->isGitLab() ?? false;
            $name = $gitlab ? "Merge request !{$fresh->pull_request_number}" : "Pull request #{$fresh->pull_request_number}";
            $closesIssue = $merged && in_array($fresh->source, [Task::SOURCE_GITHUB_ISSUE, Task::SOURCE_GITLAB_ISSUE], true) && $fresh->repository?->close_issue_on_merge;

            $fresh->messages()->create([
                'role' => TaskMessage::ROLE_ASSISTANT,
                'status' => TaskMessage::STATUS_COMPLETE,
                'body' => $merged
                    ? "{$name} was merged{$who}. This task is done, so Pilot has archived it. You can restore it from this page."
                        .($closesIssue ? ($gitlab ? " GitLab closes {$fresh->external_id} because the merge request said so." : " GitHub closes {$fresh->external_id} because the pull request said so.") : '')
                    : "{$name} was closed without merging{$who}. Reopen it on ".($gitlab ? 'GitLab' : 'GitHub').', or carry on in the chat to try a different approach.',
            ]);

            $this->audit->record($fresh->project->organisation, null, $merged ? 'task.merged' : 'task.pull_request_closed', $fresh, array_filter([
                'pull_request' => $fresh->pull_request_number,
                'by' => $by,
            ]));

            if ($merged) {
                $this->audit->record($fresh->project->organisation, null, 'task.archived', $fresh, ['title' => $fresh->title, 'automatic' => true]);
            }

            return true;
        });

        if ($finished && $merged) {
            $this->followThrough->reached($task, JiraProjectLink::STAGE_MERGED);
            // Screenshots are kept only while the task is open. A pull request closed without merging can
            // still be picked up again in the chat, so those keep theirs.
            $this->images->removeFor($task);

            if (RepositoryNotes::enabled()) {
                LearnFromMergedTask::dispatchAfterResponse($task);
            }
        }
    }
}
