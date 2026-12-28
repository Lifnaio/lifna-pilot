<?php

namespace App\Http\Controllers;

use App\Models\ProjectRepository;
use App\Services\CurrentOrganisation;
use App\Services\Tasks\TaskAttention;
use App\Services\Tasks\TaskWorkspace;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Every task the person can open, across the team's repositories, with the sidebar's four lists and a search. */
class TaskIndexController extends Controller
{
    /** The state filter, in the words the page uses, over TaskAttention's four groups. */
    public const STATES = [
        TaskAttention::NEEDS_YOU => 'Needs someone',
        TaskAttention::WORKING => 'Pilot is working',
        TaskAttention::IN_REVIEW => 'With someone else',
        TaskAttention::DONE => 'Done',
    ];

    public function __invoke(Request $request, CurrentOrganisation $current, TaskWorkspace $workspace): View
    {
        $organisation = $current->for($request->user());
        abort_unless($organisation, 404);

        $scope = $workspace->scope($request);
        $search = trim((string) $request->query('q')) ?: null;
        // Only a repository of this team can narrow the list; anything else is ignored rather than revealed.
        $repositories = ProjectRepository::query()->whereIn('project_id', $organisation->projects()->select('id'))->orderBy('full_name')->get(['id', 'full_name', 'provider']);
        $repository = $repositories->firstWhere('id', (int) $request->query('repository'));

        $state = array_key_exists((string) $request->query('state'), self::STATES) ? (string) $request->query('state') : null;
        $items = $workspace->items($request->user(), $organisation, $scope, $search, $repository?->id, 200);
        $unfiltered = $scope === TaskWorkspace::ALL && ! $search && ! $repository;
        $counts = $workspace->counts($request->user(), $organisation, $unfiltered ? $items : null);

        if ($state) {
            // Something only a teammate can act on is with someone else for this person, as it is in the sidebar and on Overview.
            $items = $items->filter(fn (array $item) => $item['state']['group'] === $state
                || ($state === TaskAttention::IN_REVIEW && $item['state']['group'] === TaskAttention::NEEDS_YOU && ! $item['mine']))->values();
        }

        return view('tasks.index', [
            'organisation' => $organisation,
            'scope' => $scope,
            'search' => $search,
            'repositories' => $repositories,
            'repository' => $repository,
            'state' => $state,
            'items' => $items,
            'counts' => $counts,
            'workspace' => $workspace,
            'canCreate' => (bool) $organisation->roleOf($request->user())?->canCreateTasks(),
        ]);
    }
}
