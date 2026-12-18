<?php

namespace App\Http\Controllers;

use App\Http\Middleware\EnsureNotBlocked;
use App\Models\User;
use App\Services\Accounts\AccountAudit;
use App\Services\GitHub\GitHubApp;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Signs in a person whose Pilot account they already linked to GitHub. Accounts are matched only by
 * GitHub's numeric id, never by email, so a GitHub account that merely shares an address can't take one over.
 * It never creates accounts: sign-up and invitations keep their own rules.
 */
class GitHubSignInController extends Controller
{
    private const SESSION_KEY = 'github_sign_in';

    public function __construct(private readonly GitHubApp $github) {}

    public static function enabled(): bool
    {
        return config('pilot.github_sign_in') && app(GitHubApp::class)->isConfigured();
    }

    public function start(Request $request): RedirectResponse
    {
        abort_unless(self::enabled(), 404);

        $verifier = Str::random(64);
        $request->session()->put(self::SESSION_KEY, ['state' => $state = Str::random(40), 'code_verifier' => $verifier]);

        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return redirect()->away($this->github->authorizeUrl(route('login.github.callback'), $state, $challenge));
    }

    public function callback(Request $request, AccountAudit $audit): RedirectResponse
    {
        abort_unless(self::enabled(), 404);

        $pending = $request->session()->pull(self::SESSION_KEY);

        if (! $pending || ! hash_equals($pending['state'], (string) $request->query('state'))) {
            return $this->fail('That GitHub sign-in has expired. Please try again.');
        }

        if (! $request->filled('code')) {
            return $this->fail('GitHub sign-in was cancelled.');
        }

        try {
            $token = $this->github->exchangeCode((string) $request->query('code'), route('login.github.callback'), $pending['code_verifier']);
            $account = $this->github->authenticatedUser($token);
        } catch (RequestException|RuntimeException) {
            return $this->fail('GitHub could not be reached. Please try again.');
        }

        $user = User::where('github_user_id', $account['id'])->first();

        if (! $user) {
            return $this->fail('No Pilot account is linked to that GitHub account. Sign in with your email and password, then link GitHub under Your account.');
        }

        if ($user->isBlocked()) {
            return $this->fail(EnsureNotBlocked::MESSAGE);
        }

        // GitHub stands in for the password only: two-factor authentication still asks for its code (A14).
        if ($user->hasEnabledTwoFactorAuthentication()) {
            $request->session()->regenerate();
            $request->session()->put(['login.id' => $user->getKey(), 'login.remember' => false]);
            $audit->record($user, 'account.signed_in_with_github', ['github_login' => $account['login'], 'two_factor_pending' => true]);

            return redirect()->route('two-factor.login');
        }

        Auth::login($user);
        $request->session()->regenerate();
        $audit->record($user, 'account.signed_in_with_github', ['github_login' => $account['login']]);

        return redirect()->intended(config('fortify.home'));
    }

    private function fail(string $message): RedirectResponse
    {
        return redirect()->route('login')->withErrors(['github' => $message]);
    }
}
