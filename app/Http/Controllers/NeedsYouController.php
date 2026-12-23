<?php

namespace App\Http\Controllers;

use App\Services\Tasks\TaskWorkspace;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class NeedsYouController extends Controller
{
    /** The bell and its list as they are now, for a page that has been open a while (resources/js/needs-you.js). */
    public function __invoke(Request $request, int $organisation, TaskWorkspace $workspace): Response
    {
        // The team is the page's, which may not be the current one any more. A team they aren't in answers as if it didn't exist.
        $team = $request->user()->organisations()->findOrFail($organisation);

        return response()->view('components.layouts.partials.needs-you', [
            'currentOrganisation' => $team,
            'needsYouItems' => $workspace->items($request->user(), $team, TaskWorkspace::FEEDBACK),
            'needsYouElsewhere' => $workspace->waitingElsewhere($request->user(), $team),
        ])->header('Cache-Control', 'no-store, private');
    }
}
