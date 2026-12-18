<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreProjectRequest;
use App\Models\Project;
use App\Models\Task;
use App\Services\Billing\Billing;
use App\Services\CurrentOrganisation;
use App\Services\ProjectService;
use App\Services\ProjectSettings;
use App\Services\Tasks\TaskAttention;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;

class ProjectController extends Controller
{
    public function __construct(
        private readonly CurrentOrganisation $current,
        private readonly ProjectService $projects,
        private readonly Billing $billing,
    ) {}

    public function index(Request $request): View
    {
        $organisation = $this->current->for($request->user());
        abort_unless($organisation, 404);

        return view('projects.index', [
            'organisation' => $organisation,
            'projects' => $organisation->projects()->orderBy('name')->get(),
            'canCreate' => $request->user()->can('createProject', $organisation),
        ]);
    }

    public function create(Request $request): View
    {
        $organisation = $this->current->for($request->user());
        abort_unless($organisation, 404);
        $this->authorize('createProject', $organisation);

        return view('projects.create', [
            'organisation' => $organisation,
            'planLimit' => $this->billing->projectBlockReason($organisation),
        ]);
    }

    public function store(StoreProjectRequest $request): RedirectResponse
    {
        $organisation = $this->current->for($request->user());
        abort_unless($organisation, 404);
        $this->authorize('createProject', $organisation);

        $project = $this->projects->create($organisation, $request->user(), $request->validated());

        return redirect()->route('projects.show', $project)->with('status', 'Project created.');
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

    public function destroy(Request $request, Project $project): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('delete', $project);

        // Typing the name guards against deleting the wrong project from a stale tab.
        $request->validate(['confirm_name' => ['required', 'string', Rule::in([$project->name])]], [
            'confirm_name.required' => 'Type the project name to confirm.',
            'confirm_name.in' => 'That isn\'t the project name. Type it exactly as shown.',
        ]);

        try {
            $this->projects->delete($project, $request->user());
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('projects.index')->with('status', "Deleted {$project->name}.");
    }
}
