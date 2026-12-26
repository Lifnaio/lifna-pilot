<?php

namespace App\Services\Tasks;

use App\Jobs\ImplementApprovedPlan;
use App\Models\JiraProjectLink;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\TaskRepository;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Jira\JiraCommentService;
use App\Services\Jira\JiraFollowThrough;
use App\Services\Workflows\WorkflowService;
use Illuminate\Support\Collection;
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
        private readonly JiraCommentService $comments,
        private readonly PullRequestTargets $targets,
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
        $halfBuilt = $task->partBuiltPlan() !== null;

        // Looked up before the transaction: it asks GitHub or GitLab.
        $target = preg_match('#<add_to>(.*?)</add_to>#s', (string) $reply->body, $named) ? $this->targets->propose($task, trim($named[1])) : null;
        // Work added to a pull request already starts from its branch.
        $buildsOn = $target === null && preg_match('#<builds_on>(.*?)</builds_on>#s', (string) $reply->body, $beneath) ? $this->targets->foundation($task, trim($beneath[1])) : null;

        $plan = DB::transaction(function () use ($task, $reply, $match, $target, $buildsOn): TaskPlan {
            Task::lockRow($task->id);
            // A new plan replaces any earlier one, so an old approval can never apply to new content.
            $task->plans()->whereIn('status', [TaskPlan::STATUS_PROPOSED, TaskPlan::STATUS_APPROVED])
                ->update(['status' => TaskPlan::STATUS_SUPERSEDED]);
            // A comment drafted in place of a rejected plan no longer fits once there is a new one to decide.
            $this->comments->supersedeDrafts($task);
            // A review was asked for one version; the new one is anyone's again.
            $task->update(['plan_reviewer_id' => null]);

            // Test steps may sit inside the plan or just after it; either way they are approved with it.
            $steps = preg_match('#<test_steps>(.*?)</test_steps>#s', (string) $reply->body, $stepsMatch) ? trim($stepsMatch[1]) : '';

            $plan = $task->plans()->create([
                'task_message_id' => $reply->id,
                'version' => (int) $task->plans()->max('version') + 1,
                'body' => trim(preg_replace(['#<test_steps>.*?</test_steps>#s', '#<merge_order>.*?</merge_order>#s', '#<add_to>.*?</add_to>#s', '#<builds_on>.*?</builds_on>#s'], '', $match[1])),
                'target' => $target,
                'builds_on' => $buildsOn,
                // The copies this reply was written from, so what is approved and built is what was looked at.
                'designs' => $reply->designs,
                'test_steps' => $steps === '' ? null : mb_substr($steps, 0, self::MAX_TEST_STEPS),
            ]);

            $this->repositories->order($task, preg_match('#<merge_order>(.*?)</merge_order>#s', (string) $reply->body, $order) ? preg_split('/\R/', trim($order[1])) : []);

            $reply->update(['body' => trim(preg_replace(['#<plan>.*?</plan>#s', '#<test_steps>.*?</test_steps>#s', '#<merge_order>.*?</merge_order>#s', '#<add_to>.*?</add_to>#s', '#<builds_on>.*?</builds_on>#s'], '', (string) $reply->body))]);
            $task->update(['status' => Task::STATUS_PLAN_READY]);

            return $plan;
        });

        // The team chose to let Pilot fix its own failing checks without waiting for approval (A17),
        // up to the workflow's limit (A45). Past it the plan waits for a person like any other.
        // Nor does a plan ever approve itself on to, or on top of, somebody else's pull request: a person sees which one first.
        // Nor while an earlier plan is half built: the new one replaces it, so a person sees what becomes of the rest.
        if ($undecided === TaskPlan::STATUS_PROPOSED || $target !== null || $buildsOn !== null || $halfBuilt) {
            return $plan;
        }

        // Deleting is approved by someone who has seen which files go (A76), so neither shortcut below applies.
        if (PlanSections::deletions($plan->body) !== []) {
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
     *
     * A plan that adds to a pull request somebody else opened takes $confirmed too: the pull request and branch the
     * person was shown, so nothing is pushed anywhere they didn't agree to.
     *
     * @param  array{number: int, branch: string}|null  $confirmed
     */
    public function approve(TaskPlan $plan, ?User $actor, ?string $note = null, ?array $confirmed = null): void
    {
        if ($plan->task->isWaitingForPickup()) {
            throw new InvalidArgumentException('Pick up this ticket first.');
        }

        $target = $plan->target === null ? null : $this->confirmedTarget($plan, $actor, $confirmed);
        $this->checkFoundation($plan);

        [$plan, $progress, $approved] = DB::transaction(function () use ($plan, $actor, $note, $target): array {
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
            if ($actor) {
                // A ticket comment from before the plan was part of what they decided on.
                $task->jiraCommentRead($plan->task_message_id ?? 0);
            }
            $this->audit->record($task->project->organisation, $actor, $actor ? 'task.plan_approved' : 'task.plan_approved_automatically', $plan, array_filter(['task_id' => $task->id, 'version' => $plan->version, 'reason' => $note]));

            if ($target !== null && $actor) {
                $plan->update(['target' => $target]);
                $this->targets->follow($plan, $actor);
                $task->refresh();
            }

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

    /**
     * Builds the files an approved plan's build left out. They were approved with the plan, so this carries that approval
     * out and never stands in for one: a plan that has been replaced can't be built on.
     *
     * @throws InvalidArgumentException
     */
    public function buildRest(TaskPlan $plan, User $actor): void
    {
        [$plan, $progress] = DB::transaction(function () use ($plan, $actor): array {
            $plan = $this->lockedPartBuilt($plan);
            $task = $plan->task;

            if ($plan->status !== TaskPlan::STATUS_APPROVED || $task->latestPlan()?->id !== $plan->id) {
                throw new InvalidArgumentException("Plan v{$plan->version} has been replaced by a newer one. Ask Pilot in the chat for a plan for the rest.");
            }

            $names = $task->unbuiltFiles($plan);
            foreach ($task->openLegs() as $leg) {
                if (isset($names[$leg->repository?->full_name])) {
                    $plan->recordBuild([...$plan->buildIn($leg->project_repository_id), 'rest' => true]);
                }
            }

            $task->update(['status' => Task::STATUS_IMPLEMENTING]);
            $this->audit->record($task->project->organisation, $actor, 'task.plan_rest_requested', $plan, ['task_id' => $task->id, 'version' => $plan->version, 'files' => collect($names)->flatten()->count()]);

            return [$plan, $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_PENDING])];
        });

        ImplementApprovedPlan::dispatchAfterResponse($plan, $progress);
    }

    /**
     * A person looked at what is missing and chose to go on without it, so the review and testing follow as usual.
     *
     * @throws InvalidArgumentException
     */
    public function acceptAsBuilt(TaskPlan $plan, User $actor): void
    {
        DB::transaction(function () use ($plan, $actor): void {
            $plan = $this->lockedPartBuilt($plan);
            $files = collect($plan->task->unbuiltFiles($plan))->flatten()->count();
            $plan->update(['build' => [...$plan->build, 'accepted_by' => $actor->id]]);
            $this->audit->record($plan->task->project->organisation, $actor, 'task.plan_accepted_part_built', $plan, ['task_id' => $plan->task_id, 'version' => $plan->version, 'files' => $files]);
            $plan->task->touch();
        });
    }

    private function lockedPartBuilt(TaskPlan $plan): TaskPlan
    {
        $task = Task::lockRow($plan->task_id);

        if ($task->status !== Task::STATUS_PR_OPEN || $task->isArchived() || $task->partBuiltPlan()?->id !== $plan->id) {
            throw new InvalidArgumentException('Nothing in this plan is waiting to be built.');
        }

        if ($task->messages()->whereIn('status', [TaskMessage::STATUS_PENDING, TaskMessage::STATUS_QUEUED])->exists()) {
            throw new InvalidArgumentException('Wait for the agent to finish replying first.');
        }

        return $plan->fresh()->setRelation('task', $task);
    }

    /**
     * @param  array{number: int, branch: string}|null  $confirmed
     * @return array<string, mixed> the target as it is now
     *
     * @throws InvalidArgumentException
     */
    private function confirmedTarget(TaskPlan $plan, ?User $actor, ?array $confirmed): array
    {
        $label = $plan->targetLabel();

        $this->assertUndecided($plan);
        $target = $this->targets->again($plan);

        if (! $target['temporary']) {
            $plan->update(['target' => $target]);
        }

        if ($target['blocked'] !== null) {
            throw new InvalidArgumentException("Pilot can't add commits to {$label}. {$target['blocked']}");
        }

        if (! $actor || $confirmed === null || $confirmed['number'] !== $target['number'] || $confirmed['branch'] !== $target['branch']) {
            throw new InvalidArgumentException("Confirm that Pilot may push to {$target['branch']} for {$label} before approving.");
        }

        return $target;
    }

    /**
     * What the plan builds on may have merged, closed or moved while the plan waited.
     *
     * @throws InvalidArgumentException
     */
    private function checkFoundation(TaskPlan $plan): void
    {
        if ($plan->builds_on === null) {
            return;
        }

        $label = $plan->buildsOnLabel();
        $this->assertUndecided($plan);
        $now = $this->targets->foundationNow($plan);

        if (! ($now['temporary'] ?? false)) {
            $plan->update(['builds_on' => $now]);
        }

        if (($now['blocked'] ?? null) !== null) {
            throw new InvalidArgumentException("Pilot can't build on {$label}. {$now['blocked']}");
        }
    }

    /** Someone who is about to be told it was already decided shouldn't cause a lookup or change what the plan says. */
    private function assertUndecided(TaskPlan $plan): void
    {
        if ($plan->fresh()?->status !== TaskPlan::STATUS_PROPOSED) {
            throw new InvalidArgumentException('This plan has already been decided or replaced by a newer one.');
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

            $task->jiraCommentRead($plan->task_message_id ?? 0);
            $this->audit->record($task->project->organisation, $actor, 'task.plan_rejected', $plan, ['task_id' => $task->id, 'version' => $plan->version, 'comment' => $comment]);

            // With the decision, so a crash can't leave a rejected plan and nobody asked for the comment.
            if ($comment) {
                $this->tasks->sendMessage($task, $actor, $this->rejection($plan, $note)."\n\nDraft a comment for {$task->external_id} instead.");

                return;
            }

            // Kept in the conversation even when Pilot isn't asked for anything, so it knows if someone writes again later.
            $task->messages()->create(['user_id' => $actor->id, 'role' => TaskMessage::ROLE_USER, 'body' => $this->rejection($plan, $note)]);
        });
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
            $task = Task::lockRow($plan->task_id);

            if ($task->latestPlan()?->id !== $plan->id || ! $task->takesCommentInsteadOfPlan() || ! in_array($task->status, [Task::STATUS_PLANNING, Task::STATUS_COMMENT_READY], true)) {
                throw new InvalidArgumentException('There is no comment to skip on this task.');
            }

            if ($task->messages()->whereIn('status', [TaskMessage::STATUS_PENDING, TaskMessage::STATUS_QUEUED])->exists()) {
                throw new InvalidArgumentException('Wait for the agent to finish replying first.');
            }

            // One may already be on the ticket, so "finished without a comment" could be untrue. Posting again settles it.
            if (! $this->comments->supersedeDrafts($task)) {
                throw new InvalidArgumentException('Jira hasn\'t confirmed whether it took this comment. Choose Post to Jira again in two minutes: Pilot checks the ticket first, so it isn\'t posted twice.');
            }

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

            Task::lockRow($task->id);
            $plan = $task->plans()->reorder('version', 'desc')->lockForUpdate()->first();
            // An approved plan that failed before it was built goes too, or Try again would build it in a repository it never covered.
            if ($plan && ($plan->status === TaskPlan::STATUS_PROPOSED || ($plan->status === TaskPlan::STATUS_APPROVED && $task->fresh()->status === Task::STATUS_APPROVED))) {
                $this->setAside($task, $plan, $actor, 'repository_added', "{$repository->full_name} was added to the task after this plan was written, so it needs a new plan and a fresh approval.");
            }
        });

        $this->tasks->sendMessage($task->fresh(), $actor, "I added {$repository->full_name} to this task. Update the plan to say what has to change there, so it can be approved.");
    }

    /**
     * Takes a repository off a task that is already under way. A plan that says nothing changes there reads the same
     * without it, so its approval stands, and a build that had stopped carries on. Otherwise this is a material change
     * (A47): the plan is set aside, approvals with it, and Pilot is asked for a new one.
     *
     * @return bool whether the plan, and any approval of it, still stands
     *
     * @throws InvalidArgumentException
     */
    public function removeRepository(Task $task, ProjectRepository $repository, User $actor): bool
    {
        [$ask, $kept, $build] = DB::transaction(function () use ($task, $repository, $actor): array {
            $task = Task::lockRow($task->id);

            $rows = TaskRepository::query()->where('task_id', $task->id)->lockForUpdate()->get();
            $row = $rows->firstWhere('project_repository_id', $repository->id)
                ?? throw new InvalidArgumentException("{$repository->full_name} isn't on this task.");

            if ($reason = $this->keepsRepository($task, $rows, $row, $repository->full_name)) {
                throw new InvalidArgumentException($reason);
            }

            $plan = $task->plans()->reorder('version', 'desc')->lockForUpdate()->first();
            [$kept, $written] = $this->standsWithout($plan, $rows, $row, $repository->full_name);

            $this->repositories->remove($task, $repository, $actor);

            if (! $kept) {
                if (in_array($plan?->status, [TaskPlan::STATUS_PROPOSED, TaskPlan::STATUS_APPROVED], true)) {
                    $this->setAside($task, $plan, $actor, 'repository_removed', "{$repository->full_name} was taken off the task after this plan was written, so it needs a new plan and a fresh approval.");
                }

                // After a rejected plan the team has asked for something else, so Pilot isn't sent back to planning.
                return [$plan?->status !== TaskPlan::STATUS_REJECTED, false, null];
            }

            $stopped = $task->status === Task::STATUS_APPROVED && $plan->status === TaskPlan::STATUS_APPROVED;
            $last = $task->messages()->reorder('id', 'desc')->first();
            if ($stopped && $last?->role === TaskMessage::ROLE_ASSISTANT && $last->status === TaskMessage::STATUS_FAILED) {
                // As Try again does: the failure is answered by what follows.
                $last->delete();
            }

            $task->messages()->create(['user_id' => $actor->id, 'role' => TaskMessage::ROLE_USER,
                'body' => "I removed {$repository->full_name} from this task. The rest of plan v{$plan->version} is unchanged".($plan->status === TaskPlan::STATUS_APPROVED ? ', so its approval still stands.' : '.')]);

            if (! $stopped) {
                return [false, true, null];
            }

            $task->update(['status' => $written ? Task::STATUS_PR_OPEN : Task::STATUS_IMPLEMENTING]);

            return [false, true, $written ? null : [$plan, $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_PENDING])]];
        });

        if ($build) {
            ImplementApprovedPlan::dispatchAfterResponse(...$build);
        }

        if ($ask) {
            $this->tasks->sendMessage($task->fresh(), $actor, "I removed {$repository->full_name} from this task. Update the plan without it, so it can be approved.");
        }

        return $kept;
    }

    /**
     * The repositories that can be taken off this task now, and what doing so means, in words for the confirmation.
     *
     * @return array<int, array{name: string, consequence: string}> by repository id
     */
    public function removable(Task $task): array
    {
        $rows = TaskRepository::query()->where('task_id', $task->id)->with('repository')->get();
        $plan = $task->latestPlan();

        return $rows->filter(fn (TaskRepository $row) => $row->repository && $this->keepsRepository($task, $rows, $row, $row->repository->full_name) === null)
            ->mapWithKeys(function (TaskRepository $row) use ($task, $rows, $plan): array {
                [$kept, $written] = $this->standsWithout($plan, $rows, $row, $row->repository->full_name);
                $approved = $plan?->status === TaskPlan::STATUS_APPROVED;

                return [$row->project_repository_id => ['name' => $row->repository->full_name, 'consequence' => match (true) {
                    $kept && $written => 'The other repositories already have their changes, so the approval stands and the task moves on to review.',
                    $kept && $approved && $task->status === Task::STATUS_APPROVED => "Plan v{$plan->version} changes nothing there, so its approval stands. Pilot carries on with the other repositories straight away.",
                    $kept => "Plan v{$plan->version} changes nothing there, so the plan stays as it is.",
                    $approved => "Plan v{$plan->version} may change something there, so Pilot writes a new plan without it. You approve that before any code is written.",
                    default => 'Pilot updates the plan without it. Nothing is written until the plan is approved.',
                }]];
            })->all();
    }

    /**
     * Why a repository has to stay on the task for now, or null when it can go.
     *
     * @param  Collection<int, TaskRepository>  $rows
     */
    private function keepsRepository(Task $task, Collection $rows, TaskRepository $row, string $name): ?string
    {
        return match (true) {
            $task->isWaitingForPickup() => 'Pick up this ticket first.',
            $task->status === Task::STATUS_IMPLEMENTING => 'Pilot is writing the approved change. Stop it first, or remove the repository once it has finished.',
            in_array($task->status, [...Task::FINISHED, ...Task::DONE_WITHOUT_CHANGE], true) => 'This task is finished, so its repositories can\'t be changed.',
            $task->messages()->whereIn('status', [TaskMessage::STATUS_PENDING, TaskMessage::STATUS_QUEUED])->exists() => 'Wait for the agent to finish replying first.',
            $rows->count() < 2 => 'A task needs a repository. Add the right one first, then remove this one.',
            $row->isOpen() => "Pilot has an open pull request in {$name}. Close it first, then remove the repository.",
            $rows->contains(fn (TaskRepository $each) => $each->status === Task::STATUS_MERGED) => 'Part of this task has already merged, so its repositories can\'t be changed.',
            default => null,
        };
    }

    /**
     * Whether the plan reads the same without this repository, and whether that is because every other repository already
     * has its part of the approved plan, so there is nothing left to approve again.
     *
     * @param  Collection<int, TaskRepository>  $rows
     * @return array{0: bool, 1: bool}
     */
    private function standsWithout(?TaskPlan $plan, Collection $rows, TaskRepository $row, string $name): array
    {
        if (! in_array($plan?->status, [TaskPlan::STATUS_PROPOSED, TaskPlan::STATUS_APPROVED], true)) {
            return [false, false];
        }

        $rest = $rows->reject(fn (TaskRepository $each) => $each->is($row));
        $written = $plan->status === TaskPlan::STATUS_APPROVED && $rest->contains(fn (TaskRepository $each) => $each->isOpen())
            && $rest->every(fn (TaskRepository $each) => $each->implemented_plan_id === $plan->id);

        return [$written || PlanSections::leavesAlone($plan->body, $name)
            || ($row->status === TaskRepository::STATUS_UNCHANGED && $row->implemented_plan_id === $plan->id && ! PlanSections::expectsChange($plan->body, $name)), $written];
    }

    /** A plan that no longer matches the task's repositories, with any approval of it, makes way for a new one. */
    private function setAside(Task $task, TaskPlan $plan, User $actor, string $reason, string $note): void
    {
        $plan->approvers()->detach();
        $plan->update(['status' => TaskPlan::STATUS_CHANGES_REQUESTED, 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_note' => $note]);
        $task->update(['status' => Task::STATUS_PLANNING, 'plan_reviewer_id' => null]);
        $this->audit->record($task->project->organisation, $actor, 'task.plan_approval_invalidated', $plan, ['task_id' => $task->id, 'version' => $plan->version, 'reason' => $reason]);
    }

    private function lockedLatest(TaskPlan $plan): TaskPlan
    {
        Task::lockRow($plan->task_id);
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
