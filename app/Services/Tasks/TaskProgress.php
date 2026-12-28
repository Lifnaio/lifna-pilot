<?php

namespace App\Services\Tasks;

use App\Models\JiraComment;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\TaskTestRun;
use App\Models\User;
use App\Services\Workflows\WorkflowService;
use Illuminate\Support\Carbon;

/**
 * Where a task is in its lifecycle, as a list of steps for the task page. Derived from the task,
 * its plans and its messages, so it can never disagree with them.
 */
class TaskProgress
{
    public const DONE = 'done';

    public const CURRENT = 'current';

    public const FAILED = 'failed';

    /** The agent has answered and the next move is the team's. */
    public const WAITING = 'waiting';

    public const UPCOMING = 'upcoming';

    public function __construct(private readonly WorkflowService $workflows) {}

    /**
     * @return list<array{key: string, label: string, state: string, detail: ?string, at: ?Carbon}>
     */
    public function steps(Task $task, ?User $viewer = null): array
    {
        if ($task->isTriage()) {
            return $this->triageSteps($task);
        }

        $plans = $task->plans()->with('decider:id,name')->get();
        $latest = $plans->last();
        $approved = $latest?->status === TaskPlan::STATUS_APPROVED ? $latest : null;
        // Once Pilot has answered the change request without a new version, the task waits on the person, as its header says.
        $replied = $task->messages()->reorder('id', 'desc')->first();
        $revising = $task->status === Task::STATUS_PLANNING && $latest?->status === TaskPlan::STATUS_CHANGES_REQUESTED
            && ! ($replied?->role === TaskMessage::ROLE_ASSISTANT && $replied->status === TaskMessage::STATUS_COMPLETE);

        $overnight = $task->messages()->where('status', TaskMessage::STATUS_QUEUED)->exists();
        $steps = [];

        $steps[] = match (true) {
            $overnight => $this->step('planning', $latest ? 'Revising overnight' : 'Planning overnight', self::CURRENT, 'Queued at half price, usually ready within a few hours', $task->updated_at),
            $revising => $this->step('planning', 'Revising the plan', self::CURRENT, "Changes requested on v{$latest->version}", $latest->decided_at),
            $task->status === Task::STATUS_PLANNING && $latest?->status === TaskPlan::STATUS_CHANGES_REQUESTED => $this->step('planning', 'Waiting on you', self::WAITING, $this->waitingDetail($task), $replied?->created_at),
            $latest !== null => $this->step('planning', 'Planning', self::DONE, $plans->count() > 1 ? $plans->count().' versions' : null, $task->created_at),
            ($answered = $this->answeredAt($task)) !== null => $this->step('planning', 'Waiting on you', self::WAITING, $this->waitingDetail($task), $answered),
            default => $this->step('planning', 'Planning', self::CURRENT, 'Pilot is clarifying the request', $task->created_at),
        };

        $steps[] = match (true) {
            $approved !== null => $this->step('review', 'Plan approved', self::DONE, "v{$approved->version} by ".$approved->approverName(), $approved->decided_at),
            $latest?->status === TaskPlan::STATUS_PROPOSED => $this->step('review', 'Plan review', self::CURRENT, "v{$latest->version} is waiting for approval", $latest->created_at),
            $latest?->status === TaskPlan::STATUS_REJECTED => $this->step('review', 'Plan rejected', self::DONE, "v{$latest->version} by ".($latest->decider?->name ?? 'a former member'), $latest->decided_at),
            default => $this->step('review', 'Plan review', self::UPCOMING, null, null),
        };

        // Rejected as not needed: nothing is built, so what is left is the comment for the ticket, or nothing at all.
        if ($latest?->status === TaskPlan::STATUS_REJECTED && ! $task->hasOpenPullRequest()) {
            return [...$steps, ...($task->status === Task::STATUS_NOT_NEEDED
                ? [$this->step('done', 'No change needed', self::DONE, 'Finished without a change or a comment', $task->updated_at)]
                : [...$this->draftingStep($task), ...$this->commentSteps($task)])];
        }

        // Investigation only: the approved findings are the outcome, so there is no build, pull request or merge to show.
        if (! $this->workflows->settingsFor($task)->build && ! $task->hasOpenPullRequest()) {
            $steps[] = $task->status === Task::STATUS_INVESTIGATED
                ? $this->step('done', 'Findings delivered', self::DONE, 'Investigation only: no code was changed', $approved?->decided_at)
                : $this->step('done', 'Findings delivered', self::UPCOMING, 'Investigation only: approving the findings finishes the task', null);

            return $steps;
        }

        $steps[] = $this->buildStep($task, $approved);

        $gitlab = $task->repository?->isGitLab() ?? false;
        $kind = $gitlab ? 'Merge request' : 'Pull request';
        $number = ($gitlab ? '!' : '#').$task->pull_request_number;
        $checks = $task->checks_state;
        $failing = $task->checks_failing;
        $mergeNext = '';

        // With several repositories this one step stands for all of their pull requests: what is merged, what is failing and which to merge next.
        if ($task->leg === null && ($legs = $task->legs())->count() > 1 && ($opened = $legs->filter(fn (Task $leg) => $leg->pull_request_number !== null))->isNotEmpty()) {
            $open = $opened->filter(fn (Task $leg) => $leg->hasOpenPullRequest())->values();
            $broken = $open->filter(fn (Task $leg) => $leg->checks_state === Task::CHECKS_FAILING);
            $kind = 'Pull requests';
            $number = $opened->count() - $open->count().' of '.$opened->count().' merged';
            $failing = $broken->map(fn (Task $leg) => $leg->repository->full_name)->implode(', ');
            $checks = match (true) {
                $broken->isNotEmpty() => Task::CHECKS_FAILING,
                $open->contains(fn (Task $leg) => $leg->checks_state === Task::CHECKS_PENDING) => Task::CHECKS_PENDING,
                $open->contains(fn (Task $leg) => $leg->checks_state === Task::CHECKS_IGNORED) => Task::CHECKS_IGNORED,
                default => null,
            };
            $mergeNext = $open->isNotEmpty() ? " Merge {$open->first()->repository->full_name} first." : '';
        }

        // A ticket someone else holds in Jira, such as a tester in UAT, is theirs to move on, so merging doesn't wait on this person.
        $holder = $viewer ? $task->ticketHolder($viewer) : null;

        $readiness = app(MergeReadiness::class)->of($task);

        $steps[] = match (true) {
            $readiness === MergeReadiness::CONFLICTS => $this->step('pull_request', 'Merge conflicts', self::FAILED,
                "{$number} has merge conflicts with its base branch. Resolve them on GitHub, or ask Pilot to from the chat.", null),
            // Approved but the workflow tests first: not ready to merge until a pass on the latest commit.
            $task->status === Task::STATUS_PR_OPEN && $task->reviewState() === Task::REVIEW_APPROVED && in_array($readiness, [MergeReadiness::NEEDS_TESTING, MergeReadiness::TESTING], true) => $this->step('pull_request', 'Approved', self::DONE,
                "{$number}, approved by ".$this->logins($task->reviewers(Task::REVIEW_APPROVED)).'. Testing has to pass on the latest commit before it is merged.', $this->reviewedAt($task)),
            $task->status === Task::STATUS_PR_OPEN && $task->reviewState() === Task::REVIEW_APPROVED && $holder !== null => $this->step('pull_request', 'Approved', self::CURRENT,
                "{$number}, approved by ".$this->logins($task->reviewers(Task::REVIEW_APPROVED)).". {$holder} has the ticket in Jira.", $this->reviewedAt($task)),
            $task->status === Task::STATUS_PR_OPEN && $readiness === MergeReadiness::READY => $this->step('pull_request', 'Approved, ready to merge', self::WAITING,
                "{$number}, approved by ".$this->logins($task->reviewers(Task::REVIEW_APPROVED)).($mergeNext === '' ? '. Merge it on GitHub when you\'re happy.' : '. Merge on GitHub when you\'re happy.'.$mergeNext), $this->reviewedAt($task)),
            $task->status === Task::STATUS_PR_OPEN && $task->reviewState() === Task::REVIEW_CHANGES_REQUESTED => $this->step('pull_request', 'Changes requested', self::CURRENT,
                "{$number}, ".$this->logins($task->reviewers(Task::REVIEW_CHANGES_REQUESTED)).' asked for changes on GitHub', $this->reviewedAt($task)),
            // A follow-up plan moves the task's status on, but the pull request is still open.
            $task->hasOpenPullRequest() => $this->step('pull_request', "{$kind} open", self::CURRENT, "{$number}, ".match ($task->status) {
                Task::STATUS_PLANNING => 'the agent is looking at the latest activity',
                Task::STATUS_PLAN_READY => 'a follow-up plan is waiting for approval',
                Task::STATUS_IMPLEMENTING => 'Pilot is adding a commit',
                Task::STATUS_APPROVED => 'the follow-up commit needs a retry',
                default => $readiness === MergeReadiness::UNBUILT ? 'part of the plan still to build' : match ($checks) {
                    Task::CHECKS_FAILING => (app(CheckFix::class)->underWay($task) !== null ? 'Pilot is fixing the failed checks: ' : 'checks failing: ').$failing,
                    Task::CHECKS_PENDING => 'checks running',
                    Task::CHECKS_IGNORED => 'waiting for review in GitHub, with failing checks ignored',
                    Task::CHECKS_UNREADABLE => "Pilot can't read its checks. The GitHub App needs read-only Checks access",
                    default => (app(MergeReadiness::class)->passedOnLatest($task) ? 'testing passed, ' : '').($gitlab ? 'waiting for review in GitLab' : 'waiting for review in GitHub'),
                },
            }, null),
            $task->status === Task::STATUS_MERGED => $this->step('pull_request', "{$kind} reviewed", self::DONE, $number, null),
            $task->status === Task::STATUS_PR_CLOSED => $this->step('pull_request', "{$kind} closed", self::FAILED, "{$number} was closed without merging", null),
            default => $this->step('pull_request', $kind, self::UPCOMING, null, null),
        };

        $workflow = $this->workflows->settingsFor($task);
        $uat = $this->testingStep($task, $workflow->uatBeforeMerge);
        $merge = $task->status === Task::STATUS_MERGED
            ? $this->step('done', 'Merged', self::DONE, 'Done', $task->merged_at)
            : $this->step('done', 'Merged', self::UPCOMING, 'Merging stays with people in GitHub', null);

        array_push($steps, ...match (true) {
            ! $workflow->uat => [$merge],
            $workflow->uatBeforeMerge => [$uat, $merge],
            default => [$merge, $uat],
        });

        return $steps;
    }

