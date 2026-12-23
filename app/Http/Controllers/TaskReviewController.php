<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Task;
use App\Services\Tasks\PullRequestReview;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class TaskReviewController extends Controller
{
    public function __invoke(Request $request, Project $project, Task $task, PullRequestReview $review): RedirectResponse
    {
        $this->authorize('view', $project);
        // A review can post to the ticket, so it is the same people's call as Move to UAT: those who approve plans.
        $this->authorize('approvePlan', $project);
        $data = $request->validate(['commits' => ['required', 'string', 'size:64'], 'post_to_jira' => ['sometimes', 'boolean']]);

        try {
            $result = $review->record($task, $request->user(), $data['commits'], $request->boolean('post_to_jira'));
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->to(route('projects.tasks.show', [$project, $task]).'#latest')->with('status', 'Your review is recorded. '.match (true) {
            ! $result['steps'] => 'The approved plan has no testing notes, so there was nothing to post. You can ask Pilot to write some.',
            $result['posted'] => "The testing notes are in the conversation and on {$task->external_id}.",
            $result['failed'] => "The testing notes are in the conversation, but Jira didn't take them. The conversation says why.",
            default => 'The testing notes are in the conversation.',
        });
    }
}
