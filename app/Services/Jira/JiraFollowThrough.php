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
use App\Models\TicketSuggestion;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Workflows\WorkflowService;
use App\Services\Workflows\WorkflowSettings;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Keeps a Jira ticket in step with its task: moves it to the status its Jira project chose when it is picked up and when
 * a person moves it to UAT, and can comment with the approved plan, the pull request link and the plan's test steps. Runs as the Pilot
 * app where the team turned it on, otherwise as the person who picked the ticket up, so Jira's own workflow and
 * permissions decide what is allowed. Nothing here can stop the task itself: a move that fails is audited and noted
 * in the task chat.
 */
class JiraFollowThrough
{
    private const MAX_COMMENT = 30000;

    private const UPDATE_ACTIONS = ['jira.status_moved', 'jira.plan_commented', 'jira.pull_request_commented', 'jira.test_steps_commented', 'jira.status_move_failed'];

    private bool $finishing = false;

    public function __construct(
        private readonly JiraClient $jira,
        private readonly JiraConnectionService $connections,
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

        if ($link && ($link->statusFor($stage) !== null || $this->comments($task, $link, $stage) !== [])) {
            // A move always waits for a person to accept, change or decline it, whatever the workflow says (A69). Most
            // workflows only suggest comments too (A46). Approving a plan is already a person's go-ahead, so its comment
            // doesn't ask for a second one (A61).
            if ($link->statusFor($stage) !== null
                || ($stage !== JiraProjectLink::STAGE_PLAN_APPROVED && $this->workflows->settingsFor($task)->ticketUpdates === WorkflowSettings::TICKETS_SUGGEST)) {
                $this->suggest($task, $link, $stage);

                return;
            }

            // An unanswered suggestion for this stage, from before a workflow or rule changed, would offer what is sent now.
            $this->replacePending($task, $stage);

            $send = fn () => MoveJiraTicket::dispatchSync($task, $stage);

            // Deferred callbacks run before after-response jobs, so the agent's work, which can take minutes and be
            // cut off by the host, never holds this up. Always, because the change it reports has already been saved.
            // Once the request or command is finishing, deferred callbacks have already run, so a stage reached inside
            // an after-response job (a pull request opening, a plan approved by Fix and push) is sent now.
            $this->finishing ? $send() : defer($send, always: true);
        }
    }

