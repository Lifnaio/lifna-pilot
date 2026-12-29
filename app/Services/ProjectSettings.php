<?php

namespace App\Services;

use App\Models\Project;
use App\Models\User;
use App\Services\Hosting\HostingProviders;
use App\Services\Hosting\SiteWatch\SiteWatcher;
use App\Services\Jira\JiraClient;
use App\Services\Jira\JiraConnectionService;
use App\Services\Jira\JiraNeedsReconnect;
use App\Services\Logs\LogProviders;
use App\Services\Tasks\JiraIssueImporter;
use App\Services\Tasks\JiraPickup;
use App\Services\Tasks\PlanAhead;
use App\Services\Workflows\WorkflowService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;

/**
 * Gathers everything the project Settings tab shows: the project's own Jira links and the
 * per-repository integrations. Team-wide credentials stay on the Team pages.
 */
class ProjectSettings
{
    public function __construct(
        private readonly JiraClient $jira,
        private readonly JiraConnectionService $jiraConnections,
        private readonly JiraIssueImporter $importer,
        private readonly JiraPickup $pickup,
        private readonly PlanAhead $planAhead,
        private readonly HostingProviders $hostingProviders,
        private readonly SiteWatcher $watcher,
        private readonly LogProviders $logProviders,
        private readonly WorkflowService $workflows,
    ) {}

    /** @return array<string, mixed> */
    public function for(Project $project, User $user): array
    {
        $project->load(['jiraLinks.pickupUser', 'jiraLinks.planAheadUser', 'repositories' => fn ($query) => $query->with('workflow')->orderBy('full_name')]);
        $organisation = $project->organisation;

        return [
            'organisation' => $organisation,
            'repositories' => $project->repositories,
            'defaultWorkflow' => $this->workflows->defaultFor($organisation),
            'hostingProviders' => $this->hostingProviders->all(),
            'hostingConnections' => $organisation->hostingConnections()->get()->keyBy('provider'),
            'watchable' => $project->repositories->mapWithKeys(fn ($repository) => [$repository->id => $this->watcher->supports($repository)]),
            'logProviders' => $this->logProviders->all(),
            'logConnections' => $organisation->logConnections()->get()->keyBy('provider'),
            ...$this->jira($project, $user),
        ];
    }

    /** @return array<string, mixed> */
    private function jira(Project $project, User $user): array
    {
        $organisation = $project->organisation;
        $connection = $organisation->hasJiraSite() ? $this->jiraConnections->connectionFor($organisation, $user) : null;
        $jiraProjects = [];
        $linkStatuses = [];

        if ($connection) {
            try {
                $jiraProjects = $this->importer->jiraProjects($organisation, $connection);
            } catch (JiraNeedsReconnect|RequestException|ConnectionException) {
                // The form falls back to typing project keys.
            }

            foreach ($project->jiraLinks as $link) {
                try {
                    $linkStatuses[$link->jira_project_key] = $this->importer->jiraStatuses($project, $connection, $link->jira_project_key);
                } catch (JiraNeedsReconnect|RequestException|ConnectionException) {
                    // That link's saved statuses are kept as they are, and the form says why they can't be changed.
                }
            }
        }

        return [
            'jiraConfigured' => $this->jira->isConfigured(),
            'connection' => $connection,
            'jiraProjects' => $jiraProjects,
            'linkStatuses' => $linkStatuses,
            // Where each one's tickets go, so its settings can point at the workflow that decides what happens to them.
            'jiraWorkflows' => $project->jiraLinks->mapWithKeys(fn ($link) => [$link->id => ($repository = $link->repositoryForTickets()) ? $this->workflows->workflowFor($repository) : $this->workflows->defaultFor($organisation)]),
            'pickupBlockers' => $project->jiraLinks->mapWithKeys(fn ($link) => [$link->id => $this->pickup->blocker($link)]),
            'planAheadBlockers' => $project->jiraLinks->mapWithKeys(fn ($link) => [$link->id => $this->planAhead->blocker($link)]),
            'pickupLabel' => config('pilot.jira.pickup_label'),
        ];
    }
}
