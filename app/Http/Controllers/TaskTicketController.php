<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Task;
use App\Services\Tasks\TicketCreator;
use App\Services\Tasks\TicketDraft;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

class TaskTicketController extends Controller
{
    public function __construct(
        private readonly TicketCreator $tickets,
        private readonly TicketDraft $drafts,
    ) {}

    /** Writes the ticket for the person to check. Nothing leaves Pilot until they create it. */
    public function draft(Request $request, Project $project, Task $task): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);
        $data = $request->validate(['destination' => ['required', 'string', 'max:60']]);

        if (! array_key_exists($data['destination'], $this->tickets->destinations($task, $request->user())['options'])) {
            return redirect()->route('projects.tasks.show', [$project, $task])->withErrors(['ticket' => 'Pick where to create the ticket.']);
        }

        $this->drafts->prepare($task, $request->user(), $data['destination']);

        return redirect()->route('projects.tasks.show', [$project, $task, 'ticket' => 'draft']);
    }

    /** The same people who can start tasks, since the ticket is the task's start in the team's tracker. */
    public function store(Request $request, Project $project, Task $task): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);
        $data = $request->validate([
            'destination' => ['required', 'string', 'max:60'],
            'ticket_title' => ['required', 'string', 'max:'.TicketCreator::MAX_TITLE],
            'ticket_description' => ['required', 'string', 'max:'.TicketCreator::MAX_BODY],
        ], [], ['ticket_title' => 'title', 'ticket_description' => 'description']);

        try {
            $task = $this->tickets->create($task, $request->user(), $data['destination'], $data['ticket_title'], $data['ticket_description']);
        } catch (InvalidArgumentException|RuntimeException $e) {
            // Back to the draft with what they wrote, so a refusal doesn't lose it.
            return redirect()->route('projects.tasks.show', [$project, $task, 'ticket' => 'draft'])->withInput()->withErrors(['ticket' => $e->getMessage()]);
        }

        $this->drafts->forget($task, $request->user());

        return redirect()->route('projects.tasks.show', [$project, $task])->with('status', "Created {$task->sourceLabel()}. Pilot now treats this task as picked up from it.");
    }
}
