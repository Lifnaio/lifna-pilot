<?php

namespace App\Services\Hosting;

use App\Models\HostingConnection;
use App\Models\Organisation;
use App\Models\ProjectRepository;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Validation\ValidationException;

class HostingConnectionService
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function save(Organisation $organisation, User $actor, HostingProvider $provider, #[\SensitiveParameter] string $credential): HostingConnection
    {
        try {
            $provider->verify($credential);
        } catch (CredentialRejected) {
            throw ValidationException::withMessages(['credential' => $provider->name().' rejected that token. Check it was copied in full and has not been revoked.']);
        } catch (HostingUnavailable) {
            throw ValidationException::withMessages(['credential' => $provider->name().' could not be reached to check the token. Please try again.']);
        }

        $connection = $organisation->hostingConnections()->updateOrCreate(
            ['provider' => $provider->key()],
            ['credential' => $credential, 'credential_hint' => substr($credential, -4), 'verified_at' => now(), 'created_by' => $actor->id],
        );

        // Only the last four characters are recorded, so the audit trail can tell tokens apart without holding one.
        $this->audit->record($organisation, $actor, 'hosting.connection.saved', $connection, [
            'provider' => $provider->key(),
            'credential_hint' => $connection->credential_hint,
        ]);

        return $connection;
    }

    public function remove(HostingConnection $connection, User $actor): void
    {
        $connection->delete();

        $this->audit->record($connection->organisation, $actor, 'hosting.connection.removed', $connection, [
            'provider' => $connection->provider,
            'credential_hint' => $connection->credential_hint,
        ]);
    }

    /**
     * Links a repository to a site on its own team's connection, or unlinks it when $siteId is null.
     * The site is looked up with that connection first, so a team can only link sites its token can see.
     */
    public function link(ProjectRepository $repository, User $actor, HostingProvider $provider, ?string $siteId): void
    {
        $organisation = $repository->project->organisation;
        $before = $repository->hosting_site_id ? $repository->hosting_provider.':'.$repository->hosting_site_id : null;

        if ($siteId === null) {
            $repository->update(['hosting_provider' => null, 'hosting_site_id' => null, 'hosting_site_name' => null]);
        } else {
            $connection = $organisation->hostingConnections()->where('provider', $provider->key())->first();

            if (! $connection) {
                throw ValidationException::withMessages(['site_id' => 'Connect '.$provider->name().' in team settings first.']);
            }

            try {
                $site = $provider->isValidSiteId($siteId) ? $provider->site($connection, $siteId) : null;
            } catch (HostingUnavailable) {
                throw ValidationException::withMessages(['site_id' => $provider->name().' could not be reached to check that project. Please try again.']);
            }

            if (! $site) {
                throw ValidationException::withMessages(['site_id' => 'The team\'s '.$provider->name().' token can\'t see a project with that ID.']);
            }

            $repository->update(['hosting_provider' => $provider->key(), 'hosting_site_id' => $site->id, 'hosting_site_name' => mb_substr($site->name, 0, 200)]);
        }

        $after = $siteId === null ? null : $provider->key().':'.$repository->hosting_site_id;

        if ($before !== $after) {
            $this->audit->record($organisation, $actor, 'repository.hosting_linked', $repository, ['from' => $before, 'to' => $after]);
        }
    }
}
