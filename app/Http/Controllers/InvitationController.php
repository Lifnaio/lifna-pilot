<?php

namespace App\Http\Controllers;

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Services\Billing\PlanLimitReached;
use App\Services\CurrentOrganisation;
use App\Services\Demo\DemoMode;
use App\Services\InvitationEmailFailed;
use App\Services\InvitationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class InvitationController extends Controller
{
    public function __construct(
        private readonly CurrentOrganisation $current,
        private readonly InvitationService $invitations,
    ) {}

    public function store(Request $request): RedirectResponse
    {
        $organisation = $this->organisation($request);

        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255', ...DemoMode::emailRules()],
            'role' => ['required', Rule::enum(OrganisationRole::class)],
        ], ['email.ends_with' => DemoMode::emailMessage()]);

        try {
            $this->invitations->invite($organisation, $request->user(), $data['email'], OrganisationRole::from($data['role']));
        } catch (PlanLimitReached $e) {
            throw $e;
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['email' => $e->getMessage()]);
        } catch (InvitationEmailFailed $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', "Invitation sent to {$data['email']}.");
    }

    public function resend(Request $request, OrganisationInvitation $invitation): RedirectResponse
    {
        try {
            $this->invitations->resend($this->invitation($request, $invitation), $request->user());
        } catch (InvitationEmailFailed $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', "Invitation sent again to {$invitation->email}.");
    }

    public function destroy(Request $request, OrganisationInvitation $invitation): RedirectResponse
    {
        $this->invitations->revoke($this->invitation($request, $invitation), $request->user());

        return back()->with('status', "Invitation to {$invitation->email} revoked.");
    }

    private function organisation(Request $request): Organisation
    {
        $organisation = $this->current->for($request->user());
        abort_unless($organisation, 404);
        $this->authorize('manageMembers', $organisation);

        return $organisation;
    }

    private function invitation(Request $request, OrganisationInvitation $invitation): OrganisationInvitation
    {
        $organisation = $this->organisation($request);
        abort_unless($invitation->organisation_id === $organisation->id && $invitation->accepted_at === null, 404);

        return $invitation;
    }
}
