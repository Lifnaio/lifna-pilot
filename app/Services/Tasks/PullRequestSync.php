<?php

namespace App\Services\Tasks;

use App\Jobs\LearnFromMergedTask;
use App\Models\JiraProjectLink;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskRepository;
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
        $tasks = Task::forGitHubPullRequest($githubRepositoryId, $number);

        foreach ($tasks as $task) {
            $this->finish($task, $merged, $mergedAt ? Carbon::parse($mergedAt) : now(), $by);
        }

        return $tasks->count();
    }

    /** Called for a pull_request "ready_for_review" or "converted_to_draft" webhook. Returns the number of tasks updated. */
    public function draftChanged(int $githubRepositoryId, int $number, bool $draft): int
    {
        return Task::forGitHubPullRequest($githubRepositoryId, $number)->each(fn (Task $task) => $task->update(['pull_request_draft' => $draft]))->count();
    }

    /** Looks the pull request up on GitHub at most every couple of minutes per task. */
    /**
     * Holds off the next check for a short while. Just after a message is sent the chat refreshes
     * itself until the agent replies, and that refresh runs the check without keeping the page waiting.
     */
    public function postpone(Task $task): void
    {
        foreach ($task->legs() as $leg) {
            Cache::put($this->checkKey($leg), true, now()->addSeconds(self::POSTPONE_SECONDS));
        }
    }

    /** One check per pull request, so each repository of a task is looked up on its own. */
    private function checkKey(Task $task): string
    {
        return "pilot:pr-check:{$task->id}".($task->leg ? ":{$task->leg->project_repository_id}" : '');
    }

    public function refresh(Task $task): void
    {
        $legs = $task->legs();

        if ($legs->count() > 1) {
            $legs->each(fn (Task $leg) => $this->refresh($leg));

            return;
        }

        $task = $legs->first();

        if (! $task->hasOpenPullRequest() || ! $task->repository || (! $task->repository->isGitLab() && ! $this->github->isConfigured())) {
            return;
        }

        if (! Cache::add($this->checkKey($task), true, now()->addMinutes(2))) {
            return;
        }

        try {
            $this->follow($task, $this->read($task));
        } catch (Throwable $e) {
            // Only a convenience check; the page must still load if the provider is slow or down.
            Log::info('Pull request check failed', ['task_id' => $task->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Looks again now, however recently Pilot last did, for when someone has just put something right on GitHub.
     * Returns whether every open pull request's checks can be read.
     */
    public function recheck(Task $task): bool
    {
        foreach ($task->legs() as $leg) {
            Cache::forget($this->checkKey($leg));
        }

        $this->refresh($task);

        return $task->fresh()->openLegs()->every(fn (Task $leg) => $leg->checks_state !== Task::CHECKS_UNREADABLE);
    }

    /** An account accepted new permissions for the GitHub App, so checks it refused before may be readable now. */
    public function permissionsAccepted(int $installationId): void
    {
        if ($installationId === 0) {
            return;
        }

        $onInstallation = fn ($repository) => $repository->whereHas('installation', fn ($installation) => $installation->where('installation_id', $installationId));

        Task::query()->whereNotIn('status', Task::FINISHED)->whereHas('project')
            ->where(fn ($query) => $query
                ->where(fn ($own) => $own->where('checks_state', Task::CHECKS_UNREADABLE)->whereHas('repository', $onInstallation))
                ->orWhereIn('id', TaskRepository::query()->where('checks_state', Task::CHECKS_UNREADABLE)->whereHas('repository', $onInstallation)->select('task_id')))
            ->get()->each(fn (Task $task) => $this->recheck($task));
    }

    /**
     * Asks GitHub or GitLab about every open pull request of a task right now, and brings the task in line with the
     * answers. Unlike refresh(), it never skips a recent check and never carries on when one can't be read.
     *
     * @return string|null what stops these pull requests being reviewed, in words for the reviewer, or null when nothing does
     *
     * @throws PullRequestUnavailable when any of them can't be read, or doesn't say which commit it is at
     */
    public function verify(Task $task): ?string
    {
        $blocked = null;
        $legs = $task->openLegs();

        if ($legs->isEmpty()) {
            return 'There is no open pull request to review.';
        }

        foreach ($legs as $leg) {
            $pr = null;

            try {
                if ($leg->repository && ($leg->repository->isGitLab() || $this->github->isConfigured())) {
                    $pr = $this->read($leg);
                }
            } catch (Throwable $e) {
                Log::info('Pull request could not be verified', ['task_id' => $task->id, 'error' => $e->getMessage()]);
            }

            if (! $pr || ($pr['state'] !== 'closed' && $pr['state'] !== 'merged' && blank($pr['head_sha']))) {
                throw new PullRequestUnavailable($leg);
            }

            // Recorded first, so the task has the real commit even if reading its checks fails next.
            if (filled($pr['head_sha']) && $leg->checks_sha !== $pr['head_sha']) {
                $leg->update(['checks_sha' => $pr['head_sha'], ...($leg->repository->isGitLab() ? [] : ['checks_state' => Task::CHECKS_PENDING, 'checks_failing' => null])]);
            }

            $this->follow($leg, $pr);
            $problem = match (true) {
                in_array($pr['state'], ['closed', 'merged'], true) => 'has been merged or closed',
                $pr['mergeable'] === false => 'has merge conflicts to resolve first',
                $pr['checks_failed'] ?? false => 'has a failing pipeline',
                default => null,
            };
            $blocked ??= $problem === null ? null : PullRequestUnavailable::nameOf($leg)." {$problem}.";
        }

        return $blocked;
    }

    /** @return array<string, mixed>|null the pull or merge request as its provider describes it, or null when it is gone */
    private function read(Task $task): ?array
    {
        $repository = $task->repository->loadMissing('installation');

        return $repository->isGitLab()
            ? $this->gitlab->mergeRequest($this->gitlabRepositories->connection($repository), $repository->gitlab_project_id, $task->pull_request_number)
            : $this->github->pullRequest((int) $repository->installation->installation_id, $repository->full_name, $task->pull_request_number);
    }

    /** @param  array<string, mixed>|null  $pr */
    private function follow(Task $task, ?array $pr): void
    {
        $repository = $task->repository;

        if ($repository->isGitLab()) {
            $this->followMergeRequest($task, $pr);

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
            Cache::forget($this->checkKey($task));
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
        $tasks = Task::query()->whereNotIn('status', Task::FINISHED)
            ->where(fn ($query) => $query->where(fn ($own) => $own->whereNotNull('pull_request_number')->whereNotNull('branch'))->orWhere('open_pull_requests', '>', 0))
            ->whereHas('project')->get();

        $tasks->each(fn (Task $task) => $this->refresh($task));

        return $tasks->count();
    }

    /**
     * Merge conflicts are left to people on GitLab, so only merging, closing and new commits are picked up.
     *
     * @param  array<string, mixed>|null  $mergeRequest
     */
    private function followMergeRequest(Task $task, ?array $mergeRequest): void
    {
        if ($mergeRequest && in_array($mergeRequest['state'], ['merged', 'closed'], true)) {
            $merged = $mergeRequest['state'] === 'merged';
            $this->finish($task, $merged, $merged && $mergeRequest['merged_at'] ? Carbon::parse($mergeRequest['merged_at']) : now(), $mergeRequest['merged_by']);

            return;
        }

        if ($mergeRequest) {
            $this->rememberDraft($task, $mergeRequest['draft']);

            // Reviews and test results belong to a commit, on GitLab as on GitHub.
            if (filled($mergeRequest['head_sha']) && $task->checks_sha !== $mergeRequest['head_sha']) {
                $task->update(['checks_sha' => $mergeRequest['head_sha']]);
            }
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
        // Set when this was one repository's pull request and the task is still waiting for others.
        $remaining = null;

        $finished = DB::transaction(function () use ($task, $merged, $at, $by, &$remaining): bool {
            $whole = Task::query()->lockForUpdate()->find($task->id);
            $fresh = $task->leg ? $task->fresh() : $whole;

            if (! $whole || ! $fresh || $fresh->pull_request_number === null || in_array($fresh->status, Task::FINISHED, true)) {
                return false;
            }

            // Nothing is left to do once merged, so it leaves the task list; it can still be restored. A workflow
            // that tests after merging keeps the task open until its tester records a pass.
            // Merged on GitHub before the testing its workflow required had passed on the latest commit: Pilot can't stop
            // that, so it says so and keeps the task open until a pass, as if the workflow tested after merging.
            $readiness = app(MergeReadiness::class);
            $bypassed = $merged && $readiness->requiresTestingFirst($whole) && ! $readiness->passedOnLatest($whole);
            $testsAfterMerge = $merged && (($whole->testsAfterMerge() && $whole->testing_passed_at === null) || $bypassed);
            if ($bypassed) {
                $whole->update(['merged_before_testing_at' => $whole->merged_before_testing_at ?? now(), 'testing_passed_at' => null]);
            }
            // Somebody still has a comment on the ticket to read, so the task waits for that before it leaves the list.
            $unread = $merged && $whole->jira_comment_message_id !== null;
            $fresh->update([
                'status' => $merged ? Task::STATUS_MERGED : Task::STATUS_PR_CLOSED,
                'merged_at' => $merged ? $at : null,
                'archived_at' => $merged && ! $testsAfterMerge && ! $unread ? ($whole->archived_at ?? now()) : $whole->archived_at,
            ]);

            $who = $by ? " by @{$by}" : '';
            $gitlab = $fresh->repository?->isGitLab() ?? false;
            $name = $gitlab ? "Merge request !{$fresh->pull_request_number}" : "Pull request #{$fresh->pull_request_number}";
            $closesIssue = $merged && in_array($fresh->source, [Task::SOURCE_GITHUB_ISSUE, Task::SOURCE_GITLAB_ISSUE], true) && $fresh->repository?->close_issue_on_merge;

            if ($task->leg) {
                $whole->refresh();
                $name .= " in {$fresh->repository->full_name}";
                $done = in_array($whole->status, Task::FINISHED, true);
                $remaining = $done ? null : $whole->openLegs()->map(fn (Task $leg) => $leg->repository->full_name)->all();
                $next = $merged ? $whole->openLegs()->first() : null;

                $body = match (true) {
                    $merged && $done && $bypassed => "{$name} was merged{$who}. Every pull request for this task has now merged, but its workflow needed testing to pass on the latest commit first, and it hadn't. Pilot keeps the task open until someone tests it on the live site and records a pass. Hand it to a tester from Task details.",
                    $merged && $done && $testsAfterMerge => "{$name} was merged{$who}. Every pull request for this task has now merged. Its workflow tests after merging, so the task stays open until someone records a pass. Hand it to a tester from Task details.",
                    $merged && $done && $unread => "{$name} was merged{$who}. Every pull request for this task has now merged. A comment on {$whole->external_id} still needs reading, so the task stays in the list until someone deals with it.",
                    $merged && $done => "{$name} was merged{$who}. Every pull request for this task has now merged, so the task is done and Pilot has archived it. You can restore it from this page.",
                    $merged && $remaining !== [] => "{$name} was merged{$who}. The task stays open until the rest have merged: ".implode(', ', $remaining).'.'
                        .($next ? " Next in the merge order is {$next->repository->full_name}." : ''),
                    $merged => "{$name} was merged{$who}. Another of this task's pull requests was closed without merging, so the task stays open. Reopen that one, or carry on in the chat.",
                    default => "{$name} was closed without merging{$who}. The task can't finish without it. Reopen it on ".($gitlab ? 'GitLab' : 'GitHub').', or carry on in the chat to try a different approach.',
                };
                $archived = $merged && $done && ! $testsAfterMerge && ! $unread;
            } else {
                $done = true;
                $archived = $merged && ! $testsAfterMerge && ! $unread;
                $body = $merged
                    ? ($bypassed
                        ? "{$name} was merged{$who} before testing passed on the latest commit, which this task's workflow requires first. Pilot can't undo a merge, so it keeps the task open until someone tests it on the live site and records a pass. Hand it to a tester from Task details."
                        : ($testsAfterMerge
                        ? "{$name} was merged{$who}. This task's workflow tests after merging, so it stays open until someone records a pass. Hand it to a tester from Task details."
                        : ($unread
                        ? "{$name} was merged{$who}. A comment on {$whole->external_id} still needs reading, so the task stays in the list until someone deals with it."
                        : "{$name} was merged{$who}. This task is done, so Pilot has archived it. You can restore it from this page.")))
                        .($closesIssue ? ($gitlab ? " GitLab closes {$fresh->external_id} because the merge request said so." : " GitHub closes {$fresh->external_id} because the pull request said so.") : '')
                    : "{$name} was closed without merging{$who}. Reopen it on ".($gitlab ? 'GitLab' : 'GitHub').', or carry on in the chat to try a different approach.';
            }

            $whole->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => $body]);

            $this->audit->record($whole->project->organisation, null, $merged ? 'task.merged' : 'task.pull_request_closed', $whole, array_filter([
                'pull_request' => $fresh->pull_request_number,
                'repository' => $task->leg ? $fresh->repository->full_name : null,
                'by' => $by,
                'task_finished' => $task->leg ? ($done ? 'yes' : 'no') : null,
            ]));

            if ($archived) {
                $this->audit->record($whole->project->organisation, null, 'task.archived', $whole, ['title' => $whole->title, 'automatic' => true]);
            }
            if ($bypassed && $done) {
                $this->audit->record($whole->project->organisation, null, 'task.merged_before_testing', $whole, ['pull_request' => $fresh->pull_request_number, 'by' => $by]);
            }

            return true;
        });

        // With several repositories the ticket moves on, and the task is learned from, only when the last one has merged.
        if ($finished && $merged && $task->leg && Task::query()->whereKey($task->id)->value('status') !== Task::STATUS_MERGED) {
            return;
        }

        if ($finished && $merged) {
            $this->followThrough->reached($task, JiraProjectLink::STAGE_MERGED);
            // Screenshots are kept only while the task is open. A pull request closed without merging can
            // still be picked up again in the chat, so those keep theirs.
            $this->images->removeFor($task);
            app(ChatFiles::class)->removeFor($task);
            app(TaskDesigns::class)->removeFor($task);

            if (RepositoryNotes::enabled()) {
                LearnFromMergedTask::dispatchAfterResponse($task);
            }
        }
    }
}
