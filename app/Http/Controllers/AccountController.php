<?php

namespace App\Http\Controllers;

use App\Services\GitHub\GitHubApp;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class AccountController extends Controller
{
    public function show(Request $request, GitHubApp $github): View
    {
        return view('settings.account', [
            'user' => $request->user(),
            'requiredBy' => $request->user()->organisations()->where('personal', false)->whereNotNull('two_factor_required_at')->orderBy('name')->first(),
            'githubAvailable' => $github->isConfigured(),
        ]);
    }

    public function updateEmails(Request $request): RedirectResponse
    {
        $request->user()->update(['email_when_needed' => $request->boolean('email_when_needed')]);

        return back()->with('status', $request->boolean('email_when_needed') ? 'Pilot will email you when a task needs you.' : 'Pilot won\'t email you about tasks.');
    }
}
