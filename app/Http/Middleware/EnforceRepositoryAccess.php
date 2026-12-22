<?php

namespace App\Http\Middleware;

use App\Models\Task;
use App\Services\Repositories\RepositoryAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Makes the signed-in person the viewer for the rest of the request, so repositories and tasks
 * they can't see on GitHub are left out of every query (A49), and decides what someone opening a
 * task by its address gets: the task, a restricted-access page if they were invited to it, or the
 * same 404 as a task that doesn't exist.
 *
 * Runs before route bindings are resolved, so a hidden task can still tell "invited" from "unknown".
 */
class EnforceRepositoryAccess
{
    public function __construct(private readonly RepositoryAccess $access) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Never inherit a viewer from an earlier request on a long-lived worker.
        RepositoryAccess::actAs(null);
        $user = $request->user();

        if (! $user) {
            return $next($request);
        }

        // The super admin area is the operator's, who holds the database anyway. Anyone else who tries its address gets a
        // 404 page with their own task list around it, so they stay the viewer there too.
        if ($request->route()?->named('admin.*') && $user->isSuperAdmin()) {
            return $next($request);
        }

        $taskId = $request->route()?->parameter('task');
        $taskId = $taskId instanceof Task ? $taskId->getKey() : $taskId;

        if (is_numeric($taskId) && ($task = Task::query()->with('project.organisation')->find((int) $taskId)) && $task->project) {
            $organisation = $task->project->organisation;

            if ($organisation->roleOf($user) !== null && $this->access->follows($organisation) && ! $this->access->canSeeTask($user, $task, verify: true)) {
                $invited = $this->access->invited($task, $user);
                // The page's own lists (the sidebar) are the viewer's too, on the 404 page as much as on the restricted one.
                RepositoryAccess::actAs($user);
                abort_unless($invited, 404);

                return response()->view('tasks.restricted', [
                    'task' => $task,
                    'inviter' => $this->access->inviter($task, $user),
                    'requested' => $this->access->hasRequested($task, $user),
                    'linked' => ! $this->access->lacksIdentity($user, $task),
                ], 403);
            }
        }

        // Teams that share everything are left exactly as they were: no viewer, no extra conditions on any query.
        if ($user->organisations()->where('repository_access', RepositoryAccess::MODE_PROVIDER)->exists()) {
            RepositoryAccess::actAs($user);
        }

        return $next($request);
    }

    /** Work queued to run after the response isn't the viewer's own, so it sees everything again. */
    public function terminate(Request $request, Response $response): void
    {
        RepositoryAccess::actAs(null);
    }
}
