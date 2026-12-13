<?php

namespace App\Http\Controllers;

use App\Enums\OrganisationRole;
use App\Services\AuditLogger;
use App\Services\CurrentOrganisation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ApprovalSettingsController extends Controller
{
    public function __invoke(Request $request, CurrentOrganisation $current, AuditLogger $audit): RedirectResponse
    {
        $organisation = $current->for($request->user());
        abort_unless($organisation && ! $organisation->personal, 404);
        $this->authorize('manageMembers', $organisation);

        $data = $request->validate([
            'approver_role' => ['required', Rule::in(array_map(fn ($r) => $r->value, OrganisationRole::approverChoices()))],
        ]);

        $from = $organisation->approverRole()->value;
        $organisation->update(['approver_role' => $data['approver_role']]);
        $audit->record($organisation, $request->user(), 'organisation.approvers_changed', $organisation, ['from' => $from, 'to' => $data['approver_role']]);

        return back()->with('status', 'Approval settings saved.');
    }
}
