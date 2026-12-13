<?php

namespace App\Http\Controllers;

use App\Services\CurrentOrganisation;
use App\Services\Reports\Dashboard;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(Request $request, CurrentOrganisation $current, Dashboard $dashboard): View
    {
        $organisation = $current->for($request->user());

        return view('dashboard', [
            'organisation' => $organisation,
            'dashboard' => $organisation ? $dashboard->for($organisation, $request->user()) : null,
            'canCreate' => $organisation && $request->user()->can('createProject', $organisation),
        ]);
    }
}
