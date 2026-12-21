<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\CurrentOrganisation;
use App\Services\GitHub\GitHubApp;
use App\Services\GitLab\GitLabClient;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class AccountController extends Controller
{
    public function show(Request $request, GitHubApp $github, GitLabClient $gitlab, CurrentOrganisation $current): View
    {
        $organisation = $current->for($request->user());
        $connections = $organisation ? $organisation->gitlabConnections()->where('user_id', $request->user()->id)->get()->keyBy('host') : collect();

        return view('settings.account', [
            'team' => $organisation,
            // A token belongs to one team, so this lists the hosts for the team being worked in.
            'gitlabSites' => $organisation ? collect($gitlab->hosts())->map(fn (string $host) => ['host' => $host, 'connection' => $connections->get($host)])->all() : [],
            'user' => $request->user(),
            'requiredBy' => $request->user()->teamRequiringTwoFactor(),
            'githubAvailable' => $github->isConfigured(),
        ]);
    }

    public function security(Request $request): View
    {
        return view('settings.security', ['user' => $request->user(), 'requiredBy' => $request->user()->teamRequiringTwoFactor()]);
    }

    public function notifications(Request $request): View
    {
        return view('settings.notifications', ['user' => $request->user()]);
    }

    public function updateEmails(Request $request): RedirectResponse
    {
        $choices = collect(User::EMAIL_PREFERENCES)->mapWithKeys(fn (string $field) => [$field => $request->boolean($field)]);
        $request->user()->update($choices->all());

        return back()->with('status', $choices->contains(true) ? 'Email settings saved.' : 'Pilot won\'t email you about tasks.');
    }
}
