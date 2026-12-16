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
     * Saves the filters that pick a repository's logs, or removes them when $scope is null. Log search
     * itself is off on every task until someone turns it on there. Both filters are tried with
     * the team's own token first, so a mistyped query is caught here rather than in the agent's reply.
     */
    /** @return string|null a warning when the filters work but match nothing recently */
    public function link(ProjectRepository $repository, User $actor, LogProvider $provider, ?string $scope, ?string $errors): ?string
    {
        $organisation = $repository->project->organisation;
        $before = $repository->only(['log_provider', 'log_scope', 'log_errors']);
        $warning = null;

        if ($scope === null) {
            $repository->update(['log_provider' => null, 'log_scope' => null, 'log_errors' => null]);
        } else {
            $connection = $organisation->logConnections()->where('provider', $provider->key())->first();

            if (! $connection) {
                throw ValidationException::withMessages(['log_scope' => 'Connect '.$provider->name().' in Logs settings first.']);
            }

            $errors ??= LogSearch::DEFAULT_ERRORS;

            // Each filter is tried on its own first, so a refusal points at the field that caused it.
            $siteLogs = $this->check($provider, $connection, $scope, null, 'log_scope');
            $siteErrors = $this->check($provider, $connection, $scope, $errors, 'log_errors');

            $warning = match (true) {
                $siteLogs === 0 => 'No logs in the last 48 hours match "Which logs belong to this site". Check the field name and value, for example type:my-site.',
                $siteErrors === 0 => 'This site has logs, but none in the last 48 hours match "What counts as an error". If your logs mark errors with another field, change that filter.',
                default => null,
            };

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

        return $warning;
    }

    /**
     * How many recent entries match, or a validation error on $field saying why the service refused.
     *
     * @throws ValidationException
     */
    private function check(LogProvider $provider, LogConnection $connection, string $scope, ?string $errors, string $field): int
    {
        try {
            return count($provider->search($connection, $scope, $errors, null, 48, 1));
        } catch (LogQueryRejected $e) {
            $which = $field === 'log_scope' ? '"Which logs belong to this site"' : '"What counts as an error"';
            $why = $e->getMessage() !== '' ? ' It said: '.$e->getMessage() : '';
            // Logz.io often gives no more than "Bad Request", so say what usually causes it.
            $why .= ' Check the brackets and quotes, and that each field name is one your logs use.';

            throw ValidationException::withMessages([$field => $provider->name().' could not run '.$which.'.'.$why]);
        } catch (LogCredentialRejected) {
            throw ValidationException::withMessages([$field => $provider->name().' no longer accepts the team\'s token. Replace it in Logs settings.']);
        } catch (LogsUnavailable) {
            throw ValidationException::withMessages([$field => $provider->name().' could not be reached to check the filters. Please try again.']);
        }
    }
}
