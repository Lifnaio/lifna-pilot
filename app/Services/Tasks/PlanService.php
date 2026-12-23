<?php

namespace App\Services\Tasks;

use App\Jobs\ImplementApprovedPlan;
use App\Models\JiraComment;
use App\Models\JiraDelivery;
use App\Models\JiraProjectLink;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Jira\JiraDeliveries;
use App\Services\Jira\JiraFollowThrough;
use App\Services\Workflows\WorkflowService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class PlanService
{
    public const MAX_TEST_STEPS = 10000;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TaskService $tasks,
        private readonly JiraFollowThrough $followThrough,
        private readonly WorkflowService $workflows,
        private readonly TaskRepositories $repositories,
        private readonly JiraDeliveries $deliveries,
    ) {}

    /** Turns a <plan>…</plan> block in an agent reply into a new plan version awaiting review. */
    public function recordFromReply(Task $task, TaskMessage $reply): ?TaskPlan
    {
        if (! preg_match('#<plan>(.*?)</plan>#s', (string) $reply->body, $match) || trim($match[1]) === '') {
            return null;
        }

        // Read before the new plan replaces it: a plan people were still deciding on can't be swapped for one that
        // approves itself, whoever or whatever asked for the new one.
        $undecided = $task->latestPlan()?->status;

        $plan = DB::transaction(function () use ($task, $reply, $match): TaskPlan {
            // A new plan replaces any earlier one, so an old approval can never apply to new content.
            $task->plans()->whereIn('status', [TaskPlan::STATUS_PROPOSED, TaskPlan::STATUS_APPROVED])
                ->update(['status' => TaskPlan::STATUS_SUPERSEDED]);
            // A comment drafted in place of a rejected plan no longer fits once there is a new one to decide.
            $task->jiraComments()->where('status', JiraComment::STATUS_PROPOSED)->update(['status' => JiraComment::STATUS_SUPERSEDED]);
            // A review was asked for one version; the new one is anyone's again.
            $task->update(['plan_reviewer_id' => null]);

            // Test steps may sit inside the plan or just after it; either way they are approved with it.
            $steps = preg_match('#<test_steps>(.*?)</test_steps>#s', (string) $reply->body, $stepsMatch) ? trim($stepsMatch[1]) : '';

            $plan = $task->plans()->create([
                'task_message_id' => $reply->id,
                'version' => (int) $task->plans()->max('version') + 1,
                'body' => trim(preg_replace(['#<test_steps>.*?</test_steps>#s', '#<merge_order>.*?</merge_order>#s'], '', $match[1])),
                'test_steps' => $steps === '' ? null : mb_substr($steps, 0, self::MAX_TEST_STEPS),
            ]);

            $this->repositories->order($task, preg_match('#<merge_order>(.*?)</merge_order>#s', (string) $reply->body, $order) ? preg_split('/\R/', trim($order[1])) : []);

            $reply->update(['body' => trim(preg_replace(['#<plan>.*?</plan>#s', '#<test_steps>.*?</test_steps>#s', '#<merge_order>.*?</merge_order>#s'], '', (string) $reply->body))]);
            $task->update(['status' => Task::STATUS_PLAN_READY]);

            return $plan;
        });

        // The team chose to let Pilot fix its own failing checks without waiting for approval (A17),
        // up to the workflow's limit (A45). Past it the plan waits for a person like any other.
        if ($undecided === TaskPlan::STATUS_PROPOSED) {
            return $plan;
        }

        if ($this->answersFailedChecks($task, $reply)) {
            // Changes a person asked for are still unanswered, so this plan may carry them: it is theirs to approve.
            // After a rejected plan too: a person said no to the last fix, so the next one isn't pushed without them.
            if (in_array($undecided, [TaskPlan::STATUS_CHANGES_REQUESTED, TaskPlan::STATUS_REJECTED], true)) {
                return $plan;
            }

            if ($this->checkFixPause($task) === null) {
                $this->approve($plan, null, TaskPlan::AUTOMATIC_CHECKS_NOTE);
            } else {
                $this->audit->record($task->project->organisation, null, 'task.check_fixes_paused', $plan, ['task_id' => $task->id, 'attempts' => $this->automaticCheckFixes($task)]);
            }
        } elseif ($requester = $this->fixAndPushRequester($task, $reply)) {
            $this->approve($plan, $requester, TaskPlan::FIX_AND_PUSH_NOTE);
        }

        return $plan;
    }

    /**
     * Whether this reply answers failed checks on Pilot's open pull request and nothing else: the
     * last message before it is the checks report, not a person or a review.
     */
    private function answersFailedChecks(Task $task, TaskMessage $reply): bool
    {
        if (! $task->hasOpenPullRequest() || ! $this->workflows->settingsFor($task)->fixFailedChecks) {
            return false;
        }

        $before = $task->messages()->where('id', '<', $reply->id)->where('role', TaskMessage::ROLE_USER)->reorder('id', 'desc')->first();

        return $before !== null && $before->isFromGitHub() && str_starts_with((string) $before->external_id, 'checks:');
    }

    /**
     * How many times in a row Pilot has approved its own fix for failed checks on this task. A plan a
     * person decided, or a Fix and push, starts the count again: they have looked and chosen to go on.
     */
    public function automaticCheckFixes(Task $task): int
    {
        $lastByPerson = $task->plans()->whereNotNull('decided_by')->max('id') ?? 0;

        // Not by status: an approved plan is marked replaced once the next one arrives, and it still counts.
        return $task->plans()->where('id', '>', $lastByPerson)->whereNull('decided_by')
            ->where('decision_note', TaskPlan::AUTOMATIC_CHECKS_NOTE)->count();
    }

    /**
     * Set when Pilot has used up its automatic fixes for failed checks and is waiting for a person.
     *
     * @return array{attempts: int, limit: int}|null
     */
    public function checkFixPause(Task $task): ?array
    {
        $limit = $this->workflows->settingsFor($task)->checkFixLimit;
        $attempts = $this->automaticCheckFixes($task);

        return $attempts >= $limit ? ['attempts' => $attempts, 'limit' => $limit] : null;
    }

    /**
     * The approver who sent the message this reply answers with Fix and push (A35). The go-ahead is
     * that click, never text, so nothing the agent read can approve a plan by itself. Their right to
     * approve is checked again now, in case it was taken away while the agent worked.
     */
    private function fixAndPushRequester(Task $task, TaskMessage $reply): ?User
    {
        $before = $task->messages()->where('id', '<', $reply->id)->where('role', TaskMessage::ROLE_USER)->reorder('id', 'desc')->first();

        if (! $before?->fix_and_push || ! $before->user || ! $this->tasks->mayFixAndPush($task, $before->user)) {
            return null;
        }

        return $before->user;
    }

    /**
     * With no actor, Pilot approved it itself under the team's rules, and $note says why.
     *
     * A workflow may ask for more than one approver: each person's approval is recorded, and the
     * plan is only approved, and built, once enough different people have (A47). Pilot's own
     * approval of a check fix is the one case that never waits for more, as A17 lets the team choose.
     */
    public function approve(TaskPlan $plan, ?User $actor, ?string $note = null): void
    {
        if ($plan->task->isWaitingForPickup()) {
            throw new InvalidArgumentException('Pick up this ticket first.');
        }

        [$plan, $progress, $approved] = DB::transaction(function () use ($plan, $actor, $note): array {
            $plan = $this->lockedLatest($plan);
            $task = $plan->task;
            $settings = $this->workflows->settingsFor($task);

            if ($actor && $settings->planApprovals > 1) {
                if ($plan->approvers()->whereKey($actor->id)->exists()) {
                    throw new InvalidArgumentException('You have already approved this plan. It needs another approver.');
                }

                $plan->approvers()->attach($actor->id, ['created_at' => now()]);
                $have = $plan->approvers()->count();

                if ($have < $settings->planApprovals) {
                    $this->audit->record($task->project->organisation, $actor, 'task.plan_approval_added', $plan, ['task_id' => $task->id, 'version' => $plan->version, 'approvals' => $have, 'needed' => $settings->planApprovals]);

                    return [$plan, null, false];
                }
            }

            $plan->update(['status' => TaskPlan::STATUS_APPROVED, 'decided_by' => $actor?->id, 'decided_at' => now(), 'decision_note' => $note]);
            $task->update(['plan_reviewer_id' => null]);
            $this->audit->record($task->project->organisation, $actor, $actor ? 'task.plan_approved' : 'task.plan_approved_automatically', $plan, array_filter(['task_id' => $task->id, 'version' => $plan->version, 'reason' => $note]));

            // Investigation only: the approved plan is what was asked for, so nothing is built.
            if (! $settings->build && ! $task->hasOpenPullRequest()) {
                $task->update(['status' => Task::STATUS_INVESTIGATED]);

                return [$plan, null, true];
            }

            $task->update(['status' => Task::STATUS_IMPLEMENTING]);
            $progress = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_PENDING]);

            return [$plan, $progress, true];
        });

        if ($progress) {
            ImplementApprovedPlan::dispatchAfterResponse($plan, $progress);
        }

        if ($approved) {
            $this->followThrough->reached($plan->task, JiraProjectLink::STAGE_PLAN_APPROVED);
        }
    }

    public function requestChanges(TaskPlan $plan, User $actor, string $note): void
    {
        if ($plan->task->isWaitingForPickup()) {
            throw new InvalidArgumentException('Pick up this ticket first.');
        }

        DB::transaction(function () use ($plan, $actor, $note): void {
            $plan = $this->lockedLatest($plan);
            $plan->update(['status' => TaskPlan::STATUS_CHANGES_REQUESTED, 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_note' => $note]);
            $plan->task->update(['status' => Task::STATUS_PLANNING, 'plan_reviewer_id' => null]);
            $this->audit->record($plan->task->project->organisation, $actor, 'task.plan_changes_requested', $plan, ['task_id' => $plan->task_id, 'version' => $plan->version]);
        });

        $this->tasks->sendMessage($plan->task, $actor, "Changes requested on plan v{$plan->version}: {$note}");
    }

    /**
     * The plan isn't needed (A65). Nothing is built, and the task ends one of three ways: Pilot drafts a comment for the
     * Jira ticket, which finishes the task once a person posts it; the task finishes there and then; or, for a
     * follow-up plan, the open pull request carries on as it was.
     *
     * @throws InvalidArgumentException
     */
    public function reject(TaskPlan $plan, User $actor, ?string $note = null, bool $comment = false): void
    {
        $task = $plan->task;

        if ($task->isWaitingForPickup()) {
            throw new InvalidArgumentException('Pick up this ticket first.');
        }

        if ($comment && ($task->source !== Task::SOURCE_JIRA || ! $task->project->organisation->hasJiraSite())) {
            throw new InvalidArgumentException('This task is not linked to a Jira ticket.');
        }

        if ($comment && $task->hasOpenPullRequest()) {
            throw new InvalidArgumentException('This task has an open pull request, so a comment can\'t finish it. Reject the plan without one.');
        }

        $note = filled($note) ? trim($note) : null;

        DB::transaction(function () use ($plan, $actor, $note, $comment): void {
            $plan = $this->lockedLatest($plan);
            $task = $plan->task;

            if ($task->messages()->where('status', TaskMessage::STATUS_QUEUED)->exists()) {
                throw new InvalidArgumentException('Wait for the agent to finish replying first.');
            }

            $plan->update(['status' => TaskPlan::STATUS_REJECTED, 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_note' => $note]);
            $task->update(['plan_reviewer_id' => null, 'status' => match (true) {
                $task->hasOpenPullRequest() => Task::STATUS_PR_OPEN,
                $comment => Task::STATUS_PLANNING,
                default => Task::STATUS_NOT_NEEDED,
            }]);

            $this->audit->record($task->project->organisation, $actor, 'task.plan_rejected', $plan, ['task_id' => $task->id, 'version' => $plan->version, 'comment' => $comment]);

            // Kept in the conversation even when Pilot isn't asked for anything, so it knows if someone writes again later.
            if (! $comment) {
                $task->messages()->create(['user_id' => $actor->id, 'role' => TaskMessage::ROLE_USER, 'body' => $this->rejection($plan, $note)]);
            }
        });

        if ($comment) {
            $this->tasks->sendMessage($task->fresh(), $actor, $this->rejection($plan, $note)."\n\nDraft a comment for {$task->external_id} instead.");
        }
    }

    private function rejection(TaskPlan $plan, ?string $note): string
    {
        return $note === null ? "Plan v{$plan->version} rejected: it isn't needed." : "Plan v{$plan->version} rejected: {$note}";
    }

    /**
     * Finishes a task whose plan was rejected in favour of a comment, without posting one.
     *
     * @throws InvalidArgumentException
     */
    public function finishWithoutComment(TaskPlan $plan, User $actor): void
    {
        DB::transaction(function () use ($plan, $actor): void {
            $task = Task::whereKey($plan->task_id)->lockForUpdate()->firstOrFail();

            if ($task->latestPlan()?->id !== $plan->id || ! $task->takesCommentInsteadOfPlan() || ! in_array($task->status, [Task::STATUS_PLANNING, Task::STATUS_COMMENT_READY], true)) {
                throw new InvalidArgumentException('There is no comment to skip on this task.');
            }

            if ($task->messages()->whereIn('status', [TaskMessage::STATUS_PENDING, TaskMessage::STATUS_QUEUED])->exists()) {
                throw new InvalidArgumentException('Wait for the agent to finish replying first.');
            }

            $draft = $task->jiraComments()->where('status', JiraComment::STATUS_PROPOSED)->first();

            // It may already be on the ticket, so "finished without a comment" could be untrue. Posting again settles it.
            if ($draft && in_array($this->deliveries->state($task, 'reply:'.$draft->id), [JiraDelivery::STATUS_SENDING, JiraDelivery::STATUS_UNCONFIRMED], true)) {
                throw new InvalidArgumentException('Jira hasn\'t confirmed whether it took this comment. Choose Post to Jira again in two minutes: Pilot checks the ticket first, so it isn\'t posted twice.');
            }

            $draft?->update(['status' => JiraComment::STATUS_SUPERSEDED]);
            $task->update(['status' => Task::STATUS_NOT_NEEDED]);
            $this->audit->record($task->project->organisation, $actor, 'task.finished_without_comment', $task, ['version' => $plan->version]);
        });
    }

    /**
     * Adds a repository to a task that is already under way. A plan covers only the repositories
     * it was written for, so this is a material change (A47): a plan still waiting for approval is
     * set aside, any approvals on it with it, and Pilot is asked for a new one. The task also moves
     * to the stricter workflow when the new repository asks for more plan approvals.
     *
     * @throws InvalidArgumentException
     */
    public function addRepository(Task $task, ProjectRepository $repository, User $actor): void
    {
        if ($task->status === Task::STATUS_IMPLEMENTING) {
            throw new InvalidArgumentException('Pilot is writing the approved change. Add the repository once it has finished, and it will plan the extra work for approval.');
        }

        if (in_array($task->status, [...Task::FINISHED, ...Task::DONE_WITHOUT_CHANGE], true)) {
            throw new InvalidArgumentException('This task is finished. Start a new task for work on another repository.');
        }

        if ($task->messages()->whereIn('status', [TaskMessage::STATUS_PENDING, TaskMessage::STATUS_QUEUED])->exists()) {
            throw new InvalidArgumentException('Wait for the agent to finish replying first.');
        }

        if ($task->repositories()->whereKey($repository->id)->exists()) {
            throw new InvalidArgumentException("{$repository->full_name} is already on this task.");
        }

        DB::transaction(function () use ($task, $repository, $actor): void {
            $this->repositories->add($task, $repository, $actor);
            $organisation = $task->project->organisation;

            $needed = $this->workflows->currentVersionFor($repository);
            if ($needed->settings()->planApprovals > $this->workflows->settingsFor($task)->planApprovals) {
                $task->update(['workflow_version_id' => $needed->id]);
                $this->audit->record($organisation, $actor, 'task.workflow_changed', $task, ['reason' => 'repository_added', 'workflow_version_id' => $needed->id]);
            }

            $plan = $task->plans()->reorder('version', 'desc')->lockForUpdate()->first();
            if ($plan && $plan->status === TaskPlan::STATUS_PROPOSED) {
                $plan->approvers()->detach();
                $plan->update([
                    'status' => TaskPlan::STATUS_CHANGES_REQUESTED, 'decided_by' => $actor->id, 'decided_at' => now(),
                    'decision_note' => "{$repository->full_name} was added to the task after this plan was written, so it needs a new plan and a fresh approval.",
                ]);
                $task->update(['status' => Task::STATUS_PLANNING]);
                $this->audit->record($organisation, $actor, 'task.plan_approval_invalidated', $plan, ['task_id' => $task->id, 'version' => $plan->version, 'reason' => 'repository_added']);
            }
        });

        $this->tasks->sendMessage($task->fresh(), $actor, "I added {$repository->full_name} to this task. Update the plan to say what has to change there, so it can be approved.");
    }

    private function lockedLatest(TaskPlan $plan): TaskPlan
    {
        $fresh = TaskPlan::whereKey($plan->id)->lockForUpdate()->first();

        if (! $fresh || $fresh->status !== TaskPlan::STATUS_PROPOSED) {
            throw new InvalidArgumentException('This plan has already been decided or replaced by a newer one.');
        }

        if ($fresh->task->messages()->where('status', TaskMessage::STATUS_PENDING)->exists()) {
            throw new InvalidArgumentException('Wait for the agent to finish replying first.');
        }

        return $fresh;
    }
}
