<?php

namespace App\Http\Controllers;

use App\Models\ProjectRepository;
use App\Models\Task;
use App\Services\Billing\Billing;
use App\Services\CurrentOrganisation;
use App\Services\Hosting\HostingProviders;
use App\Services\Logs\LogProviders;
use App\Services\Repositories\RepositoryAccess;
use App\Services\Workflows\WorkflowService;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The team's repositories in one list, grouped by the GitHub or GitLab organisation they live in. */
class RepositoryIndexController extends Controller
{
    public function __invoke(Request $request, CurrentOrganisation $current, Billing $billing, WorkflowService $workflows, HostingProviders $hosting, LogProviders $logs): View
    {
        $organisation = $current->for($request->user());
        abort_unless($organisation, 404);

        $projects = $organisation->projects()->with('jiraLinks')->orderBy('id')->get();
        $repositories = ProjectRepository::query()
            ->whereIn('project_id', $projects->pluck('id'))
            ->with('workflow:id,name')
            ->withCount([
                'siteFindings as open_findings_count' => fn ($query) => $query->open(),
                'vulnerabilities as open_vulnerabilities_count' => fn ($query) => $query->open(),
                'vulnerabilities as serious_vulnerabilities_count' => fn ($query) => $query->open()->whereIn('severity', ['critical', 'high']),
            ])
            ->orderBy('full_name')
            ->get()
            ->each(fn (ProjectRepository $repository) => $repository->setRelation('project', $projects->firstWhere('id', $repository->project_id)));

        $openTasks = Task::query()->pickedUp()->notArchived()
            ->whereIn('project_id', $projects->pluck('id'))
            ->whereNotIn('tasks.status', [...Task::FINISHED, ...Task::DONE_WITHOUT_CHANGE])
            ->join('task_repositories', 'task_repositories.task_id', '=', 'tasks.id')
            ->selectRaw('task_repositories.project_repository_id as repository_id, count(*) as open_tasks')
            ->groupBy('task_repositories.project_repository_id')
            ->pluck('open_tasks', 'repository_id');

        // What a repository sets for itself instead of following the team defaults.
        $jiraLinks = $projects->flatMap->jiraLinks;
        $own = $repositories->mapWithKeys(fn (ProjectRepository $repository) => [$repository->id => array_values(array_filter([
            $repository->workflow_id !== null ? 'workflow' : null,
            ($keys = $jiraLinks->where('default_repository_id', $repository->id)->pluck('jira_project_key'))->isNotEmpty() ? 'Jira '.$keys->join(', ') : null,
            $repository->jiraLabels() !== [] ? 'Jira labels' : null,
            $repository->log_provider !== null ? 'log filters' : null,
        ]))]);

        $connected = $organisation->hostingConnections()->pluck('provider');
        $logging = $organisation->logConnections()->pluck('provider');
        $defaultWorkflow = $workflows->defaultFor($organisation);
        $defaults = [
            'Workflow' => $defaultWorkflow->name,
            'Jira' => $organisation->hasJiraSite()
                ? ($jiraLinks->isEmpty() ? 'No Jira project linked' : $jiraLinks->pluck('jira_project_key')->join(', ').' on '.($organisation->jira_site_name ?? 'Jira'))
                : 'Not connected',
            'Hosting' => $connected->isEmpty() ? 'Not connected'
                : $connected->map(fn ($key) => $hosting->find($key)?->name() ?? $key)->join(', ').' · '.trans_choice('{0} no previews linked|{1} previews for :count repository|[2,*] previews for :count repositories', $count = $repositories->whereNotNull('hosting_site_id')->count(), ['count' => $count]),
            'Monitoring' => $logging->isEmpty() && $repositories->where('watch_site', true)->isEmpty() ? 'Not set up'
                : collect([$logging->isNotEmpty() ? $logging->map(fn ($key) => $logs->find($key)?->name() ?? $key)->join(', ') : null,
                    ($watched = $repositories->where('watch_site', true)->count()) ? trans_choice('{1} :count site watched|[2,*] :count sites watched', $watched, ['count' => $watched]) : null])->filter()->join(' · '),
        ];

        $owners = $repositories->map(fn (ProjectRepository $repository) => $repository->owner())->unique()->sort()->values();
        $owner = $owners->contains($request->query('owner')) ? (string) $request->query('owner') : null;
        $search = trim((string) $request->query('q'));

        return view('repositories.index', [
            'organisation' => $organisation,
            'projects' => $projects,
            'owners' => $owners,
            'owner' => $owner,
            'search' => $search,
            'own' => $own,
            'defaults' => $defaults,
            'active' => $billing->activeRepositories($organisation),
            'onTeamPlan' => $billing->onTeamPlan($organisation),
            'groups' => $repositories->when($owner, fn ($list) => $list->filter(fn (ProjectRepository $repository) => $repository->owner() === $owner))
                ->when($search !== '', fn ($list) => $list->filter(fn (ProjectRepository $repository) => str_contains(mb_strtolower($repository->full_name), mb_strtolower($search))))
                ->groupBy(fn (ProjectRepository $repository) => $repository->owner()),
            'openTasks' => $openTasks,
            'canManage' => $request->user()->can('createProject', $organisation),
            'canManageAccess' => $request->user()->can('manageWorkflows', $organisation),
            'followsProvider' => $organisation->repository_access === RepositoryAccess::MODE_PROVIDER,
            'needsReview' => $organisation->repository_access_reviewed_at === null && $request->user()->can('manageWorkflows', $organisation),
            'gitHubLinked' => $request->user()->github_user_id !== null,
            'canCreateTask' => (bool) $organisation->roleOf($request->user())?->canCreateTasks(),
        ]);
    }
}
