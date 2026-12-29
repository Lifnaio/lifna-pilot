<?php

namespace App\Services\Tasks;

use App\Models\Project;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\User;
use App\Services\Workflows\WorkflowService;
use App\Services\Workflows\WorkflowSettings;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Sorts a task into one of four plain states for the sidebar, the Overview and emails, with the
 * reason a person needs to step in. Derived from the task and its latest message only, so long
 * lists stay at one query (eager load `latestMessage`).
 */
class TaskAttention
{
    public const NEEDS_YOU = 'needs_you';

    public const WORKING = 'working';

    public const IN_REVIEW = 'in_review';

    public const DONE = 'done';

    /** What each group is called on every screen, always from the point of view of the person looking. */
    public const NAMES = [
        self::NEEDS_YOU => 'Needs you',
        self::WORKING => 'Pilot is working',
        self::IN_REVIEW => 'With someone else',
        self::DONE => 'Done',
    ];

    /** A new comment on the task's Jira ticket. */
    public const JIRA_COMMENT = 'jira_comment';

    /** Pilot can't read the ticket's comments. Shown to whoever can put it right, but never emailed or pushed: one lapsed link affects every task. */
    public const JIRA_UNREADABLE = 'jira_unreadable';

    private const ORDER = [self::NEEDS_YOU, self::WORKING, self::IN_REVIEW, self::DONE];

    /**
     * Reasons that need one of the team's chosen approvers; the rest need anyone who can chat on the
     * task, including a reviewer added to it. Merging happens on GitHub, so it isn't limited to approvers.
     */
    public const APPROVALS = ['plan', 'comment', 'rest'];

