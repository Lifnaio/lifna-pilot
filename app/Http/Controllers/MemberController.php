<?php

namespace App\Http\Controllers;

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Billing\PlanLimitReached;
use App\Services\CurrentOrganisation;
use App\Services\OrganisationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;

class MemberController extends Controller
{
    public function __construct(
        private readonly CurrentOrganisation $current,
        private readonly OrganisationService $organisations,
    ) {}

    public function index(Request $request): View
    {
        $organisation = $this->organisation($request);

        return view('settings.members', [
            'organisation' => $organisation,
            'members' => $organisation->members()->orderBy('name')->get(),
            'myRole' => $organisation->roleOf($request->user()),
            'roles' => OrganisationRole::cases(),
            'invitations' => $organisation->invitations()->pending()->with('inviter')->latest()->get(),
        ]);
    }

    public function update(Request $request, User $member): RedirectResponse
    {
        $organisation = $this->organisation($request, $member);
        $this->authorize('manageMembers', $organisation);

        $data = $request->validate([
            'role' => ['required', Rule::enum(OrganisationRole::class)],
        ]);

        try {
            $this->organisations->changeRole($organisation, $request->user(), $member, OrganisationRole::from($data['role']));
        } catch (PlanLimitReached $e) {
            throw $e;
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', "{$member->name} is now ".OrganisationRole::from($data['role'])->label().'.');
    }

    public function approver(Request $request, User $member): RedirectResponse
    {
        $organisation = $this->organisation($request, $member);
        $this->authorize('manageMembers', $organisation);

        $approves = $request->boolean('approves_plans');

        try {
            $this->organisations->setPlanApprover($organisation, $request->user(), $member, $approves);
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', $approves
            ? "{$member->name} can now approve plans."
            : "{$member->name} can no longer approve plans, unless their role allows it.");
    }

    public function destroy(Request $request, User $member): RedirectResponse
    {
        $organisation = $this->organisation($request, $member);
        $leaving = $request->user()->is($member);

        try {
            $this->organisations->removeMember($organisation, $request->user(), $member);
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $leaving
                ? 'You are the last owner. Make someone else an owner before you leave.'
                : $e->getMessage());
        }

        return $leaving
            ? redirect()->route('dashboard')->with('status', "You left {$organisation->name}.")
            : back()->with('status', "{$member->name} was removed from {$organisation->name}.");
    }

    private function organisation(Request $request, ?User $member = null): Organisation
    {
        $organisation = $this->current->for($request->user());
        abort_unless($organisation, 404);

        if ($member) {
            abort_unless($organisation->members()->whereKey($member->id)->exists(), 404);
        }

        return $organisation;
    }
}
