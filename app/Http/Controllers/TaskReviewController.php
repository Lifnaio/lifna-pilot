<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Task;
use App\Services\Jira\JiraFollowThrough;
use App\Services\Tasks\PullRequestReview;
use App\Services\Tasks\PullRequestUnavailable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class TaskReviewController extends Controller
{
    public function store(Request $request, Project $project, Task $task, PullRequestReview $review): RedirectResponse
    {
        $this->authorize('view', $project);
        // A review can post to the ticket, so it is the same people's call as Move to UAT: those who approve plans.
        $this->authorize('approvePlan', $project);
        $data = $request->validate(['commits' => ['required', 'string', 'size:64'], 'post_to_jira' => ['sometimes', 'boolean']]);

        try {
            $result = $review->record($task, $request->user(), $data['commits'], $request->boolean('post_to_jira'));
        } catch (InvalidArgumentException|PullRequestUnavailable $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->to(route('projects.tasks.show', [$project, $task]).'#latest')->with('status', 'Your review is recorded. '.match (true) {
            ! $result['steps'] => 'The approved plan has no testing notes, so there was nothing to post. You can ask Pilot to write some.',
            $result['jira'] === 'sent' => "The testing notes are in the conversation and on {$task->external_id}.",
            $result['jira'] === 'waiting' => "The testing notes are in the conversation, and an earlier attempt may still be posting them to {$task->external_id}. Check back in two minutes.",
            $result['jira'] === 'failed' => "The testing notes are in the conversation, but they didn't reach {$task->external_id}. You can retry without reviewing again.",
            default => 'The testing notes are in the conversation.',
        });
    }

    /** Sends testing notes that didn't reach Jira when they were asked for. The review they came with stands, so it isn't asked for again. */
    public function retry(Request $request, Project $project, Task $task, JiraFollowThrough $jira): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('approvePlan', $project);

        if (! $jira->testStepsUnsent($task)) {
            return back()->with('status', 'There are no testing notes waiting to go to Jira.');
        }

        $back = redirect()->to(route('projects.tasks.show', [$project, $task]).'#latest');

        $tester = $jira->testerAwaitingTicket($task);

        return match ($jira->postTestSteps($task, $request->user())) {
            true => $back->with('status', "The testing notes are now on {$task->external_id}".($tester && $task->fresh()->ticket_assignee_user_id === $tester->id ? ", and it's assigned to {$tester->name}." : '.')),
            false => $back->with('error', "The testing notes still didn't reach {$task->external_id}. The conversation says why."),
            null => $back->with('status', 'Jira hasn\'t confirmed the last attempt yet. Try again in two minutes: Pilot checks the ticket first, so nothing is posted twice.'),
        };
    }
}
