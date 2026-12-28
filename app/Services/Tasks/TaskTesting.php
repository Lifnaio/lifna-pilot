<?php

namespace App\Services\Tasks;

use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskTestRun;
use App\Models\User;
use App\Notifications\TaskNeedsYouNotification;
use App\Notifications\TestingRequestedNotification;
use App\Services\AuditLogger;
use App\Services\Repositories\RepositoryAccess;
use App\Services\Workflows\WorkflowService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Testing inside Pilot (UAT): a task is handed to someone who tests the preview and records a pass or a fail against
 * the commits they tested. A fail goes back to the agent with the tester's note, so the task returns to Implement.
 * Whether testing comes before or after merging is the workflow's choice; merging itself always stays with people.
 * Testers are the people who may sign off UAT, the team's approvers and anyone chosen only to test (A93), and they must be
 * able to read every repository the task works on, checked before they are asked (decided 19 Dec).
 */
class TaskTesting
{
    public function __construct(
        private readonly RepositoryAccess $access,
        private readonly WorkflowService $workflows,
        private readonly TaskService $tasks,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Whether the task can be handed for testing now: 'before_merge', 'after_merge', or null when it can't (testing
     * is off in its workflow, there is nothing to test yet, someone is already testing it, or the latest commits passed).
     */
    public function readiness(Task $task): ?string
    {
        if ($task->isArchived() || $task->tester_id !== null || $task->isWaitingForPickup()) {
            return null;
        }

        $settings = $this->workflows->settingsFor($task);
        if (! $settings->uat || ! $settings->build) {
            return null;
        }

        $stage = match (true) {
            $settings->uatBeforeMerge && $task->status === Task::STATUS_PR_OPEN && $this->commitsSettled($task) => 'before_merge',
            $task->awaitsTestingAfterMerge() => 'after_merge',
            default => null,
        };

        return $stage !== null && ! $this->passedOn($task) ? $stage : null;
    }

    /**
     * Testing waits until no other commit is on its way: checks have finished and passed, and the whole plan is built, and nobody has to resolve
     * conflicts or answer requested changes first. A pass on a commit about to be replaced wouldn't count anyway.
     */
    private function commitsSettled(Task $task): bool
    {
        return ! in_array(app(MergeReadiness::class)->of($task), [MergeReadiness::UNBUILT, MergeReadiness::CONFLICTS, MergeReadiness::CHANGES], true)
            && $task->legs()->every(fn (Task $leg) => ! $leg->hasOpenPullRequest() || ! in_array($leg->checks_state, [Task::CHECKS_FAILING, Task::CHECKS_PENDING], true));
    }

    /**
     * Teammates who could test, the actor included, each with whether they can and why not.
     *
     * @return Collection<int, array{user: User, allowed: bool, note: string}>
     */
    public function candidates(Task $task): Collection
    {
        $organisation = $task->project->organisation;
        $repositories = $task->repositories->isNotEmpty() ? $task->repositories : collect([$task->repository])->filter();

        return $organisation->members()->orderBy('name')->get()
            ->map(function (User $user) use ($organisation, $repositories) {
                $missing = $repositories->first(fn ($repository) => ! $this->access->can($user, $repository));
                $signs = $organisation->canSignOffTesting($user);

                return [
                    'user' => $user,
                    'allowed' => $signs && $missing === null,
                    'note' => match (true) {
                        $user->membership?->role?->canReview() === false => 'Viewers can\'t sign off testing. An owner or admin can make them a reviewer',
                        ! $signs => 'Can\'t sign off testing yet. An owner or admin can turn it on under Members',
                        $missing !== null => "No access to {$missing->full_name}. Its administrators can grant it. Pilot can't.",
                        default => $user->membership?->role?->label() ?? 'On this team',
                    },
                ];
            })
            ->values();
    }

