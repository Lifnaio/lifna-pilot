<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Task;
use App\Services\Tasks\PullRequestSync;
use Illuminate\Http\RedirectResponse;

class TaskCheckController extends Controller
{
    /** Reads the checks again now. Opening the task does the same every couple of minutes, so anyone who can open it may ask. */
    public function store(Project $project, Task $task, PullRequestSync $pullRequests): RedirectResponse
    {
        $this->authorize('view', $project);

        $readable = $pullRequests->recheck($task);

        return redirect()->to(route('projects.tasks.show', [$project, $task]).'#task-repositories')->with(...$readable
            ? ['status', 'Pilot can read the checks now.']
            : ['error', 'Pilot asked GitHub again and still can\'t read the checks. Task details says why.']);
    }
}