    /** @return list<array{key: string, label: string, state: string, detail: ?string, at: ?Carbon}> */
    private function triageSteps(Task $task): array
    {
        $latest = $task->jiraComments()->latest('id')->first();
        $overnight = $task->messages()->where('status', TaskMessage::STATUS_QUEUED)->exists();

        return [
            match (true) {
                $overnight => $this->step('triage', 'Triaging overnight', self::CURRENT, 'Queued at half price, usually ready within a few hours', $task->updated_at),
                $latest !== null => $this->step('triage', 'Triage', self::DONE, null, $task->created_at),
                ($answered = $this->answeredAt($task)) !== null => $this->step('triage', 'Waiting on you', self::WAITING, $this->waitingDetail($task), $answered),
                default => $this->step('triage', 'Triage', self::CURRENT, 'The agent is looking into the ticket', $task->created_at),
            },
            ...$this->commentSteps($task),
        ];
    }

    /**
     * Pilot writing the comment that stands in for a rejected plan, or asking something first. Nothing once there is a draft.
     *
     * @return list<array{key: string, label: string, state: string, detail: ?string, at: ?Carbon}>
     */
    private function draftingStep(Task $task): array
    {
        if ($task->status !== Task::STATUS_PLANNING) {
            return [];
        }

        return [($answered = $this->answeredAt($task)) !== null
            ? $this->step('drafting', 'Waiting on you', self::WAITING, $this->waitingDetail($task), $answered)
            : $this->step('drafting', 'Drafting the comment', self::CURRENT, "For {$task->external_id}, in place of the plan", $task->updated_at)];
    }

