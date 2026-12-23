<?php

namespace App\Http\Controllers;

use App\Models\JiraComment;
use App\Models\Project;
use App\Models\Task;
use App\Services\Jira\JiraCommentService;
use App\Services\Jira\JiraConnectionService;
use App\Services\Jira\JiraNeedsReconnect;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class JiraCommentController extends Controller
{
    public function __construct(
        private readonly JiraCommentService $comments,
        private readonly JiraConnectionService $connections,
    ) {}

    public function post(Request $request, Project $project, Task $task, JiraComment $jiraComment): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('approvePlan', $project);

        $data = $request->validate(['body' => ['required', 'string', 'max:'.JiraCommentService::MAX_BODY]]);

        try {
            $posted = $this->comments->post($jiraComment, $request->user(), $data['body']);
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        } catch (JiraNeedsReconnect $e) {
            $this->connections->unlink($project->organisation, $request->user());

            return back()->withInput()->with('error', $e->getMessage());
        } catch (ConnectionException) {
            return back()->withInput()->with('error', 'Jira could not be reached. Please try again.');
        }

        $back = redirect()->route('projects.tasks.show', [$project, $task]);

        // An earlier try that Jira never confirmed had reached the ticket, so that one stands and this text wasn't sent.
        return $posted->posted_body === trim($data['body'])
            ? $back->with('status', "Comment posted to {$task->external_id}.")
            : $back->with('error', "An earlier version of this comment had already reached {$task->external_id}, so your changes weren't posted. The task shows what Jira has.");
    }
}
