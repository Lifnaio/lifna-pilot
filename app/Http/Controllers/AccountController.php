<?php

namespace App\Http\Controllers;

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

    public function updateEmails(Request $request): RedirectResponse
    {
        $request->user()->update(['email_when_needed' => $request->boolean('email_when_needed')]);

        return back()->with('status', $request->boolean('email_when_needed') ? 'Pilot will email you when a task needs you.' : 'Pilot won\'t email you about tasks.');
    }
}
