<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Task;
use App\Models\TicketSuggestion;
use App\Services\Jira\JiraFollowThrough;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Answering Pilot's suggested ticket updates. Changing a ticket is the call of people who may start
 * tasks: the same people whose pickup used to move it without asking.
 */
class TicketSuggestionController extends Controller
{
    public function __construct(private readonly JiraFollowThrough $jira) {}

    /** Choosing a different status means asking Jira what the ticket can move to, so it has a page of its own. */
    public function edit(Request $request, Project $project, Task $task, TicketSuggestion $ticketSuggestion): View
    {
        $this->allow($project, $task, $ticketSuggestion);

        return view('tasks.ticket-suggestion', [
            'project' => $project,
            'task' => $task,
            'suggestion' => $ticketSuggestion,
            'choices' => $this->jira->statusChoices($task, $request->user()),
        ]);
    }

    public function accept(Request $request, Project $project, Task $task, TicketSuggestion $ticketSuggestion): RedirectResponse
    {
        $this->allow($project, $task, $ticketSuggestion);
        // "" leaves the status alone and only posts the comments; a missing field accepts the suggestion as it is.
        $data = $request->validate(['target' => ['sometimes', 'nullable', 'string', 'regex:/^[1-9][0-9]{0,17}$/']]);

        $this->jira->accept($ticketSuggestion, $request->user(), $request->has('target') ? (string) ($data['target'] ?? '') : null);

        return redirect()->route('projects.tasks.show', [$project, $task])->with('status', 'Sent to the ticket. The Jira updates line in Task details shows how it went.');
    }

    public function decline(Request $request, Project $project, Task $task, TicketSuggestion $ticketSuggestion): RedirectResponse
    {
        $this->allow($project, $task, $ticketSuggestion);

        $this->jira->decline($ticketSuggestion, $request->user());

        return redirect()->route('projects.tasks.show', [$project, $task])->with('status', 'Left the ticket as it is.');
    }

    private function allow(Project $project, Task $task, TicketSuggestion $suggestion): void
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);

        // A second tab, or a teammate who was quicker: nothing went wrong, so back to the task instead of an error page.
        if (! $suggestion->isPending()) {
            throw new HttpResponseException(redirect()->route('projects.tasks.show', [$project, $task])
                ->with('status', $suggestion->status === TicketSuggestion::STATUS_REPLACED
                    ? 'This suggestion was out of date, so Pilot withdrew it. The ticket wasn\'t changed.'
                    : 'This suggestion has already been answered. The ticket wasn\'t changed again.'));
        }
    }
}
