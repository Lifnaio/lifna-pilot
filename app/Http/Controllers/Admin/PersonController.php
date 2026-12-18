<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Accounts\AccountEraser;
use App\Services\Admin\PeopleAdmin;
use App\Services\Admin\PlatformOverview;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PersonController extends Controller
{
    public function show(User $user, PlatformOverview $platform, AccountEraser $eraser): View
    {
        return view('admin.person', [
            'person' => $user,
            'teams' => $platform->teamsOf($user),
            'blockingTeams' => $user->isErased() ? collect() : $eraser->blockingTeams($user),
        ]);
    }

    public function sendPasswordReset(Request $request, User $user, PeopleAdmin $people): RedirectResponse
    {
        $people->sendPasswordReset($request->user(), $user);

        return $this->back($user, "Sent a password reset link to {$user->email}.");
    }

    public function unlinkGitHub(Request $request, User $user, PeopleAdmin $people): RedirectResponse
    {
        $people->unlinkGitHub($request->user(), $user);

        return $this->back($user, 'Unlinked their GitHub account.');
    }

    public function resetTwoFactor(Request $request, User $user, PeopleAdmin $people): RedirectResponse
    {
        $people->resetTwoFactor($request->user(), $user);

        return $this->back($user, 'Turned off their two-factor authentication. They can sign in with their password and set it up again.');
    }

    public function block(Request $request, User $user, PeopleAdmin $people): RedirectResponse
    {
        $people->block($request->user(), $user);

        return $this->back($user, "Blocked {$user->name}. They have been signed out everywhere.");
    }

    public function unblock(Request $request, User $user, PeopleAdmin $people): RedirectResponse
    {
        $people->unblock($request->user(), $user);

        return $this->back($user, "Unblocked {$user->name}.");
    }

    public function sendDataExport(Request $request, User $user, PeopleAdmin $people): RedirectResponse
    {
        $people->sendDataExport($request->user(), $user);

        return $this->back($user, "Emailed {$user->name} a copy of their data.");
    }

    public function erase(Request $request, User $user, PeopleAdmin $people): RedirectResponse
    {
        $people->erase($request->user(), $user, $request->string('confirm_email')->toString());

        return $this->back($user, 'Erased the account. Their name, email and sign-in details are gone.');
    }

    private function back(User $user, string $status): RedirectResponse
    {
        return redirect()->route('admin.users.show', $user)->with('status', $status);
    }
}
