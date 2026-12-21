<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Services\Tasks\TaskCollaborators;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class TaskCollaboratorController extends Controller
{
    public function __construct(private readonly TaskCollaborators $collaborators) {}

    public function store(Request $request, Project $project, Task $task): RedirectResponse
    {
        $this->authorize('view', $project);
        $data = $request->validate(['user_id' => ['required', 'integer']]);
        $person = User::find($data['user_id']);

        try {
            if (! $person) {
                throw new InvalidArgumentException('That person isn\'t in this team.');
            }
            $this->collaborators->add($task, $request->user(), $person);
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        // From the chat box, land back at the conversation rather than the top of the page.
        $to = $request->input('from') === 'chat' ? route('projects.tasks.show', [$project, $task]).'#latest' : url()->previous();

        // Checked before they try: GitHub decides, so say plainly what they will and won't see.
        if (! $this->collaborators->canOpen($task, $person)) {
            return redirect()->to($to)->with('status', "{$person->name} is invited, but GitHub says they can't read every repository this task works on. Until they can, Pilot shows them only that you invited them, with a way to request access.");
        }

        return redirect()->to($to)->with('status', "{$person->name} can now work on this task with you.".($person->email_review_requests ? ' They\'ve been emailed.' : ''));
    }

    public function destroy(Request $request, Project $project, Task $task, User $collaborator): RedirectResponse
    {
        $this->authorize('view', $project);

        try {
            $this->collaborators->remove($task, $request->user(), $collaborator);
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        $leaving = $collaborator->is($request->user());

        return $leaving
            ? redirect()->route('projects.show', $project)->with('status', 'You\'re no longer on that task.')
            : back()->with('status', "{$collaborator->name} is no longer on this task.");
    }
}
