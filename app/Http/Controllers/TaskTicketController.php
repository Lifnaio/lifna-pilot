<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Task;
use App\Services\Tasks\TicketCreator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

class TaskTicketController extends Controller
{
    public function __construct(private readonly TicketCreator $tickets) {}

    /** The same people who can start tasks, since the ticket is the task's start in the team's tracker. */
    public function store(Request $request, Project $project, Task $task): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);
        $data = $request->validate(['destination' => ['required', 'string', 'max:60']]);

        try {
            $task = $this->tickets->create($task, $request->user(), $data['destination']);
        } catch (InvalidArgumentException|RuntimeException $e) {
            return redirect()->route('projects.tasks.show', [$project, $task])->withErrors(['ticket' => $e->getMessage()]);
        }

        return redirect()->route('projects.tasks.show', [$project, $task])->with('status', "Created {$task->sourceLabel()}. Pilot now treats this task as picked up from it.");
    }
}
