<?php

namespace App\Http\Controllers;

use App\Actions\Fortify\PasswordValidationRules;
use App\Models\OrganisationInvitation;
use App\Models\User;
use App\Services\CurrentOrganisation;
use App\Services\InvitationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use InvalidArgumentException;

class AcceptInvitationController extends Controller
{
    use PasswordValidationRules;

    public function __construct(
        private readonly InvitationService $invitations,
        private readonly CurrentOrganisation $current,
    ) {}

    public function show(Request $request, string $token): View
    {
        $invitation = $this->find($token);
        $user = $request->user();

        if (! $user) {
            // Bring them back here after signing in.
            $request->session()->put('url.intended', $request->fullUrl());
        }

        return view('invitations.show', [
            'invitation' => $invitation,
            'token' => $token,
            'user' => $user,
            'emailMatches' => $user && mb_strtolower($user->email) === $invitation->email,
            'hasAccount' => User::whereRaw('lower(email) = ?', [$invitation->email])->exists(),
        ]);
    }

    public function accept(Request $request, string $token): RedirectResponse
    {
        $invitation = $this->find($token);

        try {
            $organisation = $this->invitations->accept($invitation, $request->user());
        } catch (InvalidArgumentException $e) {
            return redirect()->route('dashboard')->with('error', $e->getMessage());
        }

        $this->current->switch($request->user(), $organisation);

        return redirect()->route('dashboard')->with('status', "Welcome to {$organisation->name}.");
    }

    public function register(Request $request, string $token): RedirectResponse
    {
        $invitation = $this->find($token);
        abort_if(User::whereRaw('lower(email) = ?', [$invitation->email])->exists(), 404);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'password' => $this->passwordRules(),
            'terms_version' => ['nullable', 'string', 'max:20'],
        ]);

        $user = $this->invitations->registerAndAccept($invitation, [
            'name' => $data['name'],
            'password' => $data['password'],
            'password_confirmation' => $request->input('password_confirmation'),
            'terms_version' => $data['terms_version'] ?? null,
        ]);

        Auth::login($user);
        $request->session()->regenerate();
        $this->current->switch($user, $invitation->organisation);

        return redirect()->route('dashboard')->with('status', "Welcome to {$invitation->organisation->name}.");
    }

    private function find(string $token): OrganisationInvitation
    {
        $invitation = OrganisationInvitation::findPendingByToken($token);
        // Expired, withdrawn, used and made-up links look the same, so a link never reveals whether an invitation existed.
        abort_unless($invitation, response()->view('invitations.invalid', [], 404));

        return $invitation;
    }
}
