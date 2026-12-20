<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Services\Tasks\PlanService;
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
}
