<?php

namespace App\Services\Jira;

use App\Models\JiraConnection;
use App\Models\Organisation;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A team connects one Jira site; each member then links their own Atlassian account to it, so
 * searches like "assigned to me" use their identity and their Jira permissions.
 */
class JiraConnectionService
{
    public function __construct(
        private readonly JiraClient $jira,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Finishes the Atlassian sign-in. Returns the sites to choose from when a manager connects
     * a team that has no site yet and their account can see more than one.
     *
     * @return list<array{id: string, url: string, name: string}>
     */
    public function complete(Organisation $organisation, User $user, string $code): array
    {
        $canSetSite = $user->can('manageIntegrations', $organisation);

        if (! $organisation->hasJiraSite() && ! $canSetSite) {
            throw new InvalidArgumentException('Ask an owner or admin to connect your team\'s Jira site first.');
        }

        $tokens = $this->jira->exchangeCode($code);
        $sites = $this->jira->sites($tokens['access_token']);

        if ($sites === []) {
            throw new InvalidArgumentException('That Atlassian account cannot open any Jira site. Check you signed in with your work account.');
        }

        if ($organisation->hasJiraSite() && ! collect($sites)->contains('id', $organisation->jira_cloud_id)) {
            throw new InvalidArgumentException("That Atlassian account cannot open {$organisation->jira_site_name}. Sign in with the account you use there.");
        }

        DB::transaction(function () use ($organisation, $user, $tokens) {
            $organisation->jiraConnections()->updateOrCreate(['user_id' => $user->id], [
                'access_token' => $tokens['access_token'],
                'refresh_token' => $tokens['refresh_token'],
                'expires_at' => now()->addSeconds($tokens['expires_in']),
            ]);
            $this->audit->record($organisation, $user, 'jira.account_linked');
        });

        if (! $organisation->hasJiraSite()) {
            if (count($sites) > 1) {
                return $sites;
            }

            $this->setSite($organisation, $user, $sites[0]);
        }

        return [];
    }

    /** @return list<array{id: string, url: string, name: string}> */
    public function sitesFor(JiraConnection $connection): array
    {
        return $this->jira->sites($this->jira->token($connection));
    }

    public function chooseSite(Organisation $organisation, User $actor, string $cloudId): void
    {
        $connection = $this->connectionFor($organisation, $actor) ?? throw new InvalidArgumentException('Connect your Atlassian account first.');
        // Only a site the manager's own sign-in can see, so nobody can point the team at a site by guessing its id.
        $site = collect($this->sitesFor($connection))->firstWhere('id', $cloudId) ?? throw new InvalidArgumentException('Your Atlassian account cannot open that site.');

        $this->setSite($organisation, $actor, $site);
    }

    public function disconnectSite(Organisation $organisation, User $actor): void
    {
        DB::transaction(function () use ($organisation, $actor) {
            $site = $organisation->jira_site_name;
            $organisation->jiraConnections()->delete();
            $organisation->jiraAccountMatches()->delete();
            $organisation->update(['jira_cloud_id' => null, 'jira_site_url' => null, 'jira_site_name' => null, 'jira_app_enabled_by' => null, 'jira_app_enabled_at' => null]);
            $this->audit->record($organisation, $actor, 'jira.site_disconnected', $organisation, ['site' => $site]);
        });
    }

    public function unlink(Organisation $organisation, User $user): void
    {
        if ($organisation->jiraConnections()->where('user_id', $user->id)->delete()) {
            $this->audit->record($organisation, $user, 'jira.account_unlinked');
        }
    }

    public function connectionFor(Organisation $organisation, User $user): ?JiraConnection
    {
        return $organisation->jiraConnections()->where('user_id', $user->id)->first();
    }

    /** @param  array{id: string, url: string, name: string}  $site */
    private function setSite(Organisation $organisation, User $actor, array $site): void
    {
        $organisation->update(['jira_cloud_id' => $site['id'], 'jira_site_url' => $site['url'], 'jira_site_name' => $site['name']]);
        $this->audit->record($organisation, $actor, 'jira.site_connected', $organisation, ['site' => $site['name'], 'url' => $site['url']]);
    }
}
