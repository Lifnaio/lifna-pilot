<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Task;
use App\Services\Hosting\DeployActivity;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TaskDeployController extends Controller
{
    public function show(Request $request, Project $project, Task $task, DeployActivity $activity): View
    {
        $this->authorize('view', $project);
        // Deploy logs can show more than a task does, so they're for the people who work on tasks, not viewers.
        $this->authorize('createTask', $project);

        return view('tasks.deploys', ['project' => $project, 'task' => $task->load('repository'), ...$activity->for($task, $request->user())]);
    }
}
