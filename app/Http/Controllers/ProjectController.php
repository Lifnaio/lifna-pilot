<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Task;
use App\Services\CurrentOrganisation;
use App\Services\ProjectSettings;
use App\Services\Tasks\TaskAttention;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ProjectController extends Controller
{
    public function __construct(
        private readonly CurrentOrganisation $current,
    ) {}

    /** Projects and groups aren't shown any more (21 Dec 2026): old links land on Repositories. */
    public function index(): RedirectResponse
    {
        return redirect()->route('repositories.index');
    }

    /**
     * Repository defaults: the team's Jira, issue, hosting, log and branch settings, which every
     * repository follows unless its own settings say otherwise.
     */
    public function defaults(Request $request, ProjectSettings $settings): View|RedirectResponse
    {
        $organisation = $this->current->for($request->user());
        abort_unless($organisation, 404);
        $project = $organisation->projects()->orderBy('id')->first();

        if ($project === null) {
            // Nothing to set until the first repository arrives; the workspace is made with it.
            return redirect()->route('repositories.index')->with('status', 'Add a repository first, then set the defaults it follows.');
        }

        return $this->settings($request, $project, $settings);
    }

    public function show(Request $request, Project $project, TaskAttention $attention): View
    {
        $this->authorize('view', $project);

        $user = $request->user();
        $archived = $request->boolean('archived');
        $tasks = $project->tasks()
            ->when($archived, fn ($query) => $query->whereNotNull('archived_at'), fn ($query) => $query->notArchived())
            ->latest('updated_at')->with(['creator:id,name', 'latestMessage:id,task_id,role,status'])->withSharedCount()->limit(50)->get()
            ->each(fn (Task $task) => $task->setRelation('project', $project));

        // The person's own unfinished tasks lead the page; everything else in the project follows.
        $sharedWithYou = $project->tasks()->whereHas('collaborators', fn ($query) => $query->whereKey($user->id))->pluck('id');
        $yours = $archived ? collect() : $attention->forUser($user, $tasks->filter(
            fn (Task $task) => ! in_array($task->status, Task::FINISHED, true) && ! $task->isWaitingForPickup()
                && ($task->created_by === $user->id || $sharedWithYou->contains($task->id))
        ));

        return view('projects.show', [
            'project' => $project,
            'archived' => $archived,
            'archivedCount' => $project->tasks()->whereNotNull('archived_at')->count(),
            'hasRepositories' => $project->repositories()->exists(),
            'canCreateTask' => $user->can('createTask', $project),
            'yourTasks' => $yours,
            'tasks' => $tasks->reject(fn (Task $task) => $yours->contains(fn ($item) => $item['task']->is($task)))->values(),
        ]);
    }

    public function settings(Request $request, Project $project, ProjectSettings $settings): View
    {
        $this->authorize('view', $project);
        $this->authorize('update', $project);

        return view('projects.settings', [
            'project' => $project,
            'canCreateTask' => $request->user()->can('createTask', $project),
            'taskCount' => $project->tasks()->count(),
            ...$settings->for($project, $request->user()),
        ]);
    }
}
