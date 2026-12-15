<?php

namespace App\Services\Tasks;

use App\Models\JiraAppInstallation;
use App\Models\JiraConnection;
use App\Models\JiraProjectLink;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Billing\Billing;
use App\Services\Jira\JiraApp;
use App\Services\Jira\JiraAppUnavailable;
use App\Services\Jira\JiraClient;
use App\Services\Jira\JiraNeedsReconnect;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Turns Jira tickets labelled for Pilot into tasks without anyone importing them. Each linked Jira project opts in.
 * The search runs as the Pilot app where the team turned it on, otherwise as the manager who turned pickup on, so it
 * only finds tickets that account can see. Tasks are always started in Pilot by the manager who turned pickup on.
 */
class JiraPickup
{
    public function __construct(
        private readonly JiraClient $jira,
        private readonly JiraApp $app,
        private readonly JiraIssueImporter $importer,
        private readonly AuditLogger $audit,
        private readonly Billing $billing,
    ) {}

    /** Why pickup isn't running for this link right now, or null when it is (or when it is off). */
    public function blocker(JiraProjectLink $link): ?string
    {
        if (! $link->picksUp()) {
            return null;
        }

        $project = $link->project;
        $user = $link->pickupUser;
        $planLimit = $this->billing->taskBlockReason($project->organisation);

        return match (true) {
            ! $project->organisation->hasJiraSite() => 'No Jira site is connected.',
            ! $user || ! $user->can('createTask', $project) => 'The person who turned it on can no longer start tasks here. Turn it off and on again.',
            ! $this->app->actor($project->organisation, $user) => $project->organisation->usesJiraApp()
                ? $this->app->unavailableReason($project->organisation)
                : "{$user->name} needs to link their Atlassian account again.",
            ! $project->repositories()->exists() => 'Add a repository to this project first.',
            $link->triggersOnStatus() && $link->pickupStatusIds() === [] => 'Choose at least one status to pick up from.',
            $planLimit !== null => $planLimit,
            default => null,
        };
    }

    /** @return int tickets picked up across all projects */
    public function run(): int
    {
        $picked = 0;

        JiraProjectLink::query()
            ->whereNotNull('pickup_by')
            ->whereHas('project.organisation', fn ($query) => $query->whereNotNull('jira_cloud_id'))
            ->with(['project.organisation', 'pickupUser'])
            ->each(function (JiraProjectLink $link) use (&$picked) {
                $picked += $this->pickUp($link);
            });

        return $picked;
    }

    public function pickUp(JiraProjectLink $link): int
    {
        if (! $link->picksUp() || $this->blocker($link) !== null) {
            return 0;
        }

        $project = $link->project;
        $user = $link->pickupUser;
        $connection = $this->app->actor($project->organisation, $user);
        // A ticket's labels can still send it elsewhere; see JiraIssueImporter::import().
        $repository = $project->repositories()->orderByDesc('jira_default')->orderBy('id')->first();

        try {
            return $this->pickFrom($link, $user, $connection, $repository);
        } catch (JiraNeedsReconnect|JiraAppUnavailable|RequestException|ConnectionException|InvalidArgumentException $e) {
            Log::warning('Jira pickup skipped a project.', ['jira_project_link_id' => $link->id, 'reason' => $e::class]);

            return 0;
        }
    }

    private function pickFrom(JiraProjectLink $link, User $user, JiraConnection|JiraAppInstallation $connection, ProjectRepository $repository): int
    {
        $project = $link->project;
        $label = (string) config('pilot.jira.pickup_label');
        $jql = JiraIssueImporter::jql([
            'scope' => 'all',
            'jira_project' => $link->jira_project_key,
            ...($link->triggersOnStatus()
                ? ['status' => 'any', 'pickup' => ['label' => $link->triggersOnLabel() ? $label : null, 'status_ids' => $link->pickupStatusIds()]]
                : ['status' => 'open', 'label' => $label]),
            // Hidden statuses keep tickets out of pickup too. The saved label doesn't apply: the trigger already opts each ticket in.
            'saved' => [$link->jira_project_key => ['hidden_status_ids' => $link->hiddenStatusIds()]],
        ]);
        $issues = $this->jira->search($connection, $project->organisation->jira_cloud_id, $jql)['issues'];
        $picked = 0;

        foreach ($issues as $issue) {
            if ($picked >= (int) config('pilot.jira.pickup_per_run')) {
                break;
            }

            // A task someone deleted stays deleted; importing would bring it back on every run. A task planned ahead
            // overnight is still waiting for someone, so pickup hands it to the person who turned pickup on.
            $existing = $project->tasks()->withTrashed()->where('source', Task::SOURCE_JIRA)->where('external_id', $issue['key'])->first();

            if ($existing && ($existing->trashed() || ! $existing->isWaitingForPickup())) {
                continue;
            }

            $task = $this->importer->import($project, $user, $connection, $repository, $issue['key'], (bool) $link->pickup_overnight);

            if ($task) {
                $this->audit->record($project->organisation, $user, 'jira.ticket_picked_up', $task, ['key' => $task->external_id, 'jira_project' => $link->jira_project_key]);
                $picked++;
            }
        }

        return $picked;
    }
}
