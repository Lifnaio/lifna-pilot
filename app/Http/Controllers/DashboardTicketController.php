<?php

namespace App\Http\Controllers;

use App\Services\CurrentOrganisation;
use App\Services\Tasks\NextTickets;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The Overview's tickets to pick up next. Loaded after the page, since it searches Jira, GitHub and
 * GitLab for each project and the Overview shouldn't wait on them.
 */
class DashboardTicketController extends Controller
{
    private const LIMIT = 6;

    public function __invoke(Request $request, CurrentOrganisation $current, NextTickets $next): View
    {
        $organisation = $current->for($request->user());
        abort_unless($organisation, 404);

        return view('dashboard.next-tickets', $next->for($organisation, $request->user(), self::LIMIT));
    }
}
