<?php

namespace App\Services\Jira;

use App\Models\JiraConnection;
use App\Models\JiraProjectLink;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\User;
use App\Models\Workflow;
use App\Services\Tasks\JiraIssueImporter;
use App\Services\Tasks\JiraPickup;
use App\Services\Tasks\PlanAhead;
use App\Services\Workflows\WorkflowService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;

/** What the Jira settings pages show: the connected Jira projects with the repository and workflow each one ends up with, and one project's own settings. */
class JiraSettings
{
    public function __construct(
        private readonly JiraConnectionService $connections,
        private readonly JiraIssueImporter $importer,
        private readonly JiraPickup $pickup,
        private readonly PlanAhead $planAhead,
        private readonly WorkflowService $workflows,
    ) {}

    /**
     * The list never asks Jira about each project, so it opens as quickly with fifty as with two.
     *
     * @return array<string, mixed>
     */
    public function forTeam(Organisation $organisation, Project $project, User $user): array
    {
        $project->load(['jiraLinks.pickupUser', 'jiraLinks.planAheadUser', 'repositories' => fn ($query) => $query->with(['workflow', 'project.organisation'])->orderBy('full_name')]);
        $jiraProjects = $this->jiraProjects($organisation, $this->connections->connectionFor($organisation, $user));
        $names = array_column($jiraProjects, 'name', 'key');
        $default = $this->defaultRepository($project);

        return [
            'project' => $project,
            'repositories' => $project->repositories,
            'jiraProjects' => $jiraProjects,
            'defaultRepository' => $default,
            'rows' => $project->jiraLinks->sortBy(fn (JiraProjectLink $link) => mb_strtolower($names[$link->jira_project_key] ?? $link->jira_project_key))->map(function (JiraProjectLink $link) use ($project, $organisation, $names, $default) {
                $link->setRelation('project', $project);
                $own = $project->repositories->firstWhere('id', $link->default_repository_id);
                $workflow = $this->workflow($organisation, $own ?? $default);

                return [
                    'link' => $link, 'name' => $names[$link->jira_project_key] ?? $link->jira_project_key, 'support' => $link->purpose === JiraProjectLink::PURPOSE_SUPPORT,
                    'repository' => $own ?? $default, 'chosen' => $own !== null, 'workflow' => $workflow, 'own_workflow' => ($own ?? $default)?->workflow_id !== null,
                    'set' => $link->following($workflow->latestVersion->settings())->followsThrough(),
                    'paused' => $this->pickup->blocker($link) !== null || $this->planAhead->blocker($link) !== null,
                ];
            })->values(),
        ];
    }

    /** @return array<string, mixed> */
    public function forLink(JiraProjectLink $link, User $user): array
    {
        $project = $link->project->load(['jiraLinks', 'repositories' => fn ($query) => $query->with(['workflow', 'project.organisation'])->orderBy('full_name')]);
        $organisation = $project->organisation;
        $connection = $this->connections->connectionFor($organisation, $user);
        $jiraProjects = $this->jiraProjects($organisation, $connection);
        $default = $this->defaultRepository($project);
        $statuses = null;

        try {
            $statuses = $connection ? $this->importer->jiraStatuses($project, $connection, $link->jira_project_key) : null;
        } catch (JiraNeedsReconnect|RequestException|ConnectionException) {
            // The saved statuses are kept as they are, and the form says why they can't be changed.
        }

        return [
            'connection' => $connection,
            'repositories' => $project->repositories,
            'defaultRepository' => $default,
            // What the choice of repository brings, so the page can say it before anything is saved. "" is the team's default repository.
            'followed' => $project->repositories->mapWithKeys(fn (ProjectRepository $repository) => [(string) $repository->id => $this->followed($organisation, $repository)])
                ->put('', $this->followed($organisation, $default)),
            'jiraProjects' => $jiraProjects,
            'name' => array_column($jiraProjects, 'name', 'key')[$link->jira_project_key] ?? $link->jira_project_key,
            'statuses' => $statuses,
            'pickupBlocker' => $this->pickup->blocker($link),
            'aheadBlocker' => $this->planAhead->blocker($link),
            'pickupLabel' => config('pilot.jira.pickup_label'),
        ];
    }

    /**
     * Jira projects to choose from, with the connected ones shown but not offered, so nobody looks for one that is already there.
     *
     * @param  list<array{key: string, name: string}>  $jiraProjects
     * @param  list<string>  $connected
     * @return list<array<string, mixed>>
     */
    public static function options(array $jiraProjects, array $connected): array
    {
        return array_map(fn (array $option) => [
            'value' => $option['key'], 'label' => "{$option['name']} ({$option['key']})",
            ...(in_array($option['key'], $connected, true) ? ['disabled' => true, 'statusLabel' => 'Already connected'] : []),
        ], $jiraProjects);
    }

    /** @return list<array{key: string, name: string}> empty when Jira can't be read, and then project keys are typed */
    private function jiraProjects(Organisation $organisation, ?JiraConnection $connection): array
    {
        try {
            return $connection ? $this->importer->jiraProjects($organisation, $connection) : [];
        } catch (JiraNeedsReconnect|RequestException|ConnectionException) {
            return [];
        }
    }

    private function defaultRepository(Project $project): ?ProjectRepository
    {
        return $project->repositories->firstWhere('jira_default', true) ?? $project->repositories->sortBy('id')->first();
    }

    private function workflow(Organisation $organisation, ?ProjectRepository $repository): Workflow
    {
        return $repository ? $this->workflows->workflowFor($repository) : $this->workflows->defaultFor($organisation);
    }

    /** @return array{repository: ?string, workflow: string, url: string, own: bool} */
    private function followed(Organisation $organisation, ?ProjectRepository $repository): array
    {
        $workflow = $this->workflow($organisation, $repository);

        return ['repository' => $repository?->full_name, 'workflow' => $workflow->name, 'url' => route('settings.workflows.show', $workflow), 'own' => $repository?->workflow_id !== null];
    }
}
