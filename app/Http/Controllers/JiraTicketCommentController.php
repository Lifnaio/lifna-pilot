<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Task;
use App\Services\Billing\PlanLimitReached;
use App\Services\Tasks\JiraCommentAlerts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/** What people do about a new comment on a task's Jira ticket. */
class JiraTicketCommentController extends Controller
{
    public function __construct(private readonly JiraCommentAlerts $alerts) {}

    public function plan(Request $request, Project $project, Task $task, int $message): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('chat', $task);

        return $this->attempt($project, $task, function () use ($request, $task, $message) {
            $this->alerts->plan($task, $request->user(), $message);
        });
    }

    public function read(Request $request, Project $project, Task $task, int $message): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('chat', $task);

        return $this->attempt($project, $task, function () use ($request, $task, $message) {
            $this->alerts->read($task, $request->user(), $message);
        }, 'Marked as read.');
    }

    public function followUp(Request $request, Project $project, Task $task, int $message): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);
        $next = null;

        $back = $this->attempt($project, $task, function () use ($request, $task, $message, &$next) {
            $next = $this->alerts->followUp($task, $request->user(), $message);
        });

        return $next ? redirect()->route('projects.tasks.show', [$project, $next]) : $back;
    }

    private function attempt(Project $project, Task $task, callable $work, ?string $status = null): RedirectResponse
    {
        $page = redirect()->to(route('projects.tasks.show', [$project, $task]).'#latest');

        try {
            $work();
        } catch (PlanLimitReached $e) {
            throw $e; // shows its own message, with the way to upgrade
        } catch (InvalidArgumentException $e) {
            return $page->with('error', $e->getMessage());
        }

        return $status ? $page->with('status', $status) : $page;
    }
}
