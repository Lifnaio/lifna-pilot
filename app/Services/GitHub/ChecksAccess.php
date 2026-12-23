<?php

namespace App\Services\GitHub;

use App\Models\GitHubInstallation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Says why Pilot can't read an account's checks and who can put it right. GitHub is asked when a read is refused, and
 * the page shows the last answer, so opening a task never waits on another request.
 */
class ChecksAccess
{
    public function __construct(private readonly GitHubApp $github) {}

    /** Asks GitHub which permission is missing. Called each time checks are refused, so the answer follows a half-made fix. */
    public function look(GitHubInstallation $installation): void
    {
        try {
            Cache::put($this->key($installation), $this->github->checksAccess((int) $installation->installation_id), now()->addDay());
        } catch (Throwable $e) {
            Log::info('Could not read the GitHub App\'s permissions', ['installation_id' => $installation->installation_id, 'error' => $e->getMessage()]);
        }
    }

    /** @return array{text: string, action: string, url: ?string} */
    public function explain(GitHubInstallation $installation): array
    {
        $access = Cache::get($this->key($installation), ['missing' => null, 'url' => null]);
        $account = $installation->account_login;
        $owner = $installation->account_type === 'Organization' ? "An owner of {$account}" : $account;

        return [
            'text' => match ($access['missing']) {
                'app' => "Pilot's GitHub App doesn't ask for access to checks. Whoever runs Pilot needs to set Checks to read-only in the App's permissions. {$owner} then needs to accept the change.",
                'installation' => "{$account} hasn't given Pilot access to checks yet. {$owner} needs to accept the GitHub App's new permissions.",
                default => "GitHub refused to let Pilot read the checks on {$account}. Make sure Pilot's GitHub App has read-only access to Checks there.",
            }.' Until then, look at the checks on GitHub before merging.',
            'action' => $access['missing'] === 'app' ? 'Open App permissions' : 'Open on GitHub',
            'url' => $access['url'],
        ];
    }

    private function key(GitHubInstallation $installation): string
    {
        return "pilot:github-checks-access:{$installation->id}";
    }
}
