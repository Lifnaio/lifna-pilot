<?php

namespace App\Services\Logs;

use App\Models\LogConnection;
use App\Models\Organisation;
use App\Models\ProjectRepository;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Validation\ValidationException;

class LogConnectionService
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function save(Organisation $organisation, User $actor, LogProvider $provider, string $region, #[\SensitiveParameter] string $credential): LogConnection
    {
        if (! array_key_exists($region, $provider->regions())) {
            throw ValidationException::withMessages(['region' => 'Choose the region your '.$provider->name().' account is in.']);
        }

        try {
            $provider->verify($region, $credential);
        } catch (LogCredentialRejected) {
            throw ValidationException::withMessages(['credential' => $provider->name().' rejected that token in this region. Check the region and that the token was copied in full.']);
        } catch (LogsUnavailable|LogQueryRejected) {
            throw ValidationException::withMessages(['credential' => $provider->name().' could not be reached to check the token. Please try again.']);
        }

        $connection = $organisation->logConnections()->updateOrCreate(
            ['provider' => $provider->key()],
            ['region' => $region, 'credential' => $credential, 'credential_hint' => substr($credential, -4), 'verified_at' => now(), 'created_by' => $actor->id],
        );

        // Only the last four characters are recorded, so the audit trail can tell tokens apart without holding one.
        $this->audit->record($organisation, $actor, 'logs.connection.saved', $connection, [
            'provider' => $provider->key(),
            'region' => $region,
            'credential_hint' => $connection->credential_hint,
        ]);

        return $connection;
    }

    /** Removing the token also turns log search off on every repository that used it. */
    public function remove(LogConnection $connection, User $actor): void
    {
        $organisation = $connection->organisation;

        ProjectRepository::query()
            ->whereIn('project_id', $organisation->projects()->select('id'))
            ->where('log_provider', $connection->provider)
            ->update(['log_provider' => null, 'log_scope' => null, 'log_errors' => null]);

        $connection->delete();

        $this->audit->record($organisation, $actor, 'logs.connection.removed', $connection, [
            'provider' => $connection->provider,
            'credential_hint' => $connection->credential_hint,
        ]);
    }

    /**
     * Turns log search on for a repository, or off when $scope is null. Both filters are tried with
     * the team's own token first, so a mistyped query is caught here rather than in the agent's reply.
     */
    public function link(ProjectRepository $repository, User $actor, LogProvider $provider, ?string $scope, ?string $errors): void
    {
        $organisation = $repository->project->organisation;
        $before = $repository->only(['log_provider', 'log_scope', 'log_errors']);

        if ($scope === null) {
            $repository->update(['log_provider' => null, 'log_scope' => null, 'log_errors' => null]);
        } else {
            $connection = $organisation->logConnections()->where('provider', $provider->key())->first();

            if (! $connection) {
                throw ValidationException::withMessages(['log_scope' => 'Connect '.$provider->name().' in Logs settings first.']);
            }

            $errors ??= LogSearch::DEFAULT_ERRORS;

            try {
                $provider->search($connection, $scope, $errors, null, 1, 1);
            } catch (LogQueryRejected) {
                throw ValidationException::withMessages(['log_scope' => $provider->name().' could not run these filters. Check the query syntax and field names.']);
            } catch (LogCredentialRejected) {
                throw ValidationException::withMessages(['log_scope' => $provider->name().' no longer accepts the team\'s token. Replace it in Logs settings.']);
            } catch (LogsUnavailable) {
                throw ValidationException::withMessages(['log_scope' => $provider->name().' could not be reached to check the filters. Please try again.']);
            }

            $repository->update(['log_provider' => $provider->key(), 'log_scope' => $scope, 'log_errors' => $errors]);
        }

        $after = $repository->only(['log_provider', 'log_scope', 'log_errors']);

        if ($before !== $after) {
            $this->audit->record($organisation, $actor, 'repository.log_search_updated', $repository, [
                'provider' => $after['log_provider'] ?? $before['log_provider'],
                'enabled' => $after['log_provider'] !== null,
                'scope' => $after['log_scope'],
                'errors' => $after['log_errors'],
            ]);
        }
    }
}
