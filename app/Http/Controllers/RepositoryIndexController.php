<?php

namespace App\Http\Controllers;

use App\Models\ProjectRepository;
use App\Models\Task;
use App\Services\CurrentOrganisation;
use App\Services\Repositories\RepositoryAccess;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The team's repositories in one list, grouped by the GitHub or GitLab organisation they live in. */
class RepositoryIndexController extends Controller
{
    public function __invoke(Request $request, CurrentOrganisation $current): View
    {
        $organisation = $current->for($request->user());
        abort_unless($organisation, 404);

        $projects = $organisation->projects()->orderBy('name')->get();
        $repositories = ProjectRepository::query()
            ->whereIn('project_id', $projects->pluck('id'))
            ->with('workflow:id,name')
            ->withCount(['siteFindings as open_findings_count' => fn ($query) => $query->open()])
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

        $owners = $repositories->map(fn (ProjectRepository $repository) => $repository->owner())->unique()->sort()->values();
        $owner = $owners->contains($request->query('owner')) ? (string) $request->query('owner') : null;

        return view('repositories.index', [
            'organisation' => $organisation,
            'projects' => $projects,
            'owners' => $owners,
            'owner' => $owner,
            'groups' => $repositories->when($owner, fn ($list) => $list->filter(fn (ProjectRepository $repository) => $repository->owner() === $owner))
                ->groupBy(fn (ProjectRepository $repository) => $repository->owner()),
            'openTasks' => $openTasks,
            'emptyProjects' => $projects->reject(fn ($project) => $repositories->contains('project_id', $project->id))->values(),
            'canManage' => $request->user()->can('createProject', $organisation),
            'canManageAccess' => $request->user()->can('manageWorkflows', $organisation),
            'followsProvider' => $organisation->repository_access === RepositoryAccess::MODE_PROVIDER,
            'needsReview' => $organisation->repository_access_reviewed_at === null && $request->user()->can('manageWorkflows', $organisation),
            'gitHubLinked' => $request->user()->github_user_id !== null,
            'canCreateTask' => (bool) $organisation->roleOf($request->user())?->canCreateTasks(),
        ]);
    }
}
