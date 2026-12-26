<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Task;
use App\Services\Tasks\TaskService;
use App\Services\Tasks\WaitingMessages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;

/** Messages written while Pilot was busy: send them now, take one back to change it, or remove one. */
class WaitingMessageController extends Controller
{
    public function __construct(private readonly WaitingMessages $waiting) {}

    public function send(Request $request, Project $project, Task $task, TaskService $tasks): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('chat', $task);

        try {
            $tasks->sendWaiting($task);
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->to(route('projects.tasks.show', [$project, $task]).'#latest');
    }

    /** Takes the message out of the queue and puts its text back in the message box, so it can't be sent half changed. */
    public function edit(Request $request, Project $project, Task $task, int $waitingMessage): RedirectResponse|Response
    {
        $this->authorize('view', $project);
        $this->authorize('chat', $task);
        $toComposer = redirect()->to(route('projects.tasks.show', [$project, $task]).'#composer');

        try {
            $body = $this->waiting->takeBack($task, $waitingMessage, $request->user(), $request->ajax());
        } catch (InvalidArgumentException $e) {
            return $request->ajax() ? response($e->getMessage(), 409) : $toComposer->with('composer_error', $e->getMessage());
        }

        return $request->ajax() ? response()->noContent() : $toComposer->withInput(['body' => $body]);
    }

    public function destroy(Request $request, Project $project, Task $task, int $waitingMessage): RedirectResponse
    {
        $this->authorize('view', $project);

        try {
            $this->waiting->remove($task, $waitingMessage, $request->user());
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->to(route('projects.tasks.show', [$project, $task]).'#latest');
    }
}