    /** @param  bool  $email  whether the tester is also emailed; they see the task under Needs you either way */
    public function request(Task $task, User $actor, User $tester, bool $email = true): TaskTestRun
    {
        if ($this->readiness($task) === null) {
            throw new InvalidArgumentException('This task isn\'t ready for testing right now.');
        }

        $candidate = $this->candidates($task)->first(fn (array $c) => $c['user']->is($tester));
        // Someone outside the team gets the same answer as someone who may not sign off, so ids can't be probed.
        if ($candidate === null) {
            throw new InvalidArgumentException('That person can\'t sign off testing on this team.');
        }
        if (! $candidate['allowed']) {
            throw new InvalidArgumentException($candidate['note'].'.');
        }

        $run = DB::transaction(function () use ($task, $actor, $tester, $email): TaskTestRun {
            // Two people asking at once choose one tester, so the ticket can't be handed to a second person either.
            if (Task::query()->whereKey($task->id)->lockForUpdate()->value('tester_id') !== null) {
                throw new InvalidArgumentException('Someone has just been asked to test this.');
            }

            $run = $task->testRuns()->create(['tester_id' => $tester->id, 'requested_by' => $actor->id, 'commits' => $this->commits($task)]);
            $task->update(['tester_id' => $tester->id]);
            if ($tester->id !== $task->created_by && ! $task->collaborators()->whereKey($tester->id)->exists()) {
                $task->collaborators()->attach($tester->id, ['added_by' => $actor->id]);
            }
            $this->audit->record($task->project->organisation, $actor, 'task.testing_requested', $task, ['tester_id' => $tester->id, 'commits' => $run->commits, 'email' => $email]);

            return $run;
        });

        if ($email && $tester->email_testing_requests && ! $tester->is($actor)) {
            try {
                $tester->notify(new TestingRequestedNotification($task, $actor));
            } catch (Throwable $e) {
                Log::warning('Could not email a tester', ['task_id' => $task->id, 'error' => $e->getMessage()]);
            }
        }

        return $run;
    }

    /** @param  list<array{text: string, done: bool}>|null  $steps  from TestSteps::ticked() */
    public function record(TaskTestRun $run, User $actor, bool $passed, ?string $note, ?array $steps = null): void
    {
        $task = $run->task;
        $note = trim((string) $note);

        if ($run->status !== TaskTestRun::STATUS_REQUESTED || $task->tester_id !== $run->tester_id) {
            throw new InvalidArgumentException('This test has already been recorded.');
        }
        if ($run->tester_id !== $actor->id) {
            throw new InvalidArgumentException('Only the person asked to test can record the result.');
        }
        if (! $passed && $note === '') {
            throw new InvalidArgumentException('Say what went wrong, so Pilot knows what to fix.');
        }

        // A result is for the commits that were tested. A newer push means the preview changed underneath them.
        if (! $task->isTestedOnLatest($run)) {
            DB::transaction(function () use ($run, $task): void {
                $run->update(['status' => TaskTestRun::STATUS_OUTDATED]);
                $task->update(['tester_id' => null]);
            });

            throw new InvalidArgumentException('Pilot pushed a newer commit after testing was asked for, so this result would be for older code. Ask for testing again on the latest commit.');
        }

        DB::transaction(function () use ($run, $task, $actor, $passed, $note, $steps): void {
            // A pass after merging was the last gate, so the task is done and tidied away like any merged task.
            $done = $passed && $task->awaitsTestingAfterMerge();
            $run->update(['status' => $passed ? TaskTestRun::STATUS_PASSED : TaskTestRun::STATUS_FAILED, 'note' => $note ?: null, 'steps' => $steps, 'recorded_at' => now()]);
            $task->update(['tester_id' => null, 'testing_passed_at' => $passed ? now() : null, ...($done ? ['archived_at' => $task->archived_at ?? now()] : [])]);
            $this->audit->record($task->project->organisation, $actor, $passed ? 'task.testing_passed' : 'task.testing_failed', $task, ['commits' => $run->commits]);

            if ($done) {
                $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE,
                    'body' => "{$actor->name} recorded a pass after merging, so this task is done and Pilot has archived it. You can restore it from this page."]);
                $this->audit->record($task->project->organisation, null, 'task.archived', $task, ['title' => $task->title, 'automatic' => true]);
            }
        });

        if ($passed) {
            $task->touch();

            return;
        }

        // A failed test is a failure on the owner's task (decided 21 Dec), so they hear about it under that switch.
        $owner = $task->creator;
        if ($owner && ! $owner->is($actor) && $owner->email_failures && $task->involves($owner) && $this->access->canSeeTask($owner, $task)) {
            try {
                $owner->notify(new TaskNeedsYouNotification($task, 'Testing failed'));
            } catch (Throwable $e) {
                Log::warning('Could not email the owner about a failed test', ['task_id' => $task->id, 'error' => $e->getMessage()]);
            }
        }

        // The fail goes to the agent as the tester's own message, so the next plan answers it.
        $body = "Testing failed on {$run->commitLabel()}.\n\n{$note}";
        try {
            $this->tasks->sendMessage($task->fresh(), $actor, $body);
        } catch (InvalidArgumentException) {
            // The agent is busy: the note still lands in the chat, and the next reply reads it.
            $task->messages()->create(['user_id' => $actor->id, 'role' => TaskMessage::ROLE_USER, 'body' => $body]);
        }
    }

    /** The latest result counts only while it is for the commits now on the task. */
    private function passedOn(Task $task): bool
    {
        $last = $task->testRuns()->where('status', TaskTestRun::STATUS_PASSED)->first();

        return $last !== null && $task->isTestedOnLatest($last);
    }

    /** @return array<string, ?string> */
    private function commits(Task $task): array
    {
        return $task->latestCommits();
    }
}
