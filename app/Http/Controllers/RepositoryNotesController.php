<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\RepositoryNote;
use App\Services\Repositories\RepositoryNotes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class RepositoryNotesController extends Controller
{
    public function show(Request $request, Project $project, ProjectRepository $repository, RepositoryNotes $notes): View
    {
        $this->authorize('view', $project);

        return view('projects.repositories.notes', [
            'project' => $project,
            'repository' => $repository,
            'current' => $notes->current($repository),
            'history' => $repository->notes()->reorder()->latest('id')->with(['user', 'task'])->limit(30)->get(),
            'canEdit' => $request->user()->can('createTask', $project),
            'enabled' => RepositoryNotes::enabled(),
            'editing' => $request->boolean('edit'),
        ]);
    }

    public function build(Request $request, Project $project, ProjectRepository $repository, RepositoryNotes $notes): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);

        $result = $notes->build($repository, $request->user());

        return $result instanceof RepositoryNote
            ? back()->with('status', 'Pilot wrote new notes from the code.')
            : back()->with('error', $result);
    }

    public function update(Request $request, Project $project, ProjectRepository $repository, RepositoryNotes $notes): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);

        $data = $request->validate(['body' => ['required', 'string', 'max:'.RepositoryNotes::MAX_CHARS]]);
        $notes->edit($repository, $request->user(), $data['body']);

        return redirect()->route('projects.repositories.notes', [$project, $repository])->with('status', 'Notes saved.');
    }

    public function restore(Request $request, Project $project, ProjectRepository $repository, RepositoryNote $note, RepositoryNotes $notes): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);
        abort_unless($note->project_repository_id === $repository->id, 404);

        $notes->restore($repository, $request->user(), $note);

        return redirect()->route('projects.repositories.notes', [$project, $repository])->with('status', 'Earlier notes restored.');
    }

    public function destroy(Request $request, Project $project, ProjectRepository $repository, RepositoryNotes $notes): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);

        $notes->clear($repository, $request->user());

        return redirect()->route('projects.repositories.notes', [$project, $repository])->with('status', 'Notes cleared. Pilot starts again from the next merged task, or when someone builds them.');
    }
}
