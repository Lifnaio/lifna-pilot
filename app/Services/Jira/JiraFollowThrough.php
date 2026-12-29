<?php

namespace App\Services\Jira;

use App\Jobs\MoveJiraTicket;
use App\Models\AuditEvent;
use App\Models\JiraAppInstallation;
use App\Models\JiraConnection;
use App\Models\JiraDelivery;
use App\Models\JiraProjectLink;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\TaskTestRun;
use App\Models\TicketSuggestion;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Workflows\WorkflowService;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Keeps a Jira ticket in step with its task: at each step it moves the ticket, assigns it and comments as the task's workflow says for
 * its Jira project (A99), asking a person first unless the workflow says not to. It can comment with the approved plan, the pull request link and the plan's test steps. Runs as the Pilot
 * app where the team turned it on, otherwise as the person who picked the ticket up, so Jira's own workflow and
 * permissions decide what is allowed. Nothing here can stop the task itself: a move that fails is audited and noted
 * in the task chat.
 */
class JiraFollowThrough
{
    private const MAX_COMMENT = 30000;

    private const ASSIGN_LOCK_SECONDS = 45;

    private const ASSIGN_WAIT_SECONDS = 10;

    private const UPDATE_ACTIONS = ['jira.status_moved', 'jira.plan_commented', 'jira.pull_request_commented', 'jira.test_steps_commented', 'jira.test_result_commented', 'jira.assigned', 'jira.assigned_to_owner', 'jira.status_move_failed', 'jira.assign_failed'];

    private bool $finishing = false;

    public function __construct(
        private readonly JiraClient $jira,
        private readonly JiraConnectionService $connections,
        private readonly JiraPeople $people,
        private readonly JiraApp $app,
        private readonly AuditLogger $audit,
        private readonly WorkflowService $workflows,
        private readonly JiraDeliveries $deliveries,
    ) {}

    /** Called as the request or command starts finishing, after its response has been sent. */
    public function finishing(): void
    {
        $this->finishing = true;
    }

    /** Called as a task reaches a stage. Does nothing unless the ticket's Jira project asked for something at it. */
    public function reached(Task $task, string $stage): void
    {
        $link = $this->linkFor($task);

        if (! $link) {
            return;
        }

        if (! in_array($stage, [JiraProjectLink::STAGE_PICKED_UP, JiraProjectLink::STAGE_PLAN_APPROVED], true)) {
            $task->withdrawPickupAssignment();
        }

        $sends = $this->automatic($task, $link, $stage);
        $target = $sends['target'] === null ? $link->statusFor($stage) : null;
        $comments = $sends['comments'] === [] && $this->comments($task, $link, $stage) !== [];
        $assign = ! $sends['assign'] && $link->assignsAt($stage);

        // Whatever the workflow doesn't say to do by itself waits for a person to accept, change or decline it (A46, A99).
        if ($target !== null || $comments || $assign) {
            $this->suggest($task, $stage, $target, $comments, $assign);
        } elseif ($sends['target'] !== null || $sends['comments'] !== []) {
            // An unanswered suggestion for this stage, from before a workflow or rule changed, would offer what is sent now.
            $this->replacePending($task, $stage);
        }

        if ($sends['target'] !== null || $sends['comments'] !== [] || $sends['assign']) {
            $send = fn () => MoveJiraTicket::dispatchSync($task, $stage);

            // Deferred callbacks run before after-response jobs, so the agent's work, which can take minutes and be
            // cut off by the host, never holds this up. Always, because the change it reports has already been saved.
            // Once the request or command is finishing, deferred callbacks have already run, so a stage reached inside
            // an after-response job (a pull request opening, a plan approved by Fix and push) is sent now.
            $this->finishing ? $send() : defer($send, always: true);
        }
    }

    /**
     * What the workflow says to do at a stage without asking anyone.
     *
     * @return array{target: ?string, comments: list<array{0: string, 1: string, 2: TaskPlan|TaskTestRun|null}>, assign: bool}
     */
    private function automatic(Task $task, JiraProjectLink $link, string $stage): array
    {
        $moves = $link->movesAutomatically($stage);

        return [
            'target' => $moves ? $link->statusFor($stage) : null,
            'comments' => $link->commentsAutomatically($stage) ? $this->comments($task, $link, $stage) : [],
            'assign' => $moves && $link->assignsAt($stage),
        ];
    }

    /** Records what Pilot would send for this stage, replacing an unanswered suggestion for the same stage. */
    private function suggest(Task $task, string $stage, ?string $target, bool $comments, bool $assign): TicketSuggestion
    {
        $this->replacePending($task, $stage);

        $suggestion = $task->ticketSuggestions()->create([
            'stage' => $stage,
            'target' => $target,
            'comments' => $comments,
            'assign' => $assign,
        ]);
        $this->audit->record($task->project->organisation, null, 'ticket.update_suggested', $task, ['key' => $task->external_id, 'stage' => $stage]);

        return $suggestion;
    }

    private function replacePending(Task $task, string $stage): void
    {
        $task->ticketSuggestions()->where('stage', $stage)->where('status', TicketSuggestion::STATUS_PENDING)
            ->update(['status' => TicketSuggestion::STATUS_REPLACED]);
    }

    /**
     * Keeps unanswered suggestions true to where the ticket is now: a move it has already made, or gone past, is
     * dropped rather than offered, and a move still to make names the status people know from Jira.
     */
    public function reconcileSuggestions(Task $task, JiraConnection|JiraAppInstallation $connection, string $current, string $category = ''): void
    {
        $pending = $task->ticketSuggestions()->where('status', TicketSuggestion::STATUS_PENDING)
            ->where(fn (Builder $query) => $query->whereNotNull('target')->orWhere('assign', true))->get();
        $link = $pending->isEmpty() ? null : $this->linkFor($task);

        if (! $link) {
            return;
        }

        foreach ($pending as $suggestion) {
            $past = $this->isFurtherOn($link, $suggestion->stage, $current) || $this->wouldGoBack($task, $suggestion->stage, $category);

            if ($past || $suggestion->target === $current) {
                // Once the ticket has gone past this stage, so has giving it to whoever picked it up.
                $assign = $suggestion->assign && ! $past;
                $suggestion->update($suggestion->comments || $assign ? ['target' => null, 'target_name' => null, 'assign' => $assign] : ['status' => TicketSuggestion::STATUS_REPLACED]);
            } elseif ($suggestion->target !== null && $suggestion->target_name === null) {
                $suggestion->update(['target_name' => $this->statusName($task, $connection, $link, $suggestion->target)]);
            }
        }
    }

    /**
     * Statuses Pilot wasn't told about still have a category: a finished ticket isn't reopened, nor one in review put back
     * to started. A merged or archived task has nothing left to start, whatever its ticket says.
     */
    private function wouldGoBack(Task $task, string $stage, string $category): bool
    {
        return $category === 'done'
            || ($stage === JiraProjectLink::STAGE_PICKED_UP && ($task->merged_at !== null || $task->archived_at !== null || ($category === 'indeterminate' && $task->pull_request_url !== null)));
    }

