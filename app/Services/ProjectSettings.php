<?php

namespace App\Services;

use App\Models\Project;
use App\Models\User;
use App\Services\Hosting\HostingProviders;
use App\Services\Hosting\SiteWatch\SiteWatcher;
use App\Services\Logs\LogProviders;
use App\Services\Tasks\JiraPickup;
use App\Services\Workflows\WorkflowService;

/**
 * Gathers everything the project Settings tab shows: the workflow and the
 * per-repository integrations. Jira has its own page (JiraSettings). Team-wide credentials stay on the Team pages.
 */
class ProjectSettings
{
    public function __construct(
        private readonly JiraPickup $pickup,
        private readonly HostingProviders $hostingProviders,
        private readonly SiteWatcher $watcher,
        private readonly LogProviders $logProviders,
        private readonly WorkflowService $workflows,
    ) {}

    /** @return array<string, mixed> */
    public function for(Project $project, User $user): array
    {
        $project->load(['jiraLinks.pickupUser', 'repositories' => fn ($query) => $query->with('workflow')->orderBy('full_name')]);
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
            'jiraPaused' => $project->jiraLinks->contains(fn ($link) => $this->pickup->blocker($link) !== null),
        ];
    }
}
