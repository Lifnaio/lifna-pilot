<?php

namespace App\Http\Controllers;

use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Services\Accounts\GitHubAccountLinks;
use App\Services\Accounts\GitHubAccountTaken;
use App\Services\CurrentOrganisation;
use App\Services\GitHub\GitHubApp;
use App\Services\GitHub\GitHubConnectionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Install the App on GitHub, then prove via OAuth that the signed-in GitHub user
 * administers the installation before attaching it to the current organisation.
 */
class GitHubConnectionController extends Controller
{
    private const SESSION_KEY = 'github_connect';

    public function __construct(private readonly GitHubApp $github, private readonly GitHubAccountLinks $links) {}

    public function start(Request $request, CurrentOrganisation $current): RedirectResponse
    {
        abort_unless($this->github->isConfigured(), 404);
        $organisation = $current->for($request->user());
        abort_unless($organisation, 404);
        $this->authorize('manageIntegrations', $organisation);

        $project = $request->integer('project')
            ? $organisation->projects()->find($request->integer('project'))
            : null;

        $request->session()->put(self::SESSION_KEY, [
            'organisation_id' => $organisation->id,
            'project_id' => $project?->id,
            'install_state' => $state = Str::random(40),
        ]);

        return redirect()->away($this->github->installUrl($state));
    }

    public function setup(Request $request): RedirectResponse
    {
        $pending = $request->session()->get(self::SESSION_KEY);

        if (! $pending) {
            return $this->fail('Start connecting GitHub from Pilot, then try again.');
        }

        // GitHub echoes our state back; reject a mismatch but tolerate its absence, since the OAuth step below is the real check.
        if ($request->filled('state') && ! hash_equals($pending['install_state'], (string) $request->query('state'))) {
            return $this->fail('That GitHub link has expired. Please try again.');
        }

        if ($request->query('setup_action') === 'request') {
            $request->session()->forget(self::SESSION_KEY);

            return $this->fail('Your request to install the GitHub App was sent to an owner of that GitHub organisation. Connect again once they approve it.');
        }

        $installationId = filter_var($request->query('installation_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($installationId === false) {
            return $this->fail('GitHub did not say which installation to connect.');
        }

        $verifier = Str::random(64);
        $request->session()->put(self::SESSION_KEY, [
            ...$pending,
            'installation_id' => $installationId,
            'oauth_state' => $state = Str::random(40),
            'code_verifier' => $verifier,
        ]);

        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return redirect()->away($this->github->authorizeUrl(route('github.callback'), $state, $challenge));
    }

    public function callback(Request $request, GitHubConnectionService $connections): RedirectResponse
    {
        $pending = $request->session()->pull(self::SESSION_KEY);

        if (! $pending || ! isset($pending['oauth_state']) || ! hash_equals($pending['oauth_state'], (string) $request->query('state'))) {
            return $this->fail('That GitHub link has expired. Please try again.');
        }

        if (! $request->filled('code')) {
            return $this->fail('GitHub authorisation was cancelled.');
        }

        $organisation = Organisation::find($pending['organisation_id']);
        abort_unless($organisation, 404);
        $this->authorize('manageIntegrations', $organisation);

        try {
            $userToken = $this->github->exchangeCode((string) $request->query('code'), route('github.callback'), $pending['code_verifier']);
            $installation = $connections->connect($organisation, $request->user(), $pending['installation_id'], $userToken);
            $linked = $this->linkAccount($request->user(), $userToken);
        } catch (AuthorizationException) {
            return $this->fail('Only an admin of that GitHub account or organisation can connect it to Pilot.');
        } catch (RequestException) {
            return $this->fail('GitHub could not be reached. Please try again.');
        }

        $project = $pending['project_id'] ? Project::find($pending['project_id']) : null;
        $message = "Connected GitHub account {$installation->account_login}.".($linked ? " Your own GitHub account, {$linked}, is linked too, so you see the repositories you add." : '');

        return $project && $project->organisation_id === $organisation->id
            ? redirect()->route('projects.repositories.create', $project)->with('status', $message)
            : redirect()->route('repositories.index')->with('status', $message);
    }

    /**
     * The person has just proved which GitHub account is theirs. A team that follows GitHub's permissions shows them
     * only what that account can read, so without this the first repository they add would be hidden from them.
     *
     * @return string|null the account linked now, or null when they already had one or it belongs to someone else
     */
    private function linkAccount(User $user, string $userToken): ?string
    {
        if ($user->hasLinkedGitHub()) {
            return null;
        }

        try {
            $account = $this->github->authenticatedUser($userToken);
            $this->links->link($user, $account['id'], $account['login']);
        } catch (GitHubAccountTaken|RequestException|ConnectionException|RuntimeException) {
            // The team is connected either way; Overview and Repositories then ask them to link an account.
            return null;
        }

        return $account['login'];
    }

    private function fail(string $message): RedirectResponse
    {
        return redirect()->route('repositories.index')->with('error', $message);
    }
}