    private function statusName(Task $task, JiraConnection|JiraAppInstallation $connection, JiraProjectLink $link, string $id): ?string
    {
        $cloudId = $task->project->organisation->jira_cloud_id;

        try {
            $statuses = Cache::remember("pilot:jira-status-names:{$cloudId}:{$link->jira_project_key}", 600,
                fn () => collect($this->jira->statuses($connection, $cloudId, $link->jira_project_key))->pluck('name', 'id')->all());
        } catch (Throwable $e) {
            // The suggestion still says which stage it is for.
            Log::info('Jira status names could not be read', ['task_id' => $task->id, 'error' => $e->getMessage()]);

            return null;
        }

        return $statuses[$id] ?? null;
    }

    /**
     * A person accepted a suggestion, perhaps choosing another status ($target) or none at all
     * ($target === ''). The update is sent as it would have been automatically.
     */
    public function accept(TicketSuggestion $suggestion, User $actor, ?string $target = null): void
    {
        $task = $suggestion->task->fresh(['project.organisation', 'creator', 'repository']);
        $link = $task ? $this->linkFor($task) : null;

        $claimed = TicketSuggestion::query()->whereKey($suggestion->id)->where('status', TicketSuggestion::STATUS_PENDING)
            ->update(['status' => TicketSuggestion::STATUS_ACCEPTED, 'decided_by' => $actor->id, 'decided_at' => now(), 'sent_target' => $target ?? $suggestion->target]);

        // Two people pressing Accept, or a ticket whose Jira project was unlinked meanwhile, send nothing twice.
        if (! $claimed || ! $link) {
            return;
        }

        // Part of it may have been withdrawn since this person's page loaded.
        $suggestion->refresh();
        $send = $target === null ? $suggestion->target : ($target === '' ? null : $target);
        $this->audit->record($task->project->organisation, $actor, 'ticket.suggestion_accepted', $task, [
            'key' => $task->external_id, 'stage' => $suggestion->stage, 'suggested' => $suggestion->target, 'sent' => $send, 'changed' => $send !== $suggestion->target,
        ]);
        $this->send($task, $link, $suggestion->stage, $send, $suggestion->comments ? $this->comments($task, $link, $suggestion->stage) : [],
            $suggestion->assign ? $this->ownerAssignment($task, $suggestion->stage) : null, chosen: $target !== null);
    }

    public function decline(TicketSuggestion $suggestion, User $actor): void
    {
        $claimed = TicketSuggestion::query()->whereKey($suggestion->id)->where('status', TicketSuggestion::STATUS_PENDING)
            ->update(['status' => TicketSuggestion::STATUS_DECLINED, 'decided_by' => $actor->id, 'decided_at' => now()]);

        if ($claimed) {
            $task = $suggestion->task;
            $this->audit->record($task->project->organisation, $actor, 'ticket.suggestion_declined', $task, ['key' => $task->external_id, 'stage' => $suggestion->stage]);
        }
    }

