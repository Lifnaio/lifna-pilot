<?php

namespace App\Http\Controllers;

use App\Services\CurrentOrganisation;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(Request $request, CurrentOrganisation $current): View
    {
        $organisation = $current->for($request->user());

        return view('dashboard', [
            'organisation' => $organisation,
            'projects' => $organisation?->projects()->latest()->limit(5)->get() ?? collect(),
            'canCreate' => $organisation && $request->user()->can('createProject', $organisation),
        ]);
    }
}
