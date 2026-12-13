<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreTaskRequest;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Services\Tasks\TaskService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TaskController extends Controller
{
    public function __construct(private readonly TaskService $tasks) {}

    public function create(Project $project): View
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);

        return view('tasks.create', [
            'project' => $project,
            'repositories' => $project->repositories()->orderBy('full_name')->get(),
            'hasKey' => $project->organisation->aiCredentials()->exists(),
        ]);
    }

    public function store(StoreTaskRequest $request, Project $project): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);
        $data = $request->validated();

        $repository = isset($data['repository_id'])
            ? $project->repositories()->findOrFail($data['repository_id'])
            : null;

        $task = $this->tasks->create($project, $request->user(), $data['title'] ?? null, $data['description'], $repository);

        return redirect()->route('projects.tasks.show', [$project, $task]);
    }

    public function show(Request $request, Project $project, Task $task): View
    {
        $this->authorize('view', $project);

        return view('tasks.show', $this->viewData($request, $project, $task));
    }

    public function messages(Request $request, Project $project, Task $task): View
    {
        $this->authorize('view', $project);

        return view('tasks.partials.chat', $this->viewData($request, $project, $task));
    }

    /** @return array<string, mixed> */
    private function viewData(Request $request, Project $project, Task $task): array
    {
        // A reply runs after the response in the web process; if that process died, don't spin forever.
        $task->messages()->where('status', TaskMessage::STATUS_PENDING)->where('created_at', '<', now()->subMinutes(10))
            ->update(['status' => TaskMessage::STATUS_FAILED, 'error' => 'The agent stopped before replying. Try again.']);

        $messages = $task->messages()->with('user:id,name')->get();

        return [
            'project' => $project,
            'task' => $task->load('creator:id,name', 'repository'),
            'messages' => $messages,
            'pending' => $messages->contains(fn ($m) => $m->isPending()),
            'canChat' => $request->user()->can('createTask', $project),
            'canApprove' => $request->user()->can('approvePlan', $project),
            'plans' => $task->plans()->with('decider:id,name')->get()->keyBy('task_message_id'),
            'latestPlanId' => $task->latestPlan()?->id,
            'canSeeSpend' => $request->user()->can('update', $project) || $task->created_by === $request->user()->id,
        ];
    }
}
