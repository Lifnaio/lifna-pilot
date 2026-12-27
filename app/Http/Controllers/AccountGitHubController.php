<?php

namespace App\Http\Controllers;

use App\Services\Accounts\GitHubAccountLinks;
use App\Services\Accounts\GitHubAccountTaken;
use App\Services\GitHub\GitHubApp;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Proves which GitHub account a person owns through the GitHub App's OAuth step (with state and PKCE),
 * keeps only the account's id and username, and drops the user token straight away.
 */
class AccountGitHubController extends Controller
{
    private const SESSION_KEY = 'github_account_link';

    public function __construct(private readonly GitHubApp $github) {}

    public function start(Request $request): RedirectResponse
    {
        abort_unless($this->github->isConfigured(), 404);

        $verifier = Str::random(64);
        $request->session()->put(self::SESSION_KEY, [
            'user_id' => $request->user()->id,
            'state' => $state = Str::random(40),
            'code_verifier' => $verifier,
            'new_task' => $request->boolean('new_task'),
        ]);

        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return redirect()->away($this->github->authorizeUrl(route('settings.account.github.callback'), $state, $challenge));
    }

    public function callback(Request $request, GitHubAccountLinks $links): RedirectResponse
    {
        $pending = $request->session()->pull(self::SESSION_KEY);
        // Someone who came from New task goes back there, whether or not it worked.
        $back = ($pending['new_task'] ?? false) ? route('tasks.new', ['connect' => 1]) : route('settings.account');

        if (! $pending
            || $pending['user_id'] !== $request->user()->id
            || ! hash_equals($pending['state'], (string) $request->query('state'))) {
            return $this->fail($back, 'That GitHub link has expired. Please try again.');
        }

        if (! $request->filled('code')) {
            return $this->fail($back, 'GitHub authorisation was cancelled.');
        }

        try {
            $token = $this->github->exchangeCode((string) $request->query('code'), route('settings.account.github.callback'), $pending['code_verifier']);
            $account = $this->github->authenticatedUser($token);
            $links->link($request->user(), $account['id'], $account['login']);
        } catch (GitHubAccountTaken) {
            return $this->fail($back, 'That GitHub account is already linked to another Pilot user.');
        } catch (RequestException|RuntimeException) {
            return $this->fail($back, 'GitHub could not be reached. Please try again.');
        }

        return redirect()->to($back)->with('status', "Linked GitHub account {$account['login']}.");
    }

    public function destroy(Request $request, GitHubAccountLinks $links): RedirectResponse
    {
        $links->unlink($request->user());

        return redirect()->route('settings.account')->with('status', 'Unlinked your GitHub account.');
    }

    private function fail(string $url, string $message): RedirectResponse
    {
        return redirect()->to($url)->with('error', $message);
    }
}
