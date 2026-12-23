<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Task;
use App\Services\Jira\JiraFollowThrough;
use App\Services\Jira\JiraPeople;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class TaskJiraController extends Controller
{
    /** Chosen in place of an account, when none of those offered is the tester's. */
    public const ASSIGN_MYSELF = 'none';

    public function __construct(private readonly JiraFollowThrough $jira, private readonly JiraPeople $people) {}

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

    /** Tries again to give the ticket to the tester the page named, who must still be the tester. */
    public function assign(Request $request, Project $project, Task $task): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('approvePlan', $project);
        $data = $request->validate(['tester_id' => ['required', 'integer'], 'account' => ['nullable', 'string', 'max:128']]);
        $tester = $this->jira->testerAwaitingTicket($task);

        if ($tester?->id !== (int) $data['tester_id']) {
            return back()->with('error', 'That person isn\'t waiting for this ticket any more, so nothing changed in Jira.');
        }

        $back = redirect()->to(route('projects.tasks.show', [$project, $task]).'#latest');
        $account = $data['account'] ?? null;

        if ($account === self::ASSIGN_MYSELF) {
            $this->jira->leaveAssignment($task, $request->user(), $tester);

            return $back->with('status', "Left as it is. Assign {$task->external_id} in Jira yourself. {$tester->name} is still the tester in Pilot.");
        }

        if ($account !== null) {
            try {
                $this->people->confirm($task, $tester, $request->user(), $account);
            } catch (InvalidArgumentException $e) {
                return $back->with('error', $e->getMessage());
            }
        }

        return $this->jira->retryAssignment($task, $request->user(), $tester)
            ? $back->with('status', "{$task->external_id} is now assigned to {$tester->name} in Jira.")
            : $back->with('error', "{$task->external_id} still isn't assigned to {$tester->name} in Jira. The conversation says why.");
    }
}