    /**
     * Drafted, read by a person, posted: for a support ticket, and for a plan rejected in favour of a comment.
     *
     * @return list<array{key: string, label: string, state: string, detail: ?string, at: ?Carbon}>
     */
    private function commentSteps(Task $task): array
    {
        $latest = $task->jiraComments()->with('poster:id,name')->latest('id')->first();

        return [
            match ($latest?->status) {
                JiraComment::STATUS_POSTED => $this->step('comment_review', 'Comment reviewed', self::DONE, 'by '.($latest->poster?->name ?? 'a former member'), $latest->posted_at),
                JiraComment::STATUS_PROPOSED => $this->step('comment_review', 'Comment review', self::CURRENT, 'A draft is waiting to be posted', $latest->created_at),
                default => $this->step('comment_review', 'Comment review', self::UPCOMING, null, null),
            },
            $latest?->status === JiraComment::STATUS_POSTED
                ? $this->step('posted', 'Posted to Jira', self::DONE, $task->external_id, $latest->posted_at)
                : $this->step('posted', 'Posted to Jira', self::UPCOMING, 'Only after a person approves', null),
        ];
    }

    /** @param  list<array{state: string}>  $steps */
    public static function isWaiting(array $steps): bool
    {
        return in_array(self::WAITING, array_column($steps, 'state'), true);
    }

