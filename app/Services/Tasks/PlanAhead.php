<?php

namespace App\Services\Tasks;

use App\Jobs\ShareAheadPlan;
use App\Models\AiCredential;
use App\Models\JiraDelivery;
use App\Models\JiraProjectLink;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Services\AuditLogger;
use App\Services\Jira\JiraApp;
use App\Services\Jira\JiraAppUnavailable;
use App\Services\Jira\JiraClient;
use App\Services\Jira\JiraDeliveries;
use App\Services\Jira\JiraNeedsReconnect;
use App\Services\Jira\JiraUnconfirmed;
use App\Services\Reports\BudgetGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * The first workflow automation: each night, Jira tickets in To Do that Pilot hasn't seen get a task that is planned
 * overnight at the batch price and left waiting, with no owner, for whoever picks the ticket up. Each ticket is planned
 * once. Claude flags tickets that need design first instead of planning them. Runs in Jira as the Pilot app where the team
 * turned it on, otherwise as the person who turned planning ahead on.
 */
class PlanAhead
{
    public const DESIGN_TAG = '#<needs_design>(.*?)</needs_design>#s';

    private const MAX_COMMENT = 30000;

    public function __construct(
        private readonly JiraClient $jira,
        private readonly JiraApp $app,
        private readonly JiraIssueImporter $importer,
        private readonly AuditLogger $audit,
        private readonly BudgetGuard $budget,
        private readonly JiraDeliveries $deliveries,
    ) {}

    /** Why planning ahead isn't running for this link, or null when it is (or when it is off). */
    public function blocker(JiraProjectLink $link): ?string
    {
        if (! $link->plansAhead()) {
            return null;
        }

        $project = $link->project;
        $organisation = $project->organisation;
        $user = $link->planAheadUser;
        $budget = $this->budget->blockReason($organisation);

        return match (true) {
            ! $organisation->hasJiraSite() => 'No Jira site is connected.',
            ! $user || ! $user->can('createTask', $project) => 'The person who turned it on can no longer start tasks here. Turn it off and on again.',
            ! $this->app->actor($organisation, $user) => $organisation->usesJiraApp()
                ? $this->app->unavailableReason($organisation)
                : "{$user->name} needs to link their Atlassian account again.",
            ! $project->repositories()->exists() => 'Add a repository to this project first.',
            ! $organisation->aiCredentials()->where('provider', AiCredential::ANTHROPIC)->exists() => 'Add a Claude API key under AI providers.',
            $budget !== null => $budget,
            default => null,
        };
    }

    /** @return int tickets planned across all projects */
    public function run(): int
    {
        $planned = 0;

        JiraProjectLink::query()
            ->whereNotNull('plan_ahead_by')
            ->where('purpose', '!=', JiraProjectLink::PURPOSE_SUPPORT)
            ->whereHas('project.organisation', fn ($query) => $query->whereNotNull('jira_cloud_id'))
            ->with(['project.organisation', 'planAheadUser'])
            ->each(function (JiraProjectLink $link) use (&$planned) {
                $planned += $this->planFor($link);
            });

        return $planned;
    }

    public function planFor(JiraProjectLink $link): int
    {
        if (! $link->plansAhead() || $this->blocker($link) !== null) {
            return 0;
        }

        try {
            return $this->planTickets($link);
        } catch (JiraNeedsReconnect|JiraAppUnavailable|RequestException|ConnectionException|InvalidArgumentException $e) {
            Log::warning('Planning ahead skipped a project.', ['jira_project_link_id' => $link->id, 'reason' => $e::class]);

            return 0;
        }
    }

    private function planTickets(JiraProjectLink $link): int
    {
        $project = $link->project;
        $user = $link->planAheadUser;
        $connection = $this->app->actor($project->organisation, $user);
        $repository = $link->repositoryForTickets();
        $jql = JiraIssueImporter::jql([
            'scope' => 'all',
            'jira_project' => $link->jira_project_key,
            'status' => 'todo',
            // Hidden statuses keep tickets out, as they do for pickup.
            'saved' => [$link->jira_project_key => ['hidden_status_ids' => $link->hiddenStatusIds()]],
        ]);
        $planned = 0;
        $page = null;

        for ($pages = 0; $pages < (int) config('pilot.jira.plan_ahead.max_pages'); $pages++) {
            $result = $this->jira->search($connection, $project->organisation->jira_cloud_id, $jql, $page);

            foreach ($result['issues'] as $issue) {
                if ($planned >= $link->planAheadPerNight()) {
                    return $planned;
                }

                // Once per ticket: any task for it, even a deleted one, means it has been planned or picked up already.
                if ($project->tasks()->withTrashed()->where('source', Task::SOURCE_JIRA)->where('external_id', $issue['key'])->exists()) {
                    continue;
                }

                $task = $this->importer->import($project, $user, $connection, $repository, $issue['key'], overnight: true, plannedAhead: true);

                if ($task?->isWaitingForPickup()) {
                    $this->audit->record($project->organisation, $user, 'jira.ticket_planned_ahead', $task, ['key' => $task->external_id, 'jira_project' => $link->jira_project_key]);
                    $planned++;
                }
            }

            if (! $page = $result['next']) {
                break;
            }
        }

        return $planned;
    }