    /**
     * @return array{group: string, reason: string, label: string, icon: string, key: ?string}
     */
    public function of(Task $task): array
    {
        $last = $task->latestMessage;
        $followUp = $task->hasOpenPullRequest();

        return match (true) {
            // Tidied away before it finished: nothing is waiting on anyone until someone restores it.
            $task->isArchived() && ! in_array($task->status, [...Task::FINISHED, ...Task::DONE_WITHOUT_CHANGE], true) => $this->state(self::DONE, 'archived', 'Archived', 'lucide:archive'),
            // Someone asked to test holds the task until they record a result; forUser() tells everyone else who it is with.
            $task->tester_id !== null && in_array($task->status, [Task::STATUS_PR_OPEN, Task::STATUS_MERGED], true) => $this->state(self::NEEDS_YOU, 'testing', 'Testing to do', 'lucide:flask-conical'),
            $task->status === Task::STATUS_MERGED && $task->jira_comment_message_id !== null => $this->jiraComment($task),
            $task->awaitsTestingAfterMerge() => $this->state(self::NEEDS_YOU, 'test_ready', 'Merged, ready for testing', 'lucide:flask-conical'),
            $task->status === Task::STATUS_MERGED => $this->state(self::DONE, 'merged', 'Merged', 'lucide:git-merge'),
            $task->status === Task::STATUS_PR_CLOSED => $this->state(self::DONE, 'closed', 'Closed without merging', 'lucide:git-pull-request-closed'),
            $task->status === Task::STATUS_COMMENT_POSTED => $this->state(self::DONE, 'posted', 'Comment posted', 'lucide:circle-check'),
            $task->status === Task::STATUS_INVESTIGATED => $this->state(self::DONE, 'investigated', 'Investigation complete', 'lucide:circle-check'),
            $task->status === Task::STATUS_NOT_NEEDED => $this->state(self::DONE, 'not_needed', 'No change needed', 'lucide:circle-check'),

            $task->status === Task::STATUS_IMPLEMENTING => $this->state(self::WORKING, 'building', $followUp ? 'Updating the pull request' : 'Writing the change', 'lucide:loader-circle'),
            $last?->status === TaskMessage::STATUS_QUEUED => $this->state(self::WORKING, 'overnight', $task->isTriage() ? 'Triaging overnight' : 'Planning overnight', 'lucide:moon'),

            $task->status === Task::STATUS_PLAN_READY => $this->state(self::NEEDS_YOU, 'plan', $followUp ? 'Follow-up plan to review' : 'Plan to review', 'lucide:clipboard-check', $last),
            $task->status === Task::STATUS_COMMENT_READY => $this->state(self::NEEDS_YOU, 'comment', 'Jira comment to post', 'lucide:message-square-quote', $last),
            // Approval moves straight to building, so resting here means someone stopped the build or it failed.
            $task->status === Task::STATUS_APPROVED && $last?->wasStoppedByPerson() => $this->state(self::NEEDS_YOU, 'stopped', 'Stopped, try again', 'lucide:circle-stop', $last),
            $task->status === Task::STATUS_APPROVED => $this->state(self::NEEDS_YOU, 'failed', 'Build failed, try again', 'lucide:triangle-alert', $last),

            $task->status === Task::STATUS_PLANNING && $last?->role === TaskMessage::ROLE_ASSISTANT && $last->status === TaskMessage::STATUS_FAILED => $this->state(self::NEEDS_YOU, 'failed', 'Reply failed, try again', 'lucide:triangle-alert', $last),
            $task->status === Task::STATUS_PLANNING && $last?->role === TaskMessage::ROLE_ASSISTANT && $last->status === TaskMessage::STATUS_COMPLETE => $last->questions !== null
                ? $this->state(self::NEEDS_YOU, 'questions', 'Questions to answer', 'lucide:message-circle-question', $last)
                // No answer card, so it doesn't promise one. Keeps the key it had as a question, so nobody is told twice about the same reply.
                : [...$this->state(self::NEEDS_YOU, 'replied', 'Reply from Pilot to read', 'lucide:message-circle', $last), 'key' => 'questions:'.$last->id],
            $task->status === Task::STATUS_PLANNING => $this->state(self::WORKING, 'planning', $task->isTriage() ? 'Triaging' : 'Planning', 'lucide:loader-circle'),

            // Ahead of the failure itself: the task isn't waiting on anyone while Pilot is on it.
            $task->status === Task::STATUS_PR_OPEN && $last?->isPending() && app(CheckFix::class)->underWay($task) !== null => $this->state(self::WORKING, 'fixing', 'Fixing the failed checks', 'lucide:loader-circle'),

            // Pilot asked something or couldn't answer, about a tester's comment on the ticket say: people have to act before the
            // pull request moves on. Conflicts keep their own reason, because a failed attempt at them is a failed reply too.
            $task->status === Task::STATUS_PR_OPEN && app(MergeReadiness::class)->of($task) !== MergeReadiness::CONFLICTS && ($reply = $this->replyToActOn($task)) !== null => $reply,
            // Before anything about merging: what a tester said may be why it shouldn't merge yet.
            $task->status === Task::STATUS_PR_OPEN && $task->jira_comment_message_id !== null => $this->jiraComment($task),

            // Failing checks come before reviews: nobody should merge on red, and Pilot may be fixing them already.
            // Ready to merge comes from MergeReadiness, as everywhere else: approved, green, and tested first when the workflow says so.
            $task->status === Task::STATUS_PR_OPEN => match (app(MergeReadiness::class)->of($task)) {
                MergeReadiness::UNBUILT => [...$this->state(self::NEEDS_YOU, 'rest', 'Part of the plan to build', 'lucide:hammer'), 'key' => 'rest:'.$task->pull_request_number.':'.$task->checks_sha],
                // Whose move a failure or a review is depends on the workflow: Pilot's while it answers these itself, else a person's.
                MergeReadiness::CHECKS => $this->workflow($task)->fixFailedChecks && ! $task->hasChecksLeftToPeople()
                    ? $this->state(self::IN_REVIEW, 'checks', 'Checks failing', 'lucide:circle-x')
                    : [...$this->state(self::NEEDS_YOU, 'checks', 'Checks failing, fix needed', 'lucide:circle-x'), 'key' => 'checks:'.$task->pull_request_number.':'.$task->checks_sha],
                MergeReadiness::READY => [...$this->state(self::NEEDS_YOU, 'merge', 'Approved, ready to merge', 'lucide:git-merge'),
                    'key' => 'merge:'.$task->pull_request_number.':'.implode(',', $task->reviewers(Task::REVIEW_APPROVED))],
                MergeReadiness::CONFLICTS => $this->state(self::NEEDS_YOU, 'conflicts', 'Merge conflicts to resolve', 'lucide:git-compare-arrows'),
                MergeReadiness::CHANGES => $this->workflow($task)->answerReviews
                    ? $this->state(self::IN_REVIEW, 'changes', 'Changes requested on GitHub', 'lucide:git-pull-request-arrow')
                    : [...$this->state(self::NEEDS_YOU, 'changes', 'Changes requested, reply needed', 'lucide:git-pull-request-arrow'), 'key' => 'changes:'.$task->pull_request_number.':'.implode(',', $task->reviewers(Task::REVIEW_CHANGES_REQUESTED))],
                MergeReadiness::NEEDS_TESTING => $task->reviewState() === Task::REVIEW_APPROVED
                    ? [...$this->state(self::NEEDS_YOU, 'test_needed', 'Approved, test before merging', 'lucide:flask-conical'), 'key' => 'test_needed:'.$task->pull_request_number.':'.$task->checks_sha]
                    : $this->state(self::IN_REVIEW, 'review', app(TaskTesting::class)->readiness($task) ? 'In review, ready for testing' : "In review, #{$task->pull_request_number}", 'lucide:git-pull-request'),
                default => $this->state(self::IN_REVIEW, 'review', app(MergeReadiness::class)->passedOnLatest($task) ? 'Testing passed, in review' : "In review, #{$task->pull_request_number}", 'lucide:git-pull-request'),
            },

            default => $this->state(self::WORKING, 'planning', 'Planning', 'lucide:loader-circle'),
        };
    }

