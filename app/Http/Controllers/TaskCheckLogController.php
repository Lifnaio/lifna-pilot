<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Task;
use App\Services\Tasks\PullRequestChecks;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TaskCheckLogController extends Controller
{
    public function show(Request $request, Project $project, Task $task, int $repository, PullRequestChecks $checks): View
    {
        $this->authorize('view', $project);
        // CI logs can print more than a task shows, so like deploy logs they're for people who work on tasks, not viewers.
        $this->authorize('createTask', $project);

        $leg = $task->project_repository_id === $repository && $task->legs()->count() === 1 ? $task : $task->legIn($repository);
        abort_unless($leg && $leg->repository, 404);

        return view('tasks.check-logs', [
            'project' => $project,
            'task' => $task,
            'leg' => $leg,
            'repository' => $leg->repository,
            ...$checks->failedLogs($leg),
        ]);
    }
}