    /**
     * Called once the agent has replied on a task. On a task still waiting for pickup, notes a "needs design" answer
     * and tells Jira what the ticket's project asked for.
     */
    public function replied(Task $task, TaskMessage $reply): void
    {
        if (! $task->isWaitingForPickup() || $task->isTriage()) {
            return;
        }

        if (preg_match(self::DESIGN_TAG, (string) $reply->body, $match)) {
            $reason = trim($match[1]) ?: 'Claude thinks this ticket needs design before it can be planned.';
            $reply->update(['body' => trim(preg_replace(self::DESIGN_TAG, "**Needs design.** {$reason}", (string) $reply->body))]);
            $task->update(['needs_design' => mb_substr($reason, 0, 2000)]);
        }

        $link = $this->linkFor($task);

        if ($link?->plansAhead() && ($task->needs_design !== null || $link->plan_ahead_comment)) {
            ShareAheadPlan::dispatchAfterResponse($task, $reply);
        }
    }

    /** Labels a design ticket and, when its Jira project asked, comments with what Pilot found. Best effort. */
    public function share(Task $task, TaskMessage $reply): void
    {
        $task = $task->fresh(['project.organisation']);
        $link = $task ? $this->linkFor($task) : null;
        $user = $link?->planAheadUser;

        if (! $link?->plansAhead() || ! $task->isWaitingForPickup() || ! $user?->can('createTask', $task->project)) {
            return;
        }

        $organisation = $task->project->organisation;
        $connection = $this->app->actor($organisation, $user);

        if (! $connection) {
            return;
        }

        try {
            if ($task->needs_design !== null) {
                $label = (string) config('pilot.jira.plan_ahead.design_label');
                $this->jira->addLabel($connection, $organisation->jira_cloud_id, $task->external_id, $label);
                $this->audit->record($organisation, $user, 'jira.ticket_needs_design', $task, ['key' => $task->external_id, 'label' => $label]);
            }

            if ($link->plan_ahead_comment && $text = $this->commentFor($task, $reply)) {
                $this->deliveries->post($task, 'plan_ahead:'.$reply->id, $connection, $organisation->jira_cloud_id, $user, $text,
                    fn (JiraDelivery $delivery) => $this->audit->record($organisation, $delivery->submitter, 'jira.plan_ahead_commented', $task, ['key' => $task->external_id, ...$delivery->auditMetadata()]));
            }
        } catch (JiraNeedsReconnect|JiraAppUnavailable|JiraUnconfirmed|RequestException|ConnectionException $e) {
            Log::info('Plan-ahead result not shared with Jira.', ['task_id' => $task->id, 'reason' => $e::class]);
        }
    }

    private function commentFor(Task $task, TaskMessage $reply): ?string
    {
        $plan = $task->plans()->where('task_message_id', $reply->id)->where('status', TaskPlan::STATUS_PROPOSED)->first();
        $text = match (true) {
            $task->needs_design !== null => "Pilot looked at this ticket overnight and thinks it needs design before it can be planned.\n\n{$task->needs_design}",
            $plan !== null => "Pilot drafted a plan for this ticket overnight. Nobody has approved it yet: it's waiting in Pilot for whoever picks the ticket up.\n\n{$plan->body}",
            trim((string) $reply->body) !== '' => "Pilot looked at this ticket overnight and needs some answers before it can plan it.\n\n".trim((string) $reply->body),
            default => null,
        };

        return $text !== null && mb_strlen($text) > self::MAX_COMMENT ? mb_substr($text, 0, self::MAX_COMMENT - 40)."\n\n(Cut short. The full text is in Pilot.)" : $text;
    }

    private function linkFor(Task $task): ?JiraProjectLink
    {
        if ($task->source !== Task::SOURCE_JIRA || ! $task->external_id || ! $task->project->organisation->hasJiraSite()) {
            return null;
        }

        return $task->project->jiraLinks()->where('jira_project_key', strstr($task->external_id, '-', true))->first();
    }
}