    /** Records what Pilot would send for this stage, replacing an unanswered suggestion for the same stage. */
    private function suggest(Task $task, JiraProjectLink $link, string $stage): TicketSuggestion
    {
        $this->replacePending($task, $stage);

        $suggestion = $task->ticketSuggestions()->create([
            'stage' => $stage,
            'target' => $link->statusFor($stage),
            'comments' => $this->comments($task, $link, $stage) !== [],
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
        $pending = $task->ticketSuggestions()->where('status', TicketSuggestion::STATUS_PENDING)->whereNotNull('target')->get();
        $link = $pending->isEmpty() ? null : $this->linkFor($task);

        if (! $link) {
            return;
        }

        foreach ($pending as $suggestion) {
            if ($suggestion->target === $current || $this->isFurtherOn($link, $suggestion->stage, $current) || $this->wouldGoBack($task, $suggestion->stage, $category)) {
                $suggestion->update($suggestion->comments ? ['target' => null, 'target_name' => null] : ['status' => TicketSuggestion::STATUS_REPLACED]);
            } elseif ($suggestion->target_name === null) {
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

        $send = $target === null ? $suggestion->target : ($target === '' ? null : $target);
        $this->audit->record($task->project->organisation, $actor, 'ticket.suggestion_accepted', $task, [
            'key' => $task->external_id, 'stage' => $suggestion->stage, 'suggested' => $suggestion->target, 'sent' => $send, 'changed' => $send !== $suggestion->target,
        ]);
        $this->send($task, $link, $suggestion->stage, $send, $this->comments($task, $link, $suggestion->stage), chosen: $target !== null);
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

    public function move(Task $task, string $stage): void
    {
        $task = $task->fresh(['project.organisation', 'creator', 'repository']);
        $link = $task ? $this->linkFor($task) : null;

        if (! $link) {
            return;
        }

        $this->send($task, $link, $stage, $link->statusFor($stage), $this->comments($task, $link, $stage));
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
            && $this->workflows->settingsFor($task)->uat;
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
            return ['text' => 'Nothing was sent: this ticket\'s Jira project isn\'t linked in your team\'s repository defaults.', 'complete' => false, 'off' => false];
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

        $failures = fn (): int => AuditEvent::where('subject_type', $task->getMorphClass())->where('subject_id', $task->id)->where('action', 'jira.status_move_failed')->count();
        $before = $failures();

        $this->audit->record($task->project->organisation, $actor, 'jira.caught_up', $task, ['key' => $task->external_id]);
        $clear = $this->send($task, $link, end($reached), null, $comments);

        return $this->caughtUp($task->fresh(['project.organisation']), $link, $testing, $clear, $failures() > $before);
    }

    private function testingStarted(Task $task): bool
    {
        return $this->posted($task, 'jira.uat_requested') || $task->testRuns()->exists();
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

            if ($task->plans()->whereNotNull('test_steps_posted_at')->exists()) {
                $on[] = 'the test steps';
            } elseif ($this->approvedPlans($task)->whereNotNull('test_steps')->exists()) {
                if (! $link->commentsTestSteps()) {
                    $off[] = 'the test steps';
                } elseif (! $testing) {
                    $later = 'The test steps can go once testing starts.';
                } else {
                    $missing[] = 'the test steps';
                }
            }
        }

        $key = $link->jira_project_key;
        $text = array_filter([
            $on !== [] ? "On {$task->external_id}: ".implode(' and ', $on).'.' : null,
            $off !== [] ? 'Not posted: '.implode(' and ', $off).', because '.(count($off) > 1 ? 'those comments are' : 'that comment is')." turned off for {$key}." : null,
            $missing !== [] ? 'Not posted: '.implode(' and ', $missing).'.' : null,
            $failed ? 'Jira didn\'t take everything. The conversation says why.' : null,
            $clear ? null : 'Jira hasn\'t confirmed an earlier comment yet. Try again in two minutes.',
            $later ?? null,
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

    /** The name a comment is delivered under, once per task: each plan version's plan and test steps are comments of their own. */
    public static function deliveryName(string $action, ?TaskPlan $plan = null): string
    {
        return match ($action) {
            'jira.plan_commented' => 'plan:'.$plan->version,
            'jira.test_steps_commented' => 'test_steps:'.$plan->version,
            'jira.pull_request_commented' => 'pull_request',
        };
    }

    /**
     * The move and each comment are tried on their own, so a refused move never keeps the plan off the ticket.
     *
     * @param  list<array{0: string, 1: string, 2: ?TaskPlan}>  $comments
     * @param  bool  $chosen  a person named this status, so it isn't second-guessed
     * @return bool false when a comment is held by an earlier attempt that may still succeed
     */
    private function send(Task $task, JiraProjectLink $link, string $stage, ?string $target, array $comments, bool $chosen = false): bool
    {
        if ($target === null && $comments === []) {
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

        $steps = $target === null ? [] : [function () use ($task, $link, $user, $who, $connection, $stage, $target, $chosen): bool {
            $this->moveTo($task, $link, $user, $who, $connection, $stage, $target, $chosen);

            return true;
        }];

        foreach ($comments as [$action, $text, $plan]) {
            $steps[] = fn (): bool => $this->deliveries->post($task, self::deliveryName($action, $plan), $connection, $organisation->jira_cloud_id, $user, $text,
                function (JiraDelivery $delivery) use ($organisation, $action, $task, $plan): void {
                    $this->audit->record($organisation, $delivery->submitter, $action, $task, [...array_filter(['key' => $task->external_id, 'version' => $plan?->version]), ...$delivery->auditMetadata()]);

                    if ($action === 'jira.test_steps_commented') {
                        $plan->update(['test_steps_posted_at' => now()]);
                    }
                });
        }

        $clear = true;
        $reasons = [];

        foreach ($steps as $step) {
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
        }

        foreach (array_unique($reasons) as $reason) {
            $this->failed($task, $user, $stage, $reason);
        }

        return $clear;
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

        $stage = lcfirst(JiraProjectLink::STAGES[$event->metadata['stage'] ?? ''] ?? 'an update');

        return [
            'state' => $event->action === 'jira.status_move_failed' ? 'failed' : 'done',
            'key' => $key,
            'at' => $event->created_at,
            'text' => match ($event->action) {
                'jira.status_moved' => ($event->metadata['stage'] ?? null) === JiraProjectLink::STAGE_UAT ? 'Moved the ticket to UAT.' : "Moved the ticket for \"{$stage}\".",
                'jira.plan_commented' => 'Commented with plan v'.($event->metadata['version'] ?? '').'.',
                'jira.pull_request_commented' => 'Commented with the pull request.',
                'jira.test_steps_commented' => 'Commented with the test steps.',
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

        if ($stage === JiraProjectLink::STAGE_UAT && $link->commentsTestSteps() && ! $task->plans()->whereNotNull('test_steps_posted_at')->exists()) {
            $plan = $this->approvedPlans($task)->whereNotNull('test_steps')->reorder('version', 'desc')->first();

            if ($plan) {
                $comments[] = ['jira.test_steps_commented', $this->clip("Ready for testing. Steps to check this change:\n\n{$plan->test_steps}"), $plan];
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

    private function moveTo(Task $task, JiraProjectLink $link, ?User $user, string $who, JiraConnection|JiraAppInstallation $connection, string $stage, string $target, bool $chosen): void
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

        return $task->project->jiraLinks()->where('jira_project_key', strstr($task->external_id, '-', true))->first();
    }
}