    /**
     * The statuses Jira lets this ticket move to right now, for someone changing a suggestion.
     * Empty when Jira can't be asked; the person can still accept or decline.
     *
     * @return list<array{id: string, name: string}>
     */
    public function statusChoices(Task $task, User $actor): array
    {
        $organisation = $task->project->organisation;

        try {
            $connection = $organisation->usesJiraApp() ? $this->app->actor($organisation, null) : $this->connections->connectionFor($organisation, $actor);

            if (! $connection || ! $this->linkFor($task)) {
                return [];
            }

            return collect($this->jira->transitions($connection, $organisation->jira_cloud_id, $task->external_id))
                ->map(fn (array $transition) => ['id' => $transition['to'], 'name' => $transition['to_name'] ?: $transition['to']])
                ->unique('id')->values()->all();
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    /** Does what the workflow says to do at this stage without asking. Anything else is with a person, as a suggestion. */
    public function move(Task $task, string $stage): void
    {
        $task = $task->fresh(['project.organisation', 'creator', 'repository']);
        $link = $task ? $this->linkFor($task) : null;

        if (! $link) {
            return;
        }

        $sends = $this->automatic($task, $link, $stage);
        $this->send($task, $link, $stage, $sends['target'], $sends['comments'], $sends['assign'] ? $this->ownerAssignment($task, $stage) : null, automatic: true);
    }

    /**
     * Gives the ticket to whoever picked it up, where the workflow says to (A99). It shares the testers' lock and looks at the
     * task again just before writing, so a slow or late one never takes the ticket back from whoever has it next.
     *
     * @return Closure(JiraConnection|JiraAppInstallation, ?User, string): void
     */
    private function ownerAssignment(Task $task, string $stage): Closure
    {
        return function (JiraConnection|JiraAppInstallation $connection, ?User $user) use ($task, $stage): void {
            $owner = $task->creator;

            if (! $owner || $task->ticket_assignee_user_id === $owner->id) {
                return;
            }

            $accountId = $this->people->accountId($task, $owner, $connection);
            $holder = $this->newHolder($task, $connection);
            $lock = Cache::lock("pilot:jira-assign:{$task->id}", self::ASSIGN_LOCK_SECONDS);

            try {
                $lock->block(self::ASSIGN_WAIT_SECONDS);
            } catch (LockTimeoutException) {
                $over = $this->pickupOver($task);
                $over === null
                    ? $this->failed($task, $user, $stage, 'Another assignment of this ticket hasn\'t finished yet, so I didn\'t assign it. You can assign it in Jira yourself.')
                    : $this->assignmentLeft($task, $user, $owner, $over);

                return;
            }

            $answered = true;

            try {
                if ($over = $this->pickupOver($task) ?? ($holder === null ? null : "{$holder} has been given it in Jira since.")) {
                    $this->assignmentLeft($task, $user, $owner, $over);

                    return;
                }

                if (Task::withoutGlobalScopes()->whereKey($task->id)->value('ticket_assignee_user_id') === $owner->id) {
                    return;
                }

                if ($accountId === null) {
                    $this->failed($task, $user, $stage, "I couldn't tell for certain which Jira account is {$owner->name}'s, so I didn't assign the ticket. They can link their Atlassian account on Pilot's Jira page.");

                    return;
                }

                $this->jira->assignTo($connection, $task->project->organisation->jira_cloud_id, $task->external_id, $accountId);
                $this->audit->record($task->project->organisation, $user, 'jira.assigned_to_owner', $task, ['key' => $task->external_id, 'user_id' => $owner->id, 'name' => $owner->name, ...$this->as($connection)]);
                $task->forceFill(['ticket_assignee' => mb_substr((string) $owner->name, 0, 255), 'ticket_assignee_user_id' => $owner->id])->saveQuietly();
            } catch (ConnectionException $e) {
                // As for testers: Jira may still act on it, so the next assignment waits until it no longer can.
                $answered = false;

                throw $e;
            } finally {
                if ($answered) {
                    $lock->release();
                }
            }
        };
    }

    /** Why giving the ticket to whoever picked it up is out of date, from the task as it is now. Null while it still holds. */
    private function pickupOver(Task $task): ?string
    {
        $now = $task->fresh();

        return match (true) {
            $now === null || $now->pickupIsOver() => 'The task has moved on since it was picked up.',
            $now->created_by !== $task->created_by => 'Someone else has picked the task up since.',
            // A ticket made for a task that already had a pull request is picked up there and then, so only a new one counts.
            $now->pull_request_url !== null && $task->pull_request_url === null => 'The task has moved on since it was picked up.',
            default => null,
        };
    }

    /** Who holds the ticket in Jira, when that isn't who Pilot last saw there or whoever picked it up. */
    private function newHolder(Task $task, JiraConnection|JiraAppInstallation $connection): ?string
    {
        $seen = $task->fresh();

        // Before the first look at the ticket, nobody can say whether its assignee is new.
        if ($seen?->ticket_checked_at === null) {
            return null;
        }

        $assignee = $this->jira->status($connection, $task->project->organisation->jira_cloud_id, $task->external_id)['assignee'] ?? null;

        return $this->changedHands($seen, $assignee) ? $assignee['name'] : null;
    }

    /**
     * Whether someone gave the ticket to another person since Pilot last read it. Being unassigned, or given to whoever
     * picked it up, leaves nothing to protect.
     *
     * @param  array{name: string, email: ?string}|null  $assignee  who Jira says has it now
     */
    public function changedHands(Task $seen, ?array $assignee): bool
    {
        if ($assignee === null || $seen->ticket_checked_at === null || $assignee['name'] === $seen->ticket_assignee) {
            return false;
        }

        $holder = $this->people->teammate($seen->project->organisation, $assignee)?->id;

        return $holder === null || ! in_array($holder, [$seen->ticket_assignee_user_id, $seen->created_by], true);
    }

    private function assignmentLeft(Task $task, ?User $user, User $owner, string $reason): void
    {
        $task->withdrawPickupAssignment();
        $this->audit->record($task->project->organisation, $user, 'jira.assign_outdated', $task, ['key' => $task->external_id, 'user_id' => $owner->id, 'name' => $owner->name, 'reason' => $reason]);

        $task->messages()->create([
            'role' => TaskMessage::ROLE_ASSISTANT,
            'status' => TaskMessage::STATUS_COMPLETE,
            'body' => "I didn't assign {$task->external_id} to {$owner->name} in Jira. {$reason} Whoever has the ticket now keeps it.",
        ]);
    }

    /**
     * Whether the task page offers Move to UAT: a change with a pull request, from a Jira project that does something
     * at UAT, on a workflow that has UAT at all.
     */
    public function canMoveToUat(Task $task): bool
    {
        $link = $task->pull_request_url && ! $task->isWaitingForPickup() ? $this->linkFor($task) : null;

        return $link !== null
            && in_array(JiraProjectLink::STAGE_UAT, $link->stages(), true)
            && ($link->statusFor(JiraProjectLink::STAGE_UAT) !== null || $link->commentsTestSteps())
            && $this->workflows->settingsFor($task)->uat
            // The test steps cover the whole plan, so testers wait until it is all there.
            && $task->partBuiltPlan() === null;
    }

    /** A person decided the change is ready for testers: moves the ticket to the UAT status and posts the test steps. */
    public function moveToUat(Task $task, User $actor): void
    {
        $task = $task->fresh(['project.organisation', 'creator', 'repository']);

        if (! $task || ! $this->canMoveToUat($task)) {
            return;
        }

        $link = $this->linkFor($task);
        $this->audit->record($task->project->organisation, $actor, 'jira.uat_requested', $task, ['key' => $task->external_id]);
        $this->send($task, $link, JiraProjectLink::STAGE_UAT, $link->statusFor(JiraProjectLink::STAGE_UAT), $this->comments($task, $link, JiraProjectLink::STAGE_UAT), chosen: true);
    }

    /** The latest approved plan with steps for a tester, whichever plan was approved after it. */
    public function testStepsPlan(Task $task): ?TaskPlan
    {
        return $this->approvedPlans($task)->whereNotNull('test_steps')->reorder('version', 'desc')->first();
    }

    /** Whether someone reviewing the pull request can send its test steps to the ticket: a linked ticket that doesn't have these steps yet. */
    public function canPostTestSteps(Task $task): bool
    {
        $link = $task->pull_request_url && ! $task->isWaitingForPickup() ? $this->linkFor($task) : null;
        $plan = $link !== null && $link->purpose !== JiraProjectLink::PURPOSE_SUPPORT ? $this->testStepsPlan($task) : null;

        return $plan !== null && $plan->test_steps_posted_at === null;
    }

    /** What the Jira project's own setting says about test step comments, before a person chooses for one review. */
    public function postsTestSteps(Task $task): bool
    {
        return $this->linkFor($task)?->commentsTestSteps() ?? false;
    }

    /**
     * Whether someone asked for these test steps to go to the ticket and they never arrived, for any reason, a crash
     * included. False while an attempt is still going.
     */
    public function testStepsUnsent(Task $task): bool
    {
        if (! $this->canPostTestSteps($task)) {
            return false;
        }

        $plan = $this->testStepsPlan($task);
        $name = self::deliveryName('jira.test_steps_commented', $plan);

        return ! $this->deliveries->inProgress($task, $name)
            && ($this->deliveries->state($task, $name) !== null || $this->posted($task, 'jira.test_steps_requested', $plan->version));
    }

    /**
     * A person reviewed the pull request and chose to post its test steps, or is trying again.
     *
     * @return bool|null true when they are on the ticket, false when they aren't and the chat says why, null when an earlier attempt may still put them there
     */
    public function postTestSteps(Task $task, User $actor): ?bool
    {
        $task = $task->fresh(['project.organisation', 'creator', 'repository']);
        $plan = $task ? $this->testStepsPlan($task) : null;

        if ($plan?->test_steps_posted_at !== null) {
            return true;
        }
        if (! $plan || ! $this->canPostTestSteps($task)) {
            return false;
        }

        $this->audit->record($task->project->organisation, $actor, 'jira.test_steps_requested', $task, ['key' => $task->external_id, 'version' => $plan->version]);
        $clear = $this->send($task, $this->linkFor($task), JiraProjectLink::STAGE_REVIEWED, null, [$this->testStepsComment($task, $plan)],
            ($tester = $this->testerAwaitingTicket($task)) ? $this->assignment($task, $tester) : null);

        return $plan->fresh()->test_steps_posted_at !== null ? true : ($clear ? false : null);
    }

    /** Whether someone asking for testing can also give the ticket to the tester. */
    public function canAssignTester(Task $task): bool
    {
        $link = $task->isWaitingForPickup() ? null : $this->linkFor($task);

        return $link !== null && $link->purpose !== JiraProjectLink::PURPOSE_SUPPORT;
    }

    /**
     * A person asked someone to test and chose what happens to the ticket: move it to UAT, post the test steps, then give
     * it to the tester, in that order, so the steps are there when Jira tells the tester about the ticket. If Jira
     * can't be used or refuses the steps, it isn't assigned either; retrying the steps then does both.
     *
     * @return array{notes: 'sent'|'waiting'|'failed'|null, assigned: bool|null} null for what wasn't asked for
     */
    public function handToTester(Task $task, User $actor, User $tester, bool $move, bool $notes, bool $assign): array
    {
        $task = $task->fresh(['project.organisation', 'creator', 'repository']);
        $move = $move && $task && $this->canMoveToUat($task);
        // Reviewed may have posted them since this person opened the page.
        $notes = $notes && $task && $this->canPostTestSteps($task);
        $assign = $assign && $task && $this->canAssignTester($task);

        if (! $move && ! $notes && ! $assign) {
            return ['notes' => null, 'assigned' => null];
        }

        $link = $this->linkFor($task);
        $organisation = $task->project->organisation;
        $plan = $notes ? $this->testStepsPlan($task) : null;

        if ($move) {
            $this->audit->record($organisation, $actor, 'jira.uat_requested', $task, ['key' => $task->external_id]);
        }
        if ($plan) {
            $this->audit->record($organisation, $actor, 'jira.test_steps_requested', $task, ['key' => $task->external_id, 'version' => $plan->version]);
        }
        if ($assign) {
            $this->audit->record($organisation, $actor, 'jira.assign_requested', $task, ['key' => $task->external_id, 'tester_id' => $tester->id]);
        }

        $assigned = false;
        $clear = $this->send($task, $link, $move ? JiraProjectLink::STAGE_UAT : JiraProjectLink::STAGE_TESTER_ASKED,
            $move ? $link->statusFor(JiraProjectLink::STAGE_UAT) : null, $plan ? [$this->testStepsComment($task, $plan)] : [],
            $assign ? $this->assignment($task, $tester, $assigned) : null, chosen: $move);

        return [
            'notes' => match (true) {
                $plan === null => null,
                $plan->fresh()->test_steps_posted_at !== null => 'sent',
                default => $clear ? 'failed' : 'waiting',
            },
            'assigned' => $assign ? $assigned : null,
        ];
    }

    /** The current tester, when someone asked for them to be given the ticket and that hasn't happened, for any reason, a crash included. */
    public function testerAwaitingTicket(Task $task): ?User
    {
        // Someone may have assigned it in Jira meanwhile, which Pilot reads from the ticket.
        if ($task->tester_id === null || $task->ticket_assignee_user_id === $task->tester_id) {
            return null;
        }

        $last = AuditEvent::where('subject_type', $task->getMorphClass())->where('subject_id', $task->id)
            ->whereIn('action', ['jira.assign_requested', 'jira.assigned', 'jira.assign_failed', 'jira.assign_left'])->latest('id')->first();

        return $last !== null && ! in_array($last->action, ['jira.assigned', 'jira.assign_left'], true) && ($last->metadata['tester_id'] ?? null) === $task->tester_id ? User::find($task->tester_id) : null;
    }

    /**
     * The Jira accounts to choose from when Pilot couldn't tell which is the tester's.
     *
     * @return Collection<int, array{id: string, name: string, on: string, as: string, updated: ?string}>
     */
    public function accountChoices(Task $task, User $tester): Collection
    {
        return $this->people->choices($task, $tester);
    }

    /** Someone will assign the ticket in Jira themselves, so Pilot stops asking about it for this tester. */
    public function leaveAssignment(Task $task, User $actor, User $tester): void
    {
        $this->audit->record($task->project->organisation, $actor, 'jira.assign_left', $task, ['key' => $task->external_id, 'tester_id' => $tester->id]);
    }

    /**
     * Tries again to give the ticket to the tester. Test steps that still have to reach the ticket go first, so while
     * there are any, retrying those is the way (it assigns the ticket too). Nothing is posted here.
     */
    public function retryAssignment(Task $task, User $actor, User $tester): bool
    {
        $task = $task->fresh(['project.organisation', 'creator', 'repository']);

        if (! $task || ! $this->canAssignTester($task) || $this->testStepsUnsent($task) || ! $this->testerAwaitingTicket($task)?->is($tester)) {
            return false;
        }

        $this->audit->record($task->project->organisation, $actor, 'jira.assign_requested', $task, ['key' => $task->external_id, 'tester_id' => $tester->id]);
        $assigned = false;
        $this->send($task, $this->linkFor($task), JiraProjectLink::STAGE_TESTER_ASKED, null, [], $this->assignment($task, $tester, $assigned));

        return $assigned;
    }

    /** Whether the tester can also put their result on the ticket. */
    public function canPostTestResult(Task $task): bool
    {
        return $this->canAssignTester($task);
    }

    /**
     * A tester recorded a result and left the box ticked, which is the go-ahead for this one comment (A98).
     *
     * @return bool|null true when it is on the ticket, false when it isn't and the chat says why, null when an attempt may still put it there
     */
    public function postTestResult(TaskTestRun $run, User $actor): ?bool
    {
        $task = $run->task->fresh(['project.organisation', 'creator', 'repository']);

        if (! $task || ! $run->hasResult() || ! $this->canPostTestResult($task)) {
            return false;
        }

        $this->audit->record($task->project->organisation, $actor, 'jira.test_result_requested', $task, ['key' => $task->external_id, 'test_run_id' => $run->id]);
        $clear = $this->send($task, $this->linkFor($task), JiraProjectLink::STAGE_TESTED, null, [$this->testResultComment($run)]);

        return $this->testResultPosted($run) ? true : ($clear ? false : null);
    }

    /** The tester unticked the box, so Send to Jira leaves the result and its note in Pilot as well. */
    public function keepTestResult(TaskTestRun $run, User $actor): void
    {
        $this->audit->record($run->task->project->organisation, $actor, 'jira.test_result_kept', $run->task, ['key' => $run->task->external_id, 'test_run_id' => $run->id]);
    }

    /** Why the result that counts now isn't on the ticket, for the task page. Null when it is, or when there is none. */
    public function testResultNotPosted(Task $task): ?string
    {
        $link = $this->canPostTestResult($task) ? $this->linkFor($task) : null;
        $run = $link ? $task->testResult() : null;

        return match (true) {
            $run === null || $this->testResultPosted($run) => null,
            $this->testResultKept($run) => 'The testing result wasn\'t posted: the tester chose to keep it in Pilot.',
            ! $this->testResultWanted($run, $link) => "The testing result wasn't posted: testing comments are off for {$link->jira_project_key}.",
            default => 'The testing result hasn\'t been posted to the ticket yet.',
        };
    }

    /**
     * Whether Send to Jira may post a result nobody ticked the box for: the Jira project takes testing comments, or the
     * ticket already has the test steps, so its readers are waiting for the outcome. A tester's own tick always counts.
     */
    private function testResultWanted(TaskTestRun $run, JiraProjectLink $link): bool
    {
        return $link->commentsTestSteps()
            || $run->task->plans()->whereNotNull('test_steps_posted_at')->exists()
            || $this->deliveries->state($run->task, self::deliveryName('jira.test_result_commented', $run)) !== null
            || $this->testResultChoice($run, 'jira.test_result_requested');
    }

    private function testResultPosted(TaskTestRun $run): bool
    {
        return $this->deliveries->state($run->task, self::deliveryName('jira.test_result_commented', $run)) === JiraDelivery::STATUS_SENT;
    }

    private function testResultKept(TaskTestRun $run): bool
    {
        return $this->testResultChoice($run, 'jira.test_result_kept');
    }

    private function testResultChoice(TaskTestRun $run, string $action): bool
    {
        return AuditEvent::where('subject_type', $run->task->getMorphClass())->where('subject_id', $run->task_id)->where('action', $action)
            ->get(['metadata'])->contains(fn (AuditEvent $event) => (int) ($event->metadata['test_run_id'] ?? 0) === $run->id);
    }

    /** @return array{0: string, 1: string, 2: TaskTestRun} */
    private function testResultComment(TaskTestRun $run): array
    {
        $passed = $run->status === TaskTestRun::STATUS_PASSED;
        $done = $run->stepsDone();
        // Numbered as on the ticket's own test steps, which a list of only the ticked ones wouldn't be.
        $steps = collect($done)->map(fn (string $step, int $number) => "- Step {$number}: ".Str::squish($step))->implode("\n");
        $text = ($passed ? 'Testing passed.' : 'Testing failed.').' '.($run->tester?->name ?? 'A former member').' tested '.$run->commitLabel().' and recorded the result in Pilot.'
            .($done !== [] ? "\n\nSteps done (".count($done).' of '.count($run->steps)."):\n\n{$steps}" : '')
            .(filled($run->note) ? "\n\nTester's note:\n\n{$run->note}" : '');

        return ['jira.test_result_commented', $this->clip($text), $run];
    }

    /** @return Closure(JiraConnection|JiraAppInstallation, ?User, string): void */
    private function assignment(Task $task, User $tester, bool &$assigned = false): Closure
    {
        return function (JiraConnection|JiraAppInstallation $connection, ?User $user, string $who) use ($task, $tester, &$assigned): void {
            $assigned = $this->assign($task, $user, $who, $connection, $tester);
        };
    }

    /** @return array{0: string, 1: string, 2: TaskPlan} */
    private function testStepsComment(Task $task, TaskPlan $plan): array
    {
        $intro = $task->plans()->whereNotNull('test_steps_posted_at')->exists()
            ? 'The change was updated. Use these steps to check it instead of the earlier ones:'
            : 'Ready for testing. Steps to check this change:';

        return ['jira.test_steps_commented', $this->clip("{$intro}\n\n{$plan->test_steps}"), $plan];
    }

    /**
     * Posts the comments a ticket is missing for every stage its task has reached, for tasks whose updates were missed or
     * came before the Jira project asked for them. Skips comments already posted, so pressing it twice changes nothing.
     * Never moves the ticket (A69): the team may have moved it on in Jira since, to a status Pilot knows nothing about.
     *
     * @return array{text: string, complete: bool, off: bool} what is and isn't on the ticket now; `off` when a setting kept a comment back
     */
    public function catchUp(Task $task, User $actor): array
    {
        $task = $task->fresh(['project.organisation', 'creator', 'repository']);
        $link = $task && ! $task->isWaitingForPickup() ? $this->linkFor($task) : null;

        if (! $link) {
            return ['text' => 'Nothing was sent: this ticket\'s Jira project isn\'t connected in your team\'s Jira settings.', 'complete' => false, 'off' => false];
        }

        $reached = array_values(array_filter($link->stages(), fn (string $stage) => match ($stage) {
            JiraProjectLink::STAGE_PICKED_UP => true,
            JiraProjectLink::STAGE_PLAN_APPROVED => $this->approvedPlans($task)->exists(),
            JiraProjectLink::STAGE_PR_OPENED => $task->pull_request_url !== null,
            JiraProjectLink::STAGE_MERGED => $task->merged_at !== null,
            JiraProjectLink::STAGE_COMMENT_POSTED => $task->jiraComments()->whereNotNull('posted_at')->exists(),
            JiraProjectLink::STAGE_UAT => $this->posted($task, 'jira.uat_requested'),
            default => false,
        }));
        $comments = array_merge(...array_map(fn (string $stage) => $this->comments($task, $link, $stage), $reached));

        // Testing can start without the ticket moving to UAT. The steps are due then, but the ticket's status is left alone.
        $testing = $this->testingStarted($task);
        if ($testing && ! in_array(JiraProjectLink::STAGE_UAT, $reached, true)) {
            array_push($comments, ...$this->comments($task, $link, JiraProjectLink::STAGE_UAT));
        }

        $result = $this->canPostTestResult($task) ? $task->testResult() : null;
        if ($result && ! $this->testResultPosted($result) && ! $this->testResultKept($result) && $this->testResultWanted($result, $link)) {
            $comments[] = $this->testResultComment($result);
        }

        $failures = fn (): int => AuditEvent::where('subject_type', $task->getMorphClass())->where('subject_id', $task->id)->where('action', 'jira.status_move_failed')->count();
        $before = $failures();

        $this->audit->record($task->project->organisation, $actor, 'jira.caught_up', $task, ['key' => $task->external_id]);
        $clear = $this->send($task, $link, end($reached), null, $comments);

        return $this->caughtUp($task->fresh(['project.organisation']), $link, $testing, $clear, $failures() > $before);
    }

    /** Moved to UAT, reviewed with the steps ticked, or someone asked to test, themselves included. */
    private function testingStarted(Task $task): bool
    {
        return $this->posted($task, 'jira.uat_requested') || $this->posted($task, 'jira.test_steps_requested') || $task->testRuns()->exists();
    }

    /** @return array{text: string, complete: bool, off: bool} */
    private function caughtUp(Task $task, JiraProjectLink $link, bool $testing, bool $clear, bool $failed): array
    {
        $on = [];
        $off = [];
        $missing = [];

        if ($link->purpose !== JiraProjectLink::PURPOSE_SUPPORT) {
            if ($plan = $this->planToPost($task)) {
                if ($this->posted($task, 'jira.plan_commented', $plan->version)) {
                    $on[] = "plan v{$plan->version}";
                } elseif (! $link->commentsOnPlanApproved()) {
                    $off[] = 'the plan';
                } else {
                    $missing[] = "plan v{$plan->version}";
                }
            }

            if ($steps = $this->testStepsPlan($task)) {
                // Steps from an earlier plan on the ticket don't count: testers need the ones for the change as it is now.
                if ($steps->test_steps_posted_at !== null) {
                    $on[] = 'the test steps';
                } elseif (! $link->commentsTestSteps()) {
                    $off[] = 'the test steps';
                } elseif (! $testing) {
                    $later = 'The test steps can go once testing starts.';
                } else {
                    $missing[] = 'the test steps';
                }
            }

            if ($result = $task->testResult()) {
                if ($this->testResultPosted($result)) {
                    $on[] = 'the testing result';
                } elseif ($this->testResultKept($result)) {
                    $kept = 'The tester chose to keep the testing result in Pilot.';
                } elseif (! $this->testResultWanted($result, $link)) {
                    $off[] = 'the testing result';
                } else {
                    $missing[] = 'the testing result';
                }
            }
        }

        $key = $link->jira_project_key;
        $text = array_filter([
            $on !== [] ? "On {$task->external_id}: ".Arr::join($on, ', ', ' and ').'.' : null,
            $off !== [] ? 'Not posted: '.Arr::join($off, ', ', ' and ').', because '.(count($off) > 1 ? 'those comments are' : 'that comment is')." turned off for {$key}." : null,
            $missing !== [] ? 'Not posted: '.Arr::join($missing, ', ', ' and ').'.' : null,
            $failed ? 'Jira didn\'t take everything. The conversation says why.' : null,
            $clear ? null : 'Jira hasn\'t confirmed an earlier comment yet. Try again in two minutes.',
            $later ?? null,
            $kept ?? null,
        ]);

        return [
            'text' => $text === [] ? "Nothing was waiting to go to {$task->external_id}." : implode(' ', $text),
            'complete' => $off === [] && $missing === [] && $clear && ! $failed,
            'off' => $off !== [],
        ];
    }

    /**
     * Plans a person or the team's rules approved, including ones a later plan has since replaced: the work they
     * approved still happened, so a ticket caught up after a follow-up plan still gets the plan that was built.
     *
     * @return HasMany<TaskPlan, Task>
     */
    private function approvedPlans(Task $task): HasMany
    {
        return $task->plans()->whereIn('status', [TaskPlan::STATUS_APPROVED, TaskPlan::STATUS_SUPERSEDED])->whereNotNull('decided_at');
    }

    /** The name a comment is delivered under, once per task: each plan version's plan and test steps, and each test result, are comments of their own. */
    public static function deliveryName(string $action, TaskPlan|TaskTestRun|null $about = null): string
    {
        return match ($action) {
            'jira.plan_commented' => 'plan:'.$about->version,
            'jira.test_steps_commented' => 'test_steps:'.$about->version,
            'jira.test_result_commented' => 'test_result:'.$about->id,
            'jira.pull_request_commented' => 'pull_request',
        };
    }

    /**
     * The move and each comment are tried on their own, so a refused move never keeps the plan off the ticket.
     *
     * @param  list<array{0: string, 1: string, 2: TaskPlan|TaskTestRun|null}>  $comments
     * @param  ?Closure(JiraConnection|JiraAppInstallation, ?User, string): void  $last  done after the rest, unless a comment failed
     * @param  bool  $chosen  a person named this status, so it isn't second-guessed
     * @param  bool  $automatic  nobody was asked about the move, so it is only made from where the workflow expects the ticket to be
     * @return bool false when a comment is held by an earlier attempt that may still succeed
     */
    private function send(Task $task, JiraProjectLink $link, string $stage, ?string $target, array $comments, ?Closure $last = null, bool $chosen = false, bool $automatic = false): bool
    {
        if ($target === null && $comments === [] && $last === null) {
            return true;
        }

        $organisation = $task->project->organisation;
        $user = $task->creator;
        $member = $user && $user->can('view', $task->project);
        $usesApp = $organisation->usesJiraApp();
        // A team using the Pilot app never falls back to a person: Jira would show the change as theirs.
        $connection = $usesApp ? $this->app->actor($organisation, null) : ($member ? $this->connections->connectionFor($organisation, $user) : null);
        $who = $usesApp ? 'The Pilot app' : $user?->name;

        if (! $connection) {
            $this->failed($task, $user, $stage, match (true) {
                $usesApp => $this->app->unavailableReason($organisation),
                $member => "{$user->name} needs to link their Atlassian account again.",
                default => 'The person who picked it up is no longer in this team.',
            });

            return true;
        }

        $steps = $target === null ? [] : [function () use ($task, $link, $user, $who, $connection, $stage, $target, $chosen, $automatic): bool {
            $this->moveTo($task, $link, $user, $who, $connection, $stage, $target, $chosen, $automatic);

            return true;
        }];

        foreach ($comments as [$action, $text, $about]) {
            $steps[] = fn (): bool => $this->deliveries->post($task, self::deliveryName($action, $about), $connection, $organisation->jira_cloud_id, $user, $text,
                function (JiraDelivery $delivery) use ($organisation, $action, $task, $about): void {
                    $this->audit->record($organisation, $delivery->submitter, $action, $task, [...array_filter([
                        'key' => $task->external_id,
                        'version' => $about instanceof TaskPlan ? $about->version : null,
                        'test_run_id' => $about instanceof TaskTestRun ? $about->id : null,
                    ]), ...$delivery->auditMetadata()]);

                    if ($action === 'jira.test_steps_commented') {
                        $about->update(['test_steps_posted_at' => now()]);
                    }
                });
        }

        if ($last !== null) {
            $steps['last'] = function () use ($last, $connection, $user, $who): bool {
                $last($connection, $user, (string) $who);

                return true;
            };
        }

        $clear = true;
        $reasons = [];
        $commentFailed = false;

        foreach ($steps as $key => $step) {
            if ($key === 'last' && $commentFailed) {
                break;
            }
            // The move, when there is one, comes first.
            $isComment = $key !== 'last' && ($target === null || $key !== 0);
            $before = count($reasons);

            try {
                $clear = $step() && $clear;
            } catch (JiraAppUnavailable) {
                $reasons[] = $this->app->unavailableReason($organisation);
                break;
            } catch (JiraNeedsReconnect) {
                $this->connections->unlink($organisation, $user);
                $reasons[] = "{$user->name} needs to link their Atlassian account again.";
                break;
            } catch (JiraUnconfirmed) {
                $reasons[] = 'Jira didn\'t confirm whether it took the comment. Leave it two minutes before trying again: Pilot checks the ticket first, so nothing is posted twice.';
            } catch (RequestException $e) {
                $reasons[] = match ($e->response->status()) {
                    401, 403 => $usesApp
                        ? 'The Pilot app isn\'t allowed to change this ticket. A Jira admin can give it access to this Jira project.'
                        : "{$user->name}'s Atlassian link isn't allowed to change this ticket. Linking again may help if it was linked before Pilot could write to Jira.",
                    404 => "{$who} can't see this ticket in Jira any more.",
                    default => 'Jira did not accept the change.',
                };
            } catch (ConnectionException) {
                $reasons[] = 'Jira could not be reached.';
            } catch (Throwable $e) {
                // Anything else would only reach the error log, leaving the team to wonder why Jira didn't change.
                report($e);
                $reasons[] = 'Something went wrong while updating Jira.';
            }
            $commentFailed = $commentFailed || ($isComment && count($reasons) > $before);
        }

        foreach (array_unique($reasons) as $reason) {
            $this->failed($task, $user, $stage, $reason);
        }

        return $clear;
    }

    /**
     * One assignment of a ticket at a time, each checking who the tester is just before it writes, so a slow or repeated
     * attempt never puts an earlier tester back over a newer one. Assigning the same person twice changes nothing in Jira.
     */
    private function assign(Task $task, ?User $user, string $who, JiraConnection|JiraAppInstallation $connection, User $tester): bool
    {
        $organisation = $task->project->organisation;

        try {
            $accountId = $this->people->accountId($task, $tester, $connection);
        } catch (RequestException|ConnectionException) {
            $this->assignFailed($task, $user, $tester, 'Jira didn\'t let me look up their account.');

            return false;
        }

        if ($accountId === null && $this->alreadyHolds($task, $user, $connection, $tester)) {
            return true;
        }

        if ($accountId === null) {
            $this->assignFailed($task, $user, $tester, 'I couldn\'t tell for certain which Jira account is theirs, and I don\'t go by name. Someone who approves plans can choose it below, or they can link their Atlassian account on Pilot\'s Jira page.');

            return false;
        }

        // Longer than a call to Jira can take, so a lock left by a process that died frees itself only once its call is over.
        $lock = Cache::lock("pilot:jira-assign:{$task->id}", self::ASSIGN_LOCK_SECONDS);

        try {
            $lock->block(self::ASSIGN_WAIT_SECONDS);
        } catch (LockTimeoutException) {
            $this->assignFailed($task, $user, $tester, 'Another attempt hasn\'t finished yet. Try again in a minute.');

            return false;
        }

        $answered = true;

        try {
            if (Task::whereKey($task->id)->value('tester_id') !== $tester->id) {
                return false;
            }

            $this->jira->assignTo($connection, $organisation->jira_cloud_id, $task->external_id, $accountId);
            $this->audit->record($organisation, $user, 'jira.assigned', $task, ['key' => $task->external_id, 'tester_id' => $tester->id, 'name' => $tester->name, ...$this->as($connection)]);
            // What the next read of the ticket would find; saved quietly for the same reason as there.
            $task->forceFill(['ticket_assignee' => mb_substr((string) $tester->name, 0, 255), 'ticket_assignee_user_id' => $tester->id])->saveQuietly();

            return true;
        } catch (ConnectionException) {
            // Jira may still act on it, so the lock is left to run out rather than let a newer assignment be overtaken.
            $answered = false;
            $this->assignFailed($task, $user, $tester, 'Jira didn\'t answer. Try again in a minute.');

            return false;
        } catch (RequestException $e) {
            $this->assignFailed($task, $user, $tester, match ($e->response->status()) {
                400 => "Jira doesn't let {$tester->name} be assigned tickets in this Jira project.",
                401, 403 => "{$who} isn't allowed to assign tickets in this Jira project.",
                404 => "{$who} can't see this ticket in Jira any more.",
                default => 'Jira did not accept the change.',
            });

            return false;
        } finally {
            if ($answered) {
                $lock->release();
            }
        }
    }

    /**
     * Someone may have given the tester the ticket in Jira before asking for testing here. Nothing is left to assign then,
     * so not knowing their account for certain is no reason to report a failure.
     */
    private function alreadyHolds(Task $task, ?User $user, JiraConnection|JiraAppInstallation $connection, User $tester): bool
    {
        $organisation = $task->project->organisation;

        try {
            $assignee = $this->jira->status($connection, $organisation->jira_cloud_id, $task->external_id)['assignee'] ?? null;
        } catch (RequestException|ConnectionException) {
            return false;
        }

        if ($assignee === null || ! $this->people->teammate($organisation, $assignee)?->is($tester)) {
            return false;
        }

        $this->audit->record($organisation, $user, 'jira.assigned', $task, ['key' => $task->external_id, 'tester_id' => $tester->id, 'name' => $tester->name, 'already' => true, ...$this->as($connection)]);
        $task->forceFill(['ticket_assignee' => mb_substr($assignee['name'], 0, 255), 'ticket_assignee_user_id' => $tester->id])->saveQuietly();

        return true;
    }

    private function assignFailed(Task $task, ?User $user, User $tester, string $reason): void
    {
        $this->audit->record($task->project->organisation, $user, 'jira.assign_failed', $task, ['key' => $task->external_id, 'tester_id' => $tester->id, 'name' => $tester->name, 'reason' => $reason]);

        $task->messages()->create([
            'role' => TaskMessage::ROLE_ASSISTANT,
            'status' => TaskMessage::STATUS_COMPLETE,
            'body' => "I couldn't assign {$task->external_id} to {$tester->name} in Jira. {$reason} They're still the tester in Pilot. You can retry here, or assign the ticket in Jira yourself.",
        ]);
    }

    /**
     * What Pilot does with this task's Jira ticket, for the task page: whether it updates the ticket at all, and how the
     * last update went. Null for tasks that didn't come from Jira.
     *
     * @return array{state: 'unlinked'|'off'|'waiting'|'done'|'failed', key: string, text?: string, at?: Carbon}|null
     */
    public function lastUpdate(Task $task): ?array
    {
        if ($task->source !== Task::SOURCE_JIRA || ! $task->external_id || ! $task->project->organisation->hasJiraSite()) {
            return null;
        }

        $key = (string) strstr($task->external_id, '-', true);
        $link = $this->linkFor($task);

        if (! $link) {
            return ['state' => 'unlinked', 'key' => $key];
        }

        if (! $link->followsThrough()) {
            return ['state' => 'off', 'key' => $key];
        }

        $event = AuditEvent::where('subject_type', $task->getMorphClass())->where('subject_id', $task->id)
            ->whereIn('action', self::UPDATE_ACTIONS)->latest('id')->first();

        if (! $event) {
            return ['state' => 'waiting', 'key' => $key];
        }

        // A failure is out of date once Jira shows the ticket with that tester, whoever put it there.
        $holds = $event->action === 'jira.assign_failed' && $task->ticket_assignee_user_id !== null && $task->ticket_assignee_user_id === ($event->metadata['tester_id'] ?? null);
        $stage = lcfirst(JiraProjectLink::STAGES[$event->metadata['stage'] ?? ''] ?? 'an update');

        return [
            'state' => ! $holds && in_array($event->action, ['jira.status_move_failed', 'jira.assign_failed'], true) ? 'failed' : 'done',
            'key' => $key,
            'at' => $event->created_at,
            'text' => $holds ? 'The ticket is assigned to '.($event->metadata['name'] ?? 'the tester').'.' : match ($event->action) {
                'jira.status_moved' => ($event->metadata['stage'] ?? null) === JiraProjectLink::STAGE_UAT ? 'Moved the ticket to UAT.' : "Moved the ticket for \"{$stage}\".",
                'jira.plan_commented' => 'Commented with plan v'.($event->metadata['version'] ?? '').'.',
                'jira.pull_request_commented' => 'Commented with the pull request.',
                'jira.test_steps_commented' => 'Commented with the test steps.',
                'jira.test_result_commented' => 'Commented with the testing result.',
                'jira.assigned' => ($event->metadata['already'] ?? false) ? 'The ticket was already assigned to '.($event->metadata['name'] ?? 'the tester').'.' : 'Assigned the ticket to '.($event->metadata['name'] ?? 'the tester').'.',
                'jira.assigned_to_owner' => 'Assigned the ticket to '.($event->metadata['name'] ?? 'whoever picked it up').'.',
                'jira.assign_failed' => "Couldn't assign the ticket to ".($event->metadata['name'] ?? 'the tester').'. '.($event->metadata['reason'] ?? ''),
                default => "Couldn't update the ticket for \"{$stage}\". ".($event->metadata['reason'] ?? ''),
            },
        ];
    }

    /**
     * Why the plan a person approved isn't on the ticket, for the task page. Null when it is, when there is no such plan,
     * or when lastUpdate() already says why nothing is sent. `off` when a setting is what keeps it off the ticket.
     *
     * @return array{text: string, off: bool}|null
     */
    public function planNotPosted(Task $task): ?array
    {
        $link = $this->linkFor($task);

        if (! $link || ! $link->followsThrough() || $link->purpose === JiraProjectLink::PURPOSE_SUPPORT) {
            return null;
        }

        $plan = $this->planToPost($task);

        return match (true) {
            ! $plan || $this->posted($task, 'jira.plan_commented', $plan->version) => null,
            ! $link->commentsOnPlanApproved() => ['text' => "Plan v{$plan->version} wasn't posted: plan comments are off for {$link->jira_project_key}.", 'off' => true],
            default => ['text' => "Plan v{$plan->version} hasn't been posted to the ticket yet.", 'off' => false],
        };
    }

    /** The latest plan worth posting. Plans Pilot approved itself only fix failing checks, which testers and ticket watchers don't need. */
    private function planToPost(Task $task): ?TaskPlan
    {
        return $this->approvedPlans($task)->where(fn ($query) => $query->whereNotNull('decided_by')->orWhere('decision_note', '!=', TaskPlan::AUTOMATIC_CHECKS_NOTE))
            ->reorder('version', 'desc')->first();
    }

    /**
     * The comments this Jira project asked for at a stage, as [audit action, text, plan].
     *
     * @return list<array{0: string, 1: string, 2: ?TaskPlan}>
     */
    private function comments(Task $task, JiraProjectLink $link, string $stage): array
    {
        $comments = [];

        if ($stage === JiraProjectLink::STAGE_PLAN_APPROVED && $link->commentsOnPlanApproved()) {
            $plan = $this->planToPost($task);

            if ($plan && ! $this->posted($task, 'jira.plan_commented', $plan->version)) {
                $comments[] = ['jira.plan_commented', $this->clip("Plan v{$plan->version} was approved in Pilot by {$plan->approverName()}.\n\n{$plan->body}"), $plan];
            }
        }

        if ($stage === JiraProjectLink::STAGE_PR_OPENED && $link->commentsOnPullRequest() && $task->pull_request_url && ! $this->posted($task, 'jira.pull_request_commented')) {
            $comments[] = ['jira.pull_request_commented', "Pilot opened a pull request for this ticket: {$task->pull_request_url}", null];
        }

        if ($stage === JiraProjectLink::STAGE_UAT && $link->commentsTestSteps()) {
            $plan = $this->testStepsPlan($task);

            if ($plan && $plan->test_steps_posted_at === null) {
                $comments[] = $this->testStepsComment($task, $plan);
            }
        }

        return $comments;
    }

    /** True when Pilot already posted this comment to the ticket, so a repeated or caught-up stage never posts it twice. */
    private function posted(Task $task, string $action, ?int $version = null): bool
    {
        // Comments from before deliveries were kept are known only from the audit trail.
        return AuditEvent::where('subject_type', $task->getMorphClass())->where('subject_id', $task->id)->where('action', $action)
            ->get(['metadata'])->contains(fn (AuditEvent $event) => $version === null || (int) ($event->metadata['version'] ?? 0) === $version);
    }

    /** Jira refuses comments over 32,767 characters. */
    private function clip(string $text): string
    {
        return mb_strlen($text) > self::MAX_COMMENT ? mb_substr($text, 0, self::MAX_COMMENT - 40)."\n\n(Cut short. The full text is in Pilot.)" : $text;
    }

    private function moveTo(Task $task, JiraProjectLink $link, ?User $user, string $who, JiraConnection|JiraAppInstallation $connection, string $stage, string $target, bool $chosen, bool $automatic): void
    {
        $organisation = $task->project->organisation;
        $status = $this->jira->status($connection, $organisation->jira_cloud_id, $task->external_id);

        if ($status === null) {
            $this->failed($task, $user, $stage, "{$who} can't see this ticket in Jira any more.");

            return;
        }

        $current = $status['id'];

        // Checked again here because the ticket may have moved since the move was suggested. A status someone picked by
        // name, or pressing Move to UAT, is their own decision about where the ticket goes.
        if ($current === $target || (! $chosen && ($this->isFurtherOn($link, $stage, $current) || $this->wouldGoBack($task, $stage, $status['category'])))) {
            return;
        }

        // Someone moved the ticket to a status the workflow says nothing about. Pilot can't know what that means to the team,
        // so it asks instead of moving it on, or back, from there.
        if ($automatic && ! $this->expects($link, $stage, $status)) {
            $asked = $task->ticketSuggestions()->where('stage', $stage)->where('status', TicketSuggestion::STATUS_PENDING)->first();
            ($asked ?? $this->suggest($task, $stage, $target, false, false))
                ->update(['target' => $target, 'target_name' => $this->statusName($task, $connection, $link, $target)]);

            return;
        }

        $transition = collect($this->jira->transitions($connection, $organisation->jira_cloud_id, $task->external_id))->firstWhere('to', $target);

        if (! $transition) {
            $this->failed($task, $user, $stage, 'Jira\'s workflow has no move to that status from where the ticket is now.');

            return;
        }

        $this->jira->transition($connection, $organisation->jira_cloud_id, $task->external_id, $transition['id']);
        $this->audit->record($organisation, $user, 'jira.status_moved', $task, [
            'key' => $task->external_id,
            'stage' => $stage,
            'from' => $current,
            'to' => $target,
            ...($automatic ? ['automatic' => true] : []),
            ...$this->as($connection),
        ]);
    }

    /** Recorded in the audit log, so the trail shows whether Jira saw a person or the Pilot app. */
    private function as(JiraConnection|JiraAppInstallation $connection): array
    {
        return $connection instanceof JiraAppInstallation ? ['as' => 'pilot_app'] : [];
    }

    /** True when the ticket already sits in a status chosen for a later stage, so a late or repeated event never drags it back. */
    private function isFurtherOn(JiraProjectLink $link, string $stage, string $current): bool
    {
        $stages = $link->stages();
        $later = array_slice($stages, array_search($stage, $stages, true) + 1);

        return in_array($current, array_map(fn ($later) => $link->statusFor($later), $later), true);
    }

    /**
     * Whether the ticket is where a task at this stage would have left it: not started, or in a status the workflow chose for an earlier stage.
     *
     * @param  array{id: string, name: string, category: string}  $status
     */
    private function expects(JiraProjectLink $link, string $stage, array $status): bool
    {
        $stages = $link->stages();
        $earlier = array_slice($stages, 0, (int) array_search($stage, $stages, true));

        return $status['category'] === 'new' || in_array($status['id'], array_map(fn (string $before) => $link->statusFor($before), $earlier), true);
    }

    private function failed(Task $task, ?User $user, string $stage, string $reason): void
    {
        Log::info('Jira ticket not updated.', ['task_id' => $task->id, 'stage' => $stage]);

        $this->audit->record($task->project->organisation, $user, 'jira.status_move_failed', $task, ['key' => $task->external_id, 'stage' => $stage, 'reason' => $reason]);

        $task->messages()->create([
            'role' => TaskMessage::ROLE_ASSISTANT,
            'status' => TaskMessage::STATUS_COMPLETE,
            'body' => "I couldn't update {$task->external_id} in Jira for \"".lcfirst(JiraProjectLink::STAGES[$stage])."\". {$reason} The task carries on as normal. If a comment is missing, open Task details and press Send to Jira under Ticket. That never moves the ticket, so change its status in Jira if it needs it.",
        ]);
    }

    private function linkFor(Task $task): ?JiraProjectLink
    {
        if ($task->source !== Task::SOURCE_JIRA || ! $task->external_id || ! $task->project->organisation->hasJiraSite()) {
            return null;
        }

        return $task->project->jiraLinks()->where('jira_project_key', strstr($task->external_id, '-', true))->first()
            ?->following($this->workflows->settingsFor($task));
    }
}
