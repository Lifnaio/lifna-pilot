<?php

namespace App\Http\Controllers;

use App\Services\Accounts\AccountAudit;
use App\Services\Accounts\DevixarLinks;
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
            'githubAvailable' => $github->isConfigured(),
        ]);
    }

    public function updateEmails(Request $request): RedirectResponse
    {
        $request->user()->update(['email_when_needed' => $request->boolean('email_when_needed')]);

        return back()->with('status', $request->boolean('email_when_needed') ? 'Pilot will email you when a task needs you.' : 'Pilot won\'t email you about tasks.');
    }

    public function updateEditor(Request $request, DevixarLinks $links, AccountAudit $audit): RedirectResponse
    {
        $validated = $request->validate([
            'devixar_folder' => ['nullable', 'string', 'max:500', function (string $attribute, mixed $value, \Closure $fail) use ($links) {
                if (! $links->isValidFolder(trim((string) $value))) {
                    $fail('Enter the full path to a folder on your computer, such as /home/you/Sites or C:\\Users\\you\\Sites.');
                }
            }],
        ]);

        // A trailing slash is dropped, except where it is the whole root, such as / or C:\.
        $folder = preg_replace('#(?<=[^/\\\\:])[/\\\\]+$#', '', trim((string) ($validated['devixar_folder'] ?? ''))) ?: null;
        $request->user()->update(['devixar_folder' => $folder]);
        // Only whether it's on: the folder can hold a person's name, and audit trails are seen by the whole team's admins.
        $audit->record($request->user(), 'account.devixar_updated', ['enabled' => $folder !== null]);

        return back()->with('status', $folder ? 'Tasks will show Open in Devixar.' : 'Open in Devixar is off.');
    }
}
