<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Task;
use App\Services\Jira\JiraFollowThrough;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class TaskJiraController extends Controller
{
    public function __construct(private readonly JiraFollowThrough $jira) {}

    /** Posting the approved plan to the ticket is an approver's call, the same people who approve it in Pilot. */
    public function store(Request $request, Project $project, Task $task): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('approvePlan', $project);
        abort_if($task->isWaitingForPickup(), 403);

        $note = $this->jira->catchUp($task, $request->user());

        return redirect()->route('projects.tasks.show', [$project, $task])->with('status', trim('Sent to Jira. The Jira updates line shows how it went. '.$note));
    }

    /** Moving to UAT hands the change to testers, which is the same people's call as approving the plan that made it. */
    public function uat(Request $request, Project $project, Task $task): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('approvePlan', $project);
        abort_unless($this->jira->canMoveToUat($task), 403);

        $this->jira->moveToUat($task, $request->user());

        return redirect()->route('projects.tasks.show', [$project, $task])->with('status', 'Sent to UAT. The Jira updates line shows how it went.');
    }

    /** Tries again to give the ticket to the tester the page named, who must still be the tester. */
    public function assign(Request $request, Project $project, Task $task): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('approvePlan', $project);
        $data = $request->validate(['tester_id' => ['required', 'integer']]);
        $tester = $this->jira->testerAwaitingTicket($task);

        if ($tester?->id !== (int) $data['tester_id']) {
            return back()->with('error', 'That person isn\'t waiting for this ticket any more, so nothing changed in Jira.');
        }

        $back = redirect()->to(route('projects.tasks.show', [$project, $task]).'#latest');

        return $this->jira->retryAssignment($task, $request->user(), $tester)
            ? $back->with('status', "{$task->external_id} is now assigned to {$tester->name} in Jira.")
            : $back->with('error', "{$task->external_id} still isn't assigned to {$tester->name} in Jira. The conversation says why.");
    }
}
