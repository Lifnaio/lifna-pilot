<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Task;
use App\Services\Tasks\TaskArchive;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class TaskArchiveController extends Controller
{
    public function __construct(private readonly TaskArchive $archive) {}

    public function store(Request $request, Project $project, Task $task): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('archive', $task);

        try {
            $this->archive->archive($task, $request->user());
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['archive' => $e->getMessage()]);
        }

        return redirect()->route('tasks.index', ['scope' => 'all'])->with('status', "Archived \"{$task->title}\". You'll find it under Archived on this page.");
    }

    public function destroy(Request $request, Project $project, Task $task): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('archive', $task);

        $this->archive->restore($task, $request->user());

        return back()->with('status', 'Task restored.');
    }
}
