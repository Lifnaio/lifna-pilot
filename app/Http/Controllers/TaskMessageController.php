<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Services\Tasks\AgentQuestions;
use App\Services\Tasks\OvernightPlanner;
use App\Services\Tasks\TaskService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class TaskMessageController extends Controller
{
    public function __construct(private readonly TaskService $tasks) {}

    public function store(Request $request, Project $project, Task $task): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);
        $data = $request->validate(['body' => ['required', 'string', 'max:20000']]);

        try {
            $this->tasks->sendMessage($task, $request->user(), $data['body']);
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->to(route('projects.tasks.show', [$project, $task]).'#latest');
    }

    public function answer(Request $request, Project $project, Task $task, TaskMessage $message): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);
        $data = $request->validate([
            'answers' => ['array', 'max:'.AgentQuestions::MAX_QUESTIONS],
            'answers.*.choice' => ['nullable', 'string', 'max:10'],
            'answers.*.other' => ['nullable', 'string', 'max:2000'],
            'note' => ['nullable', 'string', 'max:5000'],
        ]);

        try {
            $this->tasks->answerQuestions($task, $message, $request->user(), $data['answers'] ?? [], $data['note'] ?? null);
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->to(route('projects.tasks.show', [$project, $task]).'#latest');
    }

    public function retry(Request $request, Project $project, Task $task): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);

        try {
            $this->tasks->retry($task);
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('projects.tasks.show', [$project, $task]);
    }

    public function replyNow(Request $request, Project $project, Task $task, OvernightPlanner $overnight): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);

        if ($task->isWaitingForPickup()) {
            return back()->with('error', 'Pick up this ticket first.');
        }

        if (! $overnight->replyNow($task)) {
            return back()->with('error', 'There is no overnight reply waiting.');
        }

        return redirect()->to(route('projects.tasks.show', [$project, $task]).'#latest');
    }
}
