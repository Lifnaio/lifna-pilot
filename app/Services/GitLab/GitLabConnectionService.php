<?php

namespace App\Services\GitLab;

use App\Models\GitLabConnection;
use App\Models\Organisation;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Validation\ValidationException;

class GitLabConnectionService
{
    public function __construct(
        private readonly GitLabClient $gitlab,
        private readonly AuditLogger $audit,
    ) {}

    public function save(Organisation $organisation, User $user, string $host, #[\SensitiveParameter] string $token): GitLabConnection
    {
        if (! $this->gitlab->allowsHost($host)) {
            throw ValidationException::withMessages(['host' => 'Choose one of the GitLab sites listed.']);
        }

        try {
            $account = $this->gitlab->verify($host, $token);
        } catch (GitLabTokenRejected $e) {
            throw ValidationException::withMessages(['token' => $e->getMessage().' Check it was copied in full and has not expired or been revoked.']);
        } catch (RequestException|ConnectionException) {
            throw ValidationException::withMessages(['token' => "{$host} could not be reached to check the token. Please try again."]);
        }

        $connection = $organisation->gitlabConnections()->updateOrCreate(
            ['user_id' => $user->id, 'host' => $host],
            [
                'token' => $token,
                'token_hint' => substr($token, -4),
                'gitlab_user_id' => $account['id'],
                'gitlab_username' => $account['username'],
                'scopes' => $account['scopes'],
                'expires_at' => $account['expires_at'],
                'verified_at' => now(),
            ],
        );

        // Only the last four characters are recorded, so the audit trail can tell tokens apart without holding one.
        $this->audit->record($organisation, $user, 'gitlab.connection.saved', $connection, [
            'host' => $host,
            'gitlab_username' => $account['username'],
            'token_hint' => $connection->token_hint,
        ]);

        return $connection;
    }

    public function remove(GitLabConnection $connection, User $actor): void
    {
        $connection->delete();

        $this->audit->record($connection->organisation, $actor, 'gitlab.connection.removed', $connection, [
            'host' => $connection->host,
            'token_hint' => $connection->token_hint,
        ]);
    }

    public function connectionFor(Organisation $organisation, User $user, string $host): ?GitLabConnection
    {
        return $organisation->gitlabConnections()->where('user_id', $user->id)->where('host', $host)->first();
    }
}
