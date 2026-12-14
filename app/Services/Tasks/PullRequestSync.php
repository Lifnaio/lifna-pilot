<?php

namespace App\Services\Tasks;

use App\Models\JiraProjectLink;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Services\AuditLogger;
use App\Services\GitHub\GitHubApp;
use App\Services\Jira\JiraFollowThrough;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Keeps a task in step with its pull request: merged means done, closed without merging means
 * stopped. GitHub tells Pilot by webhook; viewing a task also checks, in case a webhook was missed.
 */
class PullRequestSync
{
    public function __construct(
        private readonly GitHubApp $github,
        private readonly AuditLogger $audit,
        private readonly JiraFollowThrough $followThrough,
        private readonly PullRequestFeedback $feedback,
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

    /** Looks the pull request up on GitHub at most every couple of minutes per task. */
    public function refresh(Task $task): void
    {
        if (! $task->hasOpenPullRequest() || ! $task->repository || ! $this->github->isConfigured()) {
            return;
        }

        if (! Cache::add("pilot:pr-check:{$task->id}", true, now()->addMinutes(2))) {
            return;
        }

        $repository = $task->repository()->with('installation')->first();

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

        if (! $pr || ! $pr['head_sha']) {
            return;
        }

        if ($pr['mergeable'] === false) {
            // GitHub sends no pull request event when the base branch moves, so conflicts are noticed here.
            $this->feedback->conflicts($task, $pr['head_sha'], $pr['base_ref'] ?? $repository->pullRequestBase());
        }

        // Checks are read here too, so the task shows failures even when no webhook arrives.
        $this->feedback->checkHead($task, $pr['head_sha']);
    }

    /** Checks every open pull request Pilot opened, for merges and conflicts nobody has looked at. Returns how many were checked. */
    public function refreshOpen(): int
    {
        $tasks = Task::query()->whereNotNull('pull_request_number')->whereNotNull('branch')->whereNotIn('status', Task::FINISHED)->get();

        $tasks->each(fn (Task $task) => $this->refresh($task));

        return $tasks->count();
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
            ]);

            $who = $by ? " by @{$by}" : '';
            $closesIssue = $merged && $fresh->source === Task::SOURCE_GITHUB_ISSUE && $fresh->repository?->close_issue_on_merge;

            $fresh->messages()->create([
                'role' => TaskMessage::ROLE_ASSISTANT,
                'status' => TaskMessage::STATUS_COMPLETE,
                'body' => $merged
                    ? "Pull request #{$fresh->pull_request_number} was merged{$who}. This task is done."
                        .($closesIssue ? " GitHub closes {$fresh->external_id} because the pull request said so." : '')
                    : "Pull request #{$fresh->pull_request_number} was closed without merging{$who}. Reopen it on GitHub, or carry on in the chat to try a different approach.",
            ]);

            $this->audit->record($fresh->project->organisation, null, $merged ? 'task.merged' : 'task.pull_request_closed', $fresh, array_filter([
                'pull_request' => $fresh->pull_request_number,
                'by' => $by,
            ]));

            return true;
        });

        if ($finished && $merged) {
            $this->followThrough->reached($task, JiraProjectLink::STAGE_MERGED);
        }
    }
}
