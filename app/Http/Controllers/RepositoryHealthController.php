<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\ProjectRepository;
use App\Services\Repositories\RepositoryHealthScanner;
use App\Services\Tasks\TaskService;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class RepositoryHealthController extends Controller
{
    public function scan(Project $project, ProjectRepository $repository, RepositoryHealthScanner $scanner): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);

        try {
            $scanner->scan($repository);
        } catch (RequestException) {
            return back()->with('error', 'GitHub could not be reached. Please try again.');
        }

        return back()->with('status', "Scanned {$repository->full_name}.");
    }

    public function createTask(Request $request, Project $project, ProjectRepository $repository, string $check, TaskService $tasks): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);

        // The task text comes from Pilot's own suggestion list, never from the request.
        $suggestion = RepositoryHealthScanner::suggestion($check);
        abort_unless($suggestion, 404);

        $task = $tasks->create($project, $request->user(), $suggestion['task_title'], $suggestion['task_description'], $repository);

        return redirect()->route('projects.tasks.show', [$project, $task]);
    }
}
