<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Services\Tasks\PlanService;
use App\Services\Tasks\TaskRepositories;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class TaskRepositoryController extends Controller
{
    public function store(Request $request, Project $project, Task $task, PlanService $plans): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);
        $data = $request->validate(['repository_id' => ['required', 'integer']]);

        // Within the team, and (where the team follows GitHub) only a repository this person can read.
        $repository = ProjectRepository::query()
            ->whereIn('project_id', Project::query()->where('organisation_id', $project->organisation_id)->select('id'))
            ->findOrFail($data['repository_id']);

        try {
            $plans->addRepository($task, $repository, $request->user());
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('projects.tasks.show', [$project, $task])
            ->with('status', "{$repository->full_name} added. Pilot is updating the plan, which needs approving again before any code is written there.");
    }

    public function destroy(Request $request, Project $project, Task $task, ProjectRepository $repository, PlanService $plans): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);

        try {
            $kept = $plans->removeRepository($task, $repository, $request->user());
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('projects.tasks.show', [$project, $task])
            ->with('status', "{$repository->full_name} removed.".($kept ? '' : ' Pilot is updating the plan, which needs approving again before any code is written.'));
    }

    /** Moves a repository earlier or later in the order people are asked to merge in. */
    public function move(Request $request, Project $project, Task $task, TaskRepositories $repositories): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);
        $data = $request->validate(['repository_id' => ['required', 'integer'], 'direction' => ['required', 'in:earlier,later']]);

        try {
            $repositories->move($task, $task->repositories()->findOrFail($data['repository_id']), $data['direction'] === 'earlier', $request->user());
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->to(route('projects.tasks.show', [$project, $task]).'#task-repositories');
    }
}
