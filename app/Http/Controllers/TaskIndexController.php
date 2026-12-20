<?php

namespace App\Http\Controllers;

use App\Models\ProjectRepository;
use App\Services\CurrentOrganisation;
use App\Services\Tasks\TaskWorkspace;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Every task the person can open, across the team's repositories, with the sidebar's four lists and a search. */
class TaskIndexController extends Controller
{
    public function __invoke(Request $request, CurrentOrganisation $current, TaskWorkspace $workspace): View
    {
        $organisation = $current->for($request->user());
        abort_unless($organisation, 404);

        $scope = $workspace->scope($request);
        $search = trim((string) $request->query('q')) ?: null;
        // Only a repository of this team can narrow the list; anything else is ignored rather than revealed.
        $repositories = ProjectRepository::query()->whereIn('project_id', $organisation->projects()->select('id'))->orderBy('full_name')->get(['id', 'full_name', 'provider']);
        $repository = $repositories->firstWhere('id', (int) $request->query('repository'));

        return view('tasks.index', [
            'organisation' => $organisation,
            'scope' => $scope,
            'search' => $search,
            'repositories' => $repositories,
            'repository' => $repository,
            'items' => $workspace->items($request->user(), $organisation, $scope, $search, $repository?->id, 200),
            'canCreate' => (bool) $organisation->roleOf($request->user())?->canCreateTasks(),
        ]);
    }
}
