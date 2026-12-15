<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Admin\PeopleAdmin;
use App\Services\Admin\PlatformOverview;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PersonController extends Controller
{
    public function show(User $user, PlatformOverview $platform): View
    {
        return view('admin.person', ['person' => $user, 'teams' => $platform->teamsOf($user)]);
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

    private function back(User $user, string $status): RedirectResponse
    {
        return redirect()->route('admin.users.show', $user)->with('status', $status);
    }
}