    /**
     * When the agent's latest reply finished, if it has the last word: the agent has answered and the team
     * owes the next message. Null while a reply is being written, after a failed reply, or when a person spoke last.
     */
    private function answeredAt(Task $task): ?Carbon
    {
        $last = $task->messages()->reorder('id', 'desc')->first();

        return $last?->role === TaskMessage::ROLE_ASSISTANT && $last->status === TaskMessage::STATUS_COMPLETE ? $last->updated_at : null;
    }

    private function waitingDetail(Task $task): string
    {
        $last = $task->messages()->reorder('id', 'desc')->first();
        $count = count($last?->questions ?? []);

        return match ($count) {
            // Overnight replies ask in their text; anything else is an update, not a question.
            0 => preg_match('/\?(\s|$)/', (string) $last?->body) ? 'Pilot has questions. Reply to carry on.' : 'Pilot has replied. Reply to carry on.',
            1 => 'Pilot has a question. Answer it to carry on.',
            default => "Pilot has {$count} questions. Answer them to carry on.",
        };
    }

    /** @return array{key: string, label: string, state: string, detail: ?string, at: ?Carbon} */
    private function buildStep(Task $task, ?TaskPlan $approved): array
    {
        $followUp = $task->hasOpenPullRequest();

        if (in_array($task->status, [Task::STATUS_PR_OPEN, ...Task::FINISHED], true) || ($followUp && in_array($task->status, [Task::STATUS_PLANNING, Task::STATUS_PLAN_READY], true))) {
            return $this->step('build', 'Change written', self::DONE, $task->branch, null);
        }

        if ($task->status === Task::STATUS_IMPLEMENTING) {
            return $this->step('build', 'Building', self::CURRENT, $followUp ? 'Adding a commit to the pull request' : 'Writing the change and opening a pull request', $approved?->decided_at);
        }

        // Approved but not building means the last attempt was stopped or failed, and can be retried.
        if ($task->status === Task::STATUS_APPROVED && $approved) {
            $failure = $task->messages()->where('role', TaskMessage::ROLE_ASSISTANT)->where('status', TaskMessage::STATUS_FAILED)
                ->where('created_at', '>=', $approved->decided_at)->reorder('id', 'desc')->first();

            if ($failure?->wasStoppedByPerson()) {
                return $this->step('build', 'Building stopped', self::WAITING, $failure->error, $failure->updated_at);
            }

            return $this->step('build', 'Building failed', self::FAILED, $failure?->error ?? 'The change was not written.', $failure?->updated_at);
        }

        return $this->step('build', 'Building', self::UPCOMING, null, null);
    }

