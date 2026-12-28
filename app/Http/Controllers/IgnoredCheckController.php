<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Task;
use App\Services\Billing\PlanLimitReached;
use App\Services\Tasks\IgnoredChecks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/** What people do about a failing check their task didn't cause: ignore it, or start a task for it. */
class IgnoredCheckController extends Controller
{
    public function __construct(private readonly IgnoredChecks $checks) {}

    public function store(Request $request, Project $project, Task $task, int $repository): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('approvePlan', $project);
        $data = $request->validate(['sha' => ['required', 'string', 'max:40'], 'reason' => ['required', 'string', 'max:500']]);

        return $this->attempt($project, $task, fn () => $this->checks->ignore($this->leg($task, $repository), $request->user(), $data['sha'], trim($data['reason'])));
    }

    public function destroy(Request $request, Project $project, Task $task, int $repository): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('approvePlan', $project);

        return $this->attempt($project, $task, fn () => $this->checks->stopIgnoring($this->leg($task, $repository), $request->user()));
    }

    public function followUp(Request $request, Project $project, Task $task, int $repository): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);
        $next = null;

        $back = $this->attempt($project, $task, function () use ($request, $task, $repository, &$next) {
            $next = $this->checks->followUp($this->leg($task, $repository), $request->user());
        });

        return $next ? redirect()->route('projects.tasks.show', [$project, $next]) : $back;
    }

    private function leg(Task $task, int $repository): Task
    {
        $leg = $task->legs()->first(fn (Task $leg) => $leg->project_repository_id === $repository);
        abort_unless($leg !== null, 404);

        return $leg;
    }

    private function attempt(Project $project, Task $task, callable $work): RedirectResponse
    {
        $page = redirect()->to(route('projects.tasks.show', [$project, $task]).'#latest');

        try {
            $work();
        } catch (PlanLimitReached $e) {
            throw $e; // shows its own message, with the way to upgrade
        } catch (InvalidArgumentException $e) {
            return $page->with('error', $e->getMessage());
        }

        return $page;
    }
}
