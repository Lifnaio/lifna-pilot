<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Task;
use App\Services\Tasks\TaskLiveSite;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class TaskLiveSiteController extends Controller
{
    public function update(Request $request, Project $project, Task $task, TaskLiveSite $liveSite): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('chat', $task);
        $data = $request->validate(['live_site' => ['required', 'boolean']]);

        $liveSite->set($task, $request->user(), (bool) $data['live_site']);

        return back()->with('status', $data['live_site']
            ? 'The agent can now look at the live site on this task.'
            : 'The agent won\'t look at the live site on this task.');
    }
}
