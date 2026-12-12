<?php

namespace App\Http\Controllers;

use App\Models\Organisation;
use App\Services\CurrentOrganisation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class OrganisationSwitchController extends Controller
{
    public function __invoke(Request $request, Organisation $organisation, CurrentOrganisation $current): RedirectResponse
    {
        $this->authorize('view', $organisation);
        $current->switch($request->user(), $organisation);

        return redirect()->route('projects.index');
    }
}
