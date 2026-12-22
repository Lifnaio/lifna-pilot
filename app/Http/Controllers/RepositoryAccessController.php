<?php

namespace App\Http\Controllers;

use App\Models\Task;
use App\Services\CurrentOrganisation;
use App\Services\Repositories\RepositoryAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class RepositoryAccessController extends Controller
{
    public function __construct(private readonly RepositoryAccess $access) {}

    /** Owners and admins choose whether the team shares every repository or follows GitHub. */
    public function update(Request $request, CurrentOrganisation $current): RedirectResponse
    {
        $organisation = $current->for($request->user());
        abort_unless($organisation, 404);
        $this->authorize('manageWorkflows', $organisation);

        $data = $request->validate(['repository_access' => ['required', Rule::in([RepositoryAccess::MODE_TEAM, RepositoryAccess::MODE_PROVIDER])]]);

        try {
            $this->access->setMode($organisation, $request->user(), $data['repository_access']);
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', $data['repository_access'] === RepositoryAccess::MODE_PROVIDER
            ? 'Pilot follows GitHub and GitLab: each person sees only the repositories their own account can read there, and the tasks that work on those.'
            : 'Everyone in the team can see every repository and task.');
    }

    /**
     * Someone invited to a task they can't open asks for access. The task is looked up by id
     * without route binding, since it is hidden from them, and anyone not invited gets a 404.
     */
    public function request(Request $request, int $restricted): RedirectResponse
    {
        $task = RepositoryAccess::unrestricted(fn () => Task::query()->with('project.organisation')->find($restricted));
        abort_unless($task && $this->access->invited($task, $request->user()), 404);

        try {
            $this->access->requestAccess($task, $request->user());
        } catch (InvalidArgumentException) {
            // They can see it after all (access arrived meanwhile): send them to the task.
            return redirect()->route('projects.tasks.show', [$task->project_id, $task->id]);
        }

        return redirect()->route('projects.tasks.show', [$task->project_id, $task->id])
            ->with('status', 'Request sent. Pilot has told the people who can give you access on GitHub.');
    }
}
