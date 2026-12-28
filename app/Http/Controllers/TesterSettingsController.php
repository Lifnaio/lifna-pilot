<?php

namespace App\Http\Controllers;

use App\Services\CurrentOrganisation;
use App\Services\OrganisationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class TesterSettingsController extends Controller
{
    public function __invoke(Request $request, CurrentOrganisation $current, OrganisationService $organisations): RedirectResponse
    {
        $organisation = $current->for($request->user());
        abort_unless($organisation && ! $organisation->personal, 404);
        $this->authorize('manageMembers', $organisation);

        $data = $request->validate([
            'testers' => ['array'],
            'testers.*' => ['integer'],
        ]);

        try {
            $organisations->setTesters($organisation, $request->user(), array_map('intval', $data['testers'] ?? []));
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', 'Testers saved.');
    }
}
