<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Task;
use App\Models\TaskTestRun;
use App\Models\User;
use App\Services\Tasks\TaskTesting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class TaskTestingController extends Controller
{
    public function __construct(private readonly TaskTesting $testing) {}

    public function store(Request $request, Project $project, Task $task): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('chat', $task);
        $data = $request->validate(['tester_id' => ['required', 'integer']]);
        $tester = User::find($data['tester_id']);

        try {
            if (! $tester) {
                throw new InvalidArgumentException('That person can\'t sign off testing on this team.');
            }
            $this->testing->request($task, $request->user(), $tester);
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->to(route('projects.tasks.show', [$project, $task]).'#testing')->with('status', $tester->is($request->user())
            ? 'Over to you: test it on the preview, then record the result here.'
            : "{$tester->name} has been asked to test it. They've been emailed.");
    }

    public function record(Request $request, Project $project, Task $task, TaskTestRun $run): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('chat', $task);
        abort_unless($run->task_id === $task->id && $task->project_id === $project->id, 404);
        $data = $request->validate(['result' => ['required', 'in:passed,failed'], 'note' => ['nullable', 'string', 'max:5000']]);

        try {
            $this->testing->record($run, $request->user(), $data['result'] === 'passed', $data['note'] ?? null);
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('projects.tasks.show', [$project, $task])->with('status', $data['result'] === 'passed'
            ? 'Testing passed. It\'s recorded against the commit you tested.'
            : 'Testing failed. Your note has gone to Pilot, which will plan a fix.');
    }
}
