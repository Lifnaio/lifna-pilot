<?php

namespace App\Services\Tasks;

use App\Models\AuditEvent;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\GitHub\GitHubApp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * What people do about a failing check their task didn't cause, such as a security warning for a package it never
 * touched: ignore it on this commit, with a reason, or hand it to a task of its own (decision A96). Neither changes
 * anything on GitHub, which still shows the check as failing and applies its own merge rules.
 */
class IgnoredChecks
{
    public function __construct(
        private readonly GitHubApp $github,
        private readonly TaskService $tasks,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Ignores every check failing on one repository's pull request, for the commit the person was looking at.
     *
     * @param  Task  $leg  the task, or its leg in one of several repositories
     */
    public function ignore(Task $leg, User $actor, string $sha, string $reason): void
    {
        // Read now: a check that failed since the page loaded must not be ignored by someone who never saw it.
        $names = $this->failingNow($leg, $sha);

        DB::transaction(function () use ($leg, $actor, $sha, $reason, $names): void {
            $leg = $this->locked($leg);

            if ($leg->checks_state !== Task::CHECKS_FAILING || $leg->checks_sha !== $sha || $leg->checks_failing !== Task::failingLabel($names)) {
                throw new InvalidArgumentException('The checks have changed since you opened this page. Look at them again first.');
            }

            $leg->update(['checks_state' => Task::CHECKS_IGNORED, 'checks_ignored' => [
                'sha' => $sha, 'names' => $names, 'reason' => $reason, 'by' => $actor->id, 'at' => now()->toIso8601String(),
            ]]);
            $this->say($leg, "{$actor->name} chose to ignore the failing checks on `".substr($sha, 0, 7).'`'.$this->where($leg).", so Pilot won't fix them in this task.\n\n**Reason:** {$reason}");
            $this->audit->record($leg->project->organisation, $actor, 'task.checks_ignored', $leg, [
                'pull_request' => $leg->pull_request_number, 'repository' => $leg->repository->full_name, 'commit' => $sha, 'checks' => $names, 'reason' => $reason,
            ]);
        });
    }

    public function stopIgnoring(Task $leg, User $actor): void
    {
        DB::transaction(function () use ($leg, $actor): void {
            $leg = $this->locked($leg);

            if ($leg->checks_state !== Task::CHECKS_IGNORED) {
                throw new InvalidArgumentException('No failing check is being ignored there.');
            }

            $leg->update(['checks_state' => Task::CHECKS_FAILING, 'checks_ignored' => null]);
            $this->say($leg, "{$actor->name} stopped ignoring the failing checks".$this->where($leg).'.');
            $this->audit->record($leg->project->organisation, $actor, 'task.checks_ignore_removed', $leg, [
                'pull_request' => $leg->pull_request_number, 'repository' => $leg->repository->full_name, 'commit' => $leg->checks_sha,
            ]);
        });
    }

    /**
     * Starts a task of its own for the failure, on that repository only. What the checks said goes with it as untrusted
     * GitHub activity, never as part of the request.
     */
    public function followUp(Task $leg, User $actor): Task
    {
        return DB::transaction(function () use ($leg, $actor): Task {
            $leg = $this->locked($leg);

            if (! in_array($leg->checks_state, [Task::CHECKS_FAILING, Task::CHECKS_IGNORED], true)) {
                throw new InvalidArgumentException('The checks aren\'t failing any more.');
            }

            if ($this->openFollowUp($leg) !== null) {
                throw new InvalidArgumentException('A follow-up task for these checks has already been started.');
            }

            $next = $this->tasks->create($leg->project, $actor, Str::limit("Follow up failing checks: {$leg->title}", 200, ''),
                "Checks fail on [pull request #{$leg->pull_request_number}]({$leg->pull_request_url}) for \"{$leg->title}\", and the team wants that dealt with here instead of there. Find the cause and plan a fix as a new pull request. If only that pull request's own change can cause it, say so instead of planning one.",
                $leg->repository, about: $this->report($leg));

            $this->say($leg, "{$actor->name} started a follow-up task for the failing checks".$this->where($leg).": [{$next->title}](".route('projects.tasks.show', [$next->project_id, $next]).').');
            $this->audit->record($leg->project->organisation, $actor, 'task.follow_up_started', $leg, [
                'task_id' => $next->id, 'repository' => $leg->repository->full_name, 'checks' => $leg->checks_failing,
            ]);

            return $next;
        });
    }

    /** The unfinished task already started for the checks failing now and that this person can open. */
    public function openFollowUp(Task $leg): ?Task
    {
        $ids = $this->followUpIds($leg);

        return $ids === [] ? null : Task::query()->whereKey($ids)->openWork()->notArchived()->latest('id')->first();
    }

    /** @return list<int> */
    private function followUpIds(Task $leg): array
    {
        return AuditEvent::query()->where('subject_type', $leg->getMorphClass())->where('subject_id', $leg->id)
            ->where('action', 'task.follow_up_started')->get()
            ->filter(fn (AuditEvent $event) => ($event->metadata['repository'] ?? null) === $leg->repository?->full_name && ($event->metadata['checks'] ?? null) === $leg->checks_failing)
            ->map(fn (AuditEvent $event) => (int) $event->metadata['task_id'])->values()->all();
    }

    /** What Pilot reported about this commit's checks, under an id that no rule about a task's own checks matches (A17). */
    private function report(Task $leg): TaskMessage
    {
        $report = $leg->messages()->where('source', TaskMessage::SOURCE_GITHUB)->where('external_id', 'checks:'.$leg->checks_sha)->first();

        return new TaskMessage([
            'source' => TaskMessage::SOURCE_GITHUB,
            'external_id' => 'failed-checks:'.$leg->checks_sha,
            // Pilot's own closing note is about the workflow of the task it came from.
            'body' => $report ? Str::before((string) $report->body, "\n\n".PullRequestFeedback::LEFT_TO_PEOPLE) : "**Checks failed** on [pull request #{$leg->pull_request_number}]({$leg->pull_request_url}): {$leg->checks_failing}",
        ]);
    }

    /** @return list<string> */
    private function failingNow(Task $leg, string $sha): array
    {
        if (! $leg->repository?->installation || $leg->repository->isGitLab()) {
            throw new InvalidArgumentException('Pilot can only ignore checks on GitHub pull requests it can read.');
        }

        try {
            $runs = $this->github->checkRuns((int) $leg->repository->installation->installation_id, $leg->repository->full_name, $sha);
        } catch (Throwable $e) {
            Log::info('Could not read checks', ['task_id' => $leg->id, 'error' => $e->getMessage()]);

            throw new InvalidArgumentException('Pilot couldn\'t read the checks from GitHub just now. Try again in a minute.');
        }

        return PullRequestChecks::failedNames($runs);
    }

    private function locked(Task $leg): Task
    {
        $task = Task::lockRow($leg->id);

        if ($task->status !== Task::STATUS_PR_OPEN || $task->isArchived()) {
            throw new InvalidArgumentException('This pull request isn\'t waiting on its checks right now.');
        }

        if ($task->messages()->whereIn('status', [TaskMessage::STATUS_PENDING, TaskMessage::STATUS_QUEUED])->exists()) {
            throw new InvalidArgumentException('Wait for Pilot to finish what it\'s doing first.');
        }

        $fresh = $leg->leg ? $task->legIn($leg->project_repository_id) : $task;

        if (! $fresh?->hasOpenPullRequest() || ! $fresh->repository) {
            throw new InvalidArgumentException('That pull request isn\'t open any more.');
        }

        return $fresh;
    }

    private function say(Task $leg, string $body): void
    {
        $leg->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => $body]);
    }

    private function where(Task $leg): string
    {
        return $leg->leg ? " in {$leg->repository->full_name}" : '';
    }
}
