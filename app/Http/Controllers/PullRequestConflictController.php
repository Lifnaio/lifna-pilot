<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Task;
use App\Services\Tasks\ConflictResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class PullRequestConflictController extends Controller
{
    public function store(Request $request, Project $project, Task $task, ConflictResolver $resolver): RedirectResponse
    {
        $this->authorize('view', $project);
        // Pushing a merge commit is a change like a plan's, so it needs the same people.
        $this->authorize('approvePlan', $project);

        try {
            $resolver->start($task, $request->user());
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->to(route('projects.tasks.show', [$project, $task]).'#latest');
    }
}