    /**
     * What the task needs from people other than its tester. The tester's job is still to record a result, but
     * a question, a failed reply or a ticket comment that arrives meanwhile is for the rest of the team, not hidden behind the test.
     *
     * @return array{group: string, reason: string, label: string, icon: string, key: ?string}
     */
    public function besidesTesting(Task $task): array
    {
        $state = $this->of($task);

        return $state['reason'] === 'testing' ? $this->replyToActOn($task) ?? ($task->jira_comment_message_id !== null ? $this->jiraComment($task) : $state) : $state;
    }

    /** @return array{group: string, reason: string, label: string, icon: string, key: ?string} */
    private function jiraComment(Task $task): array
    {
        $name = Str::limit(Str::before(trim((string) $task->jira_comment_author), ' ') ?: 'someone', 30);

        return [...$this->state(self::NEEDS_YOU, self::JIRA_COMMENT, "Comment from {$name} in Jira", 'lucide:ticket'), 'key' => self::JIRA_COMMENT.':'.$task->jira_comment_message_id];
    }

    /** Whether the comment waiting on the task is this person's own, which is no news to them. */
    public function wrote(User $user, Task $task): bool
    {
        return $task->jira_comment_message_id !== null && $task->jira_comment_user_id === $user->id;
    }

    /** Whether recording a test result is all this person was asked for. Someone testing their own task still answers Pilot. */
    public function onlyTests(User $user, Task $task): bool
    {
        return $this->of($task)['reason'] === 'testing' && $task->tester_id === $user->id && $task->created_by !== $user->id;
    }

    /**
     * Pilot's latest message, when it asks the team something or failed, on a task whose status doesn't already say so.
     *
     * @return array{group: string, reason: string, label: string, icon: string, key: ?string}|null
     */
    private function replyToActOn(Task $task): ?array
    {
        $last = $task->latestMessage;

        return match (true) {
            $last?->role !== TaskMessage::ROLE_ASSISTANT || $last->wasStoppedByPerson() => null,
            $last->status === TaskMessage::STATUS_FAILED => $this->state(self::NEEDS_YOU, 'failed', 'Reply failed, try again', 'lucide:triangle-alert', $last),
            $last->status === TaskMessage::STATUS_COMPLETE && $last->questions !== null => $this->state(self::NEEDS_YOU, 'questions', 'Questions to answer', 'lucide:message-circle-question', $last),
            default => null,
        };
    }

    /**
     * While the pull request is open, a ticket assigned to someone else in Jira (a tester in UAT, say) is theirs
     * to move on, so this person isn't asked to review or merge it. Questions, plans and failures still need the team.
     */
    private const SOMEONE_ELSES = ['review', 'checks', 'changes', 'merge', 'test_needed'];

