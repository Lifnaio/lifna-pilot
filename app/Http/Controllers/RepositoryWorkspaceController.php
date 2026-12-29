<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\ProjectRepository;
use App\Services\Repositories\RepositorySetup;
use App\Services\Repositories\RepositoryStatus;
use App\Services\Tasks\TaskWorkspace;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/** One repository's workspace: Overview, Tasks and Health. Notes and Settings have their own controllers. */
class RepositoryWorkspaceController extends Controller
{
    public function __construct(private readonly RepositoryStatus $status, private readonly TaskWorkspace $tasks) {}

    public function show(Request $request, Project $project, ProjectRepository $repository, RepositorySetup $setup): View
    {
        $this->authorize('view', $project);
        $repository->load([...RepositoryStatus::relations(), 'workflow']);

        return view('projects.repositories.show', [
            'project' => $project,
            'repository' => $repository,
            'items' => $this->openTasks($request, $project, $repository),
            'workspace' => $this->tasks,
            'status' => $this->status->of($repository),
            'disconnected' => $this->status->isDisconnected($repository),
            'own' => $setup->own($repository),
            'shared' => $setup->shared($repository),
        ]);
    }

    public function tasks(Request $request, Project $project, ProjectRepository $repository): View
    {
        $this->authorize('view', $project);

        return view('projects.repositories.tasks', [
            'project' => $project,
            'repository' => $repository,
            'items' => $this->openTasks($request, $project, $repository),
            'workspace' => $this->tasks,
            'canCreateTask' => $request->user()->can('createTask', $project),
        ]);
    }

    public function health(Request $request, Project $project, ProjectRepository $repository): View
    {
        $this->authorize('view', $project);
        $repository->load(RepositoryStatus::relations());

        return view('projects.repositories.health', [
            'project' => $project,
            'repository' => $repository,
            'status' => $this->status->of($repository),
            'open' => $this->status->vulnerabilities($repository),
            'disconnected' => $this->status->isDisconnected($repository),
            'canUpdate' => $request->user()->can('update', $project),
            'canCreateTask' => $request->user()->can('createTask', $project),
        ]);
    }

    private function openTasks(Request $request, Project $project, ProjectRepository $repository): Collection
    {
        return $this->tasks->items($request->user(), $project->organisation, TaskWorkspace::ALL, repositoryId: $repository->id);
    }
}