    /** Testing inside Pilot when someone has been asked, else the Jira UAT status the team follows, else what comes next. */
    private function testingStep(Task $task, bool $beforeMerge): array
    {
        $run = $task->relationLoaded('testRuns') ? $task->testRuns->first() : $task->testRuns()->with('tester:id,name')->first();
        $label = 'Testing';

        return match (true) {
            $task->tester_id !== null && $run?->status === TaskTestRun::STATUS_REQUESTED => $this->step('uat', $label, self::CURRENT, 'With '.($run->tester?->name ?? 'a tester').' on '.$run->commitLabel(), $run->created_at),
            // A pass before merging stops counting once Pilot pushes again, so the step asks for a retest rather than staying ticked.
            $task->testing_passed_at !== null && $run?->status === TaskTestRun::STATUS_PASSED && $beforeMerge && $task->status === Task::STATUS_PR_OPEN && ! $task->isTestedOnLatest($run) => $this->step('uat', 'Test again', self::CURRENT, 'Passed by '.($run->tester?->name ?? 'a tester').' on '.$run->commitLabel().'. Pilot has pushed since, so test again on the latest commit', $run->recorded_at),
            $task->testing_passed_at !== null && $run?->status === TaskTestRun::STATUS_PASSED => $this->step('uat', 'Testing passed', self::DONE, 'Passed by '.($run->tester?->name ?? 'a tester').' on '.$run->commitLabel(), $run->recorded_at),
            $run?->status === TaskTestRun::STATUS_FAILED && $task->status !== Task::STATUS_MERGED || $run?->status === TaskTestRun::STATUS_FAILED && $task->awaitsTestingAfterMerge() => $this->step('uat', 'Testing failed', self::CURRENT, 'Failed for '.($run->tester?->name ?? 'a tester').'. Back with Pilot to fix', $run->recorded_at),
            $task->ticket_in_uat && $task->status !== Task::STATUS_PR_CLOSED => $this->step('uat', 'In UAT', self::CURRENT, $this->uatDetail($task), null),
            $task->awaitsTestingAfterMerge() => $this->step('uat', $label, self::WAITING, $task->merged_before_testing_at ? 'Merged before testing passed, so it still needs a test' : 'Merged. Ready for testing', null),
            $beforeMerge && app(TaskTesting::class)->readiness($task) !== null => $this->step('uat', $label, self::CURRENT, 'Ready for testing', null),
            $beforeMerge && $task->status === Task::STATUS_MERGED => $this->step('uat', $label, self::DONE, 'Merged without a test recorded in Pilot', null),
            default => $this->step('uat', $label, self::UPCOMING, $beforeMerge ? 'Before merging' : 'After merging', null),
        };
    }

    private function uatDetail(Task $task): string
    {
        return "Jira status: {$task->ticket_status}.".($task->ticket_assignee ? " Assigned to {$task->ticket_assignee}." : '');
    }

    /** @param list<string> $logins */
    private function logins(array $logins): string
    {
        $named = array_map(fn (string $login) => '@'.$login, $logins);

        return count($named) > 1 ? implode(', ', array_slice($named, 0, -1)).' and '.end($named) : ($named[0] ?? 'a reviewer');
    }

    private function reviewedAt(Task $task): ?Carbon
    {
        $latest = collect($task->pull_request_reviews ?? [])->pluck('at')->filter()->max();

        return $latest ? Carbon::parse($latest) : null;
    }

    /** @return array{key: string, label: string, state: string, detail: ?string, at: ?Carbon} */
    private function step(string $key, string $label, string $state, ?string $detail, ?Carbon $at): array
    {
        return compact('key', 'label', 'state', 'detail', 'at');
    }
}