    /**
     * Each task with its state, whether it needs this person (they may act on that reason in its
     * project), and the ones that need them first. A task that needs someone with more rights
     * still shows its reason but isn't counted against this person.
     *
     * @param  Collection<int, Task>  $tasks  with `project` and `latestMessage` loaded
     * @return Collection<int, array{task: Task, state: array{group: string, reason: string, label: string, icon: string, key: ?string}, mine: bool}>
     */
    public function forUser(User $user, Collection $tasks): Collection
    {
        $abilities = [];

        return $tasks->map(function (Task $task) use ($user, &$abilities) {
            $original = $task;

            if ($this->wrote($user, $task)) {
                // Read as if it weren't there; the task itself is left as it is.
                $task = tap(clone $task, fn (Task $copy) => $copy->jira_comment_message_id = null);
            }

            $state = $this->onlyTests($user, $task) ? $this->of($task) : $this->besidesTesting($task);

            // Testing this workflow does in Pilot is Pilot's to hand out, unless Jira already has the ticket in UAT.
            $testingDue = ! $task->ticket_in_uat && app(MergeReadiness::class)->of($task) === MergeReadiness::NEEDS_TESTING;

            if (! $testingDue && in_array($state['reason'], self::SOMEONE_ELSES, true) && ($holder = $task->ticketHolder($user)) !== null) {
                $state = [...$this->state(self::IN_REVIEW, 'someone_else', $task->ticket_in_uat ? "In UAT with {$holder}" : "With {$holder}", 'lucide:user-round'), 'holder' => $holder];
            }

            // A plan someone was asked to review is theirs; for everyone else it is with them, though approvers may still approve.
            if ($state['reason'] === 'plan' && $task->plan_reviewer_id !== null && $task->plan_reviewer_id !== $user->id) {
                $state = [...$this->state(self::IN_REVIEW, 'someone_else', 'With '.($task->planReviewer?->name ?? 'a reviewer').' · reviewing the plan', 'lucide:user-round'), 'holder' => $task->planReviewer?->name];
            }

            if ($state['reason'] === 'testing' && $task->tester_id !== $user->id) {
                $state = [...$this->state(self::IN_REVIEW, 'someone_else', 'With '.($task->tester?->name ?? 'a tester').' · testing', 'lucide:user-round'), 'holder' => $task->tester?->name];
            }

            if ($state['group'] === self::IN_REVIEW && $task->jira_unreadable !== null && (app(JiraCommentAlerts::class)->unreadable($task, $user)['mine'] ?? false)) {
                return ['task' => $original, 'state' => $this->state(self::NEEDS_YOU, self::JIRA_UNREADABLE, 'Can\'t read Jira comments', 'lucide:ticket'), 'mine' => true];
            }

            $mine = $state['group'] === self::NEEDS_YOU && $this->canAct($user, $task, $state['reason'], $abilities);

            return ['task' => $original, 'state' => $state, 'mine' => $mine];
        })->sortBy([
            fn ($a, $b) => $b['mine'] <=> $a['mine'],
            fn ($a, $b) => array_search($a['state']['group'], self::ORDER, true) <=> array_search($b['state']['group'], self::ORDER, true),
            fn ($a, $b) => $b['task']->updated_at <=> $a['task']->updated_at,
        ])->values();
    }

    /**
     * Who holds the task as this person sees it. A plan only an approver can approve is Needs you for the
     * approver and With someone else for everybody else.
     *
     * @param  array{task: Task, state: array<string, mixed>, mine: bool}  $item  from forUser()
     */
    public static function holder(array $item): string
    {
        return $item['state']['group'] === self::NEEDS_YOU && ! $item['mine'] ? self::IN_REVIEW : $item['state']['group'];
    }

    /**
     * Which of a person's notification switches covers a reason: `email_` or `push_` followed by this.
     *
     * @return 'when_needed'|'review_requests'|'testing_requests'|'failures'
     */
    public static function kind(Task $task, string $reason): string
    {
        return match (true) {
            in_array($reason, ['failed', 'checks'], true) => 'failures',
            $reason === 'plan' && $task->plan_reviewer_id !== null => 'review_requests',
            // Pilot used up its automatic fixes for failing checks and is waiting with a plan (A45).
            $reason === 'plan' && $task->hasOpenPullRequest() && $task->hasFailingChecks() => 'failures',
            in_array($reason, ['testing', 'test_ready'], true) => 'testing_requests',
            default => 'when_needed',
        };
    }

    /**
     * Whether this person can deal with the reason a task is waiting. Project abilities are cached
     * per project; only a reviewer added to a task needs the per-task check.
     *
     * @param  array<int, array<string, bool>>  $abilities
     */
    public function canAct(User $user, Task $task, string $reason, array &$abilities = []): bool
    {
        $project = $task->project ?? Project::find($task->project_id);

        if (in_array($reason, self::APPROVALS, true)) {
            return $abilities[$task->project_id]['approvePlan'] ??= $user->can('approvePlan', $project);
        }

        return ($abilities[$task->project_id]['createTask'] ??= $user->can('createTask', $project)) || $user->can('chat', $task);
    }

    private function workflow(Task $task): WorkflowSettings
    {
        return app(WorkflowService::class)->settingsFor($task);
    }

    /** @return array{group: string, reason: string, label: string, icon: string, key: ?string} */
    private function state(string $group, string $reason, string $label, string $icon, ?TaskMessage $last = null): array
    {
        // A new message means a new thing to look at, so each one gets its own key (and at most one email).
        $key = $group === self::NEEDS_YOU ? $reason.':'.($last?->id ?? 0) : null;

        return compact('group', 'reason', 'label', 'icon', 'key');
    }
}
