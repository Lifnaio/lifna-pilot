<?php

namespace App\Services\GitHub;

use App\Models\GitHubInstallation;
use App\Models\Organisation;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Auth\Access\AuthorizationException;

class GitHubConnectionService
{
    public function __construct(
        private readonly GitHubApp $github,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * The installation id arrives in a redirect anyone can forge. GitHub lists an installation to
     * anyone with read access to one of its repositories, and the installation token would then reach
     * every repository it covers, so we also require the user to administer the installation's account.
     */
    public function connect(Organisation $organisation, User $actor, int $installationId, string $userToken): GitHubInstallation
    {
        $match = collect($this->github->userInstallations($userToken))->firstWhere('id', $installationId);

        if ($match === null || ! $this->github->userAdministers($userToken, $match)) {
            throw new AuthorizationException('Your GitHub account does not administer that installation.');
        }

        $installation = $organisation->githubInstallations()->firstOrNew(['installation_id' => $installationId]);
        $isNew = ! $installation->exists;
        $installation->fill([
            'account_login' => $match['account_login'],
            'account_type' => $match['account_type'],
            'connected_by' => $installation->connected_by ?? $actor->id,
        ])->save();

        $this->audit->record($organisation, $actor, $isNew ? 'github.installation.connected' : 'github.installation.refreshed', $installation, [
            'account' => $match['account_login'],
        ]);

        return $installation;
    }
}
