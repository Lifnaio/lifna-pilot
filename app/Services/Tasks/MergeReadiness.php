<?php

namespace App\Services\Tasks;

use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskTestRun;
use App\Services\Workflows\WorkflowService;

/**
 * Whether a task's open pull request may be presented as ready to merge. One answer, used by the
 * Overview, the sidebar, the task list, the task header, Task details, notifications and the chat,
 * so no two places disagree (a task once said "ready to merge" beside a chat saying testing came first).
 *
 * Ready means: the whole plan is built (or a person chose to go on without the rest), checks are not failing (or a plan approver chose to ignore the failure on this commit), every pull request is approved, and, when the workflow tests
 * before merging, a pass was recorded on the commits now on the task. Merging itself stays with people.
 */
class MergeReadiness
{
    public const READY = 'ready';

    /** Files the approved plan needs aren't written yet, so there is nothing whole to review, test or merge. */
    public const UNBUILT = 'unbuilt';

    public const CHECKS = 'checks';

    public const CHANGES = 'changes';

    public const CONFLICTS = 'conflicts';

    public const TESTING = 'testing';

    public const NEEDS_TESTING = 'needs_testing';

    public const REVIEW = 'review';

    public function __construct(private readonly WorkflowService $workflows) {}

    /** null when the task has no open pull request to merge */
    public function of(Task $task): ?string
    {
        if ($task->status !== Task::STATUS_PR_OPEN) {
            return null;
        }

        // Before the checks: half a change often fails them, and building the rest is what helps.
        if ($task->partBuiltPlan() !== null) {
            return self::UNBUILT;
        }

        if ($task->hasFailingChecks()) {
            return self::CHECKS;
        }

        if ($this->hasOpenConflicts($task)) {
            return self::CONFLICTS;
        }

        $review = $task->reviewState();
        if ($review === Task::REVIEW_CHANGES_REQUESTED) {
            return self::CHANGES;
        }

        if ($this->requiresTestingFirst($task) && ! $this->passedOnLatest($task)) {
            return $task->tester_id !== null ? self::TESTING : self::NEEDS_TESTING;
        }

        return $review === Task::REVIEW_APPROVED ? self::READY : self::REVIEW;
    }

    /**
     * Conflicts GitHub reported on the commit now at the head of the pull request, and not resolved by Pilot since.
     * Resolving them on GitHub adds a commit, which moves the head on, so the notice stops counting by itself.
     */
    public function hasOpenConflicts(Task $task): bool
    {
        $head = $this->conflictedHead($task);

        return $head !== null && $task->legs()->contains(fn (Task $leg) => $this->isConflicted($leg, $head));
    }

    /** The commit of the last conflict notice, while Pilot hasn't resolved it. */
    public function conflictedHead(Task $task): ?string
    {
        $notice = $task->messages()->where('external_id', 'like', 'conflicts:%')->reorder('id', 'desc')->first(['id', 'external_id']);
        if (! $notice) {
            return null;
        }

        $resolved = $task->messages()->where('id', '>', $notice->id)->where('status', TaskMessage::STATUS_COMPLETE)
            ->where('external_id', 'like', ConflictResolver::PROGRESS_MARKER.'%')->exists();

        return $resolved ? null : (strtok(substr((string) $notice->external_id, strlen('conflicts:')), ':#') ?: null);
    }

    /** Whether one repository's pull request is the one that conflicts, given conflictedHead(). */
    public function isConflicted(Task $leg, ?string $head): bool
    {
        return $head !== null && $leg->checks_sha === $head;
    }

    /** Whether the task's workflow wants testing to pass before anyone merges. */
    public function requiresTestingFirst(Task $task): bool
    {
        // Tasks with no pinned workflow version started before testing inside Pilot existed, as testsAfterMerge() reads them.
        if ($task->workflow_version_id === null) {
            return false;
        }

        $settings = $this->workflows->settingsFor($task);

        return $settings->build && $settings->uat && $settings->uatBeforeMerge;
    }

    /** A pass counts only for the commits it was recorded on: a later push needs a fresh test. */
    public function passedOnLatest(Task $task): bool
    {
        if ($task->testing_passed_at === null) {
            return false;
        }

        $run = $task->testRuns()->where('status', TaskTestRun::STATUS_PASSED)->first();

        return $run !== null && $task->isTestedOnLatest($run);
    }
}
