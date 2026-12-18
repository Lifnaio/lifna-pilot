<?php

namespace App\Http\Controllers;

use App\Services\CurrentOrganisation;
use App\Services\OrganisationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class TwoFactorRequirementController extends Controller
{
    public function __invoke(Request $request, CurrentOrganisation $current, OrganisationService $organisations): RedirectResponse
    {
        $organisation = $current->for($request->user());
        abort_unless($organisation && ! $organisation->personal, 404);

        try {
            $organisations->setTwoFactorRequired($organisation, $request->user(), $required = $request->boolean('required'));
        } catch (AuthorizationException) {
            abort(403);
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', $required
            ? 'Everyone in this team now needs two-factor authentication. Members without it are asked to turn it on next time they open Pilot.'
            : 'Two-factor authentication is now up to each member.');
    }
}
