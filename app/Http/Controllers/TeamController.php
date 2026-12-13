<?php

namespace App\Http\Controllers;

use App\Services\CurrentOrganisation;
use App\Services\OrganisationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TeamController extends Controller
{
    public function create(): View
    {
        return view('teams.create');
    }

    public function store(Request $request, OrganisationService $organisations, CurrentOrganisation $current): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
        ]);

        $team = $organisations->create($request->user(), trim($data['name']));
        $current->switch($request->user(), $team);

        return redirect()->route('members.index')->with('status', "{$team->name} is ready. Invite your team next.");
    }
}
