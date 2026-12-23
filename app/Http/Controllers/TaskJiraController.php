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

        $result = $this->jira->catchUp($task, $request->user());
        $back = redirect()->route('projects.tasks.show', [$project, $task]);

        if ($result['complete']) {
            return $back->with('status', $result['text']);
        }
        if (! $result['off']) {
            return $back->with('warning', $result['text']);
        }

        return $request->user()->can('update', $project)
            ? $back->with('warning', $result['text'].' Turn on what you want posted, then press Send to Jira again.')->with('warning_link', ['label' => 'Choose Jira updates in Settings', 'url' => route('projects.settings', $project).'#jira'])
            : $back->with('warning', $result['text'].' An owner or admin can change that in Settings.');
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
}
