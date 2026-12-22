<?php

namespace App\Services\Hosting\Lifna;

use App\Models\HostingConnection;
use App\Services\Hosting\CredentialRejected;
use App\Services\Hosting\HostingDeployment;
use App\Services\Hosting\HostingEnvironment;
use App\Services\Hosting\HostingProvider;
use App\Services\Hosting\HostingSite;
use App\Services\Hosting\ProvidesDeployments;
use App\Services\Hosting\ProvidesPreviews;
use Carbon\CarbonImmutable;

/**
 * Lifna, the open-source Drupal hosting platform, or any installation of it. A team admin signs in
 * to Lifna and picks one of their Lifna teams (or their own sites); Pilot then sees that team's
 * sites through Lifna's read-only MCP tools. Pilot never asks for write scopes.
 */
class LifnaProvider implements HostingProvider, ProvidesDeployments, ProvidesPreviews
{
    public function __construct(private readonly LifnaClient $client) {}

    public function key(): string
    {
        return 'lifna';
    }

    public function name(): string
    {
        return 'Lifna Cloud';
    }

    /** Lifna site slugs. */
    public function isValidSiteId(string $siteId): bool
    {
        return preg_match('/^[a-z0-9](?:[a-z0-9-]{0,62})$/', $siteId) === 1;
    }

    /** Lifna is connected by signing in, not with a pasted token. */
    public function verify(#[\SensitiveParameter] string $credential): void
    {
        throw new CredentialRejected('Connect Lifna Cloud with the Connect button.');
    }

    public function site(HostingConnection $connection, string $siteId): ?HostingSite
    {
        $site = $this->isValidSiteId($siteId) ? $this->client->call($connection, 'get_site', ['site' => $siteId]) : null;

        return is_array($site['site'] ?? null) ? new HostingSite($siteId, (string) ($site['site']['name'] ?? '') ?: $siteId) : null;
    }

    public function preview(HostingConnection $connection, string $siteId, ?string $branch, ?int $pullRequest): ?HostingEnvironment
    {
        // Lifna builds preview environments per branch, so a pull request is found by its branch.
        if ($branch === null || ! $this->isValidSiteId($siteId)) {
            return null;
        }

        $environments = $this->client->call($connection, 'get_site', ['site' => $siteId])['site']['environments'] ?? [];
        $match = collect(is_array($environments) ? $environments : [])
            ->first(fn ($environment) => is_array($environment) && ($environment['branch'] ?? null) === $branch && ($environment['status'] ?? null) !== 'deleting');

        return $match ? $this->environment($match, LifnaCredential::fromConnection($connection)->baseUrl.'/sites/'.$siteId) : null;
    }

    public function deployments(HostingConnection $connection, string $siteId, HostingEnvironment $environment, int $limit = 5): array
    {
        if (! $this->isValidSiteId($siteId)) {
            return [];
        }

        $deployments = $this->client->call($connection, 'list_deployments', ['site' => $siteId, 'environment' => $environment->id, 'limit' => $limit])['deployments'] ?? [];

        return collect(is_array($deployments) ? $deployments : [])
            ->filter(fn ($deployment) => is_array($deployment) && isset($deployment['id']))
            ->values()
            ->map(function (array $deployment, int $index) use ($connection, $siteId) {
                $state = match ($deployment['status'] ?? null) {
                    'success' => HostingDeployment::STATE_SUCCEEDED,
                    'failed' => HostingDeployment::STATE_FAILED,
                    'cancelled', 'skipped' => HostingDeployment::STATE_CANCELLED,
                    'running' => HostingDeployment::STATE_RUNNING,
                    default => HostingDeployment::STATE_PENDING,
                };

                // Only the newest deploy's log is fetched: it is the one people open, and each log is a separate call.
                $log = null;
                if ($index === 0) {
                    $log = $this->client->call($connection, 'get_deployment_log', ['site' => $siteId, 'deployment_id' => (int) $deployment['id']])['log'] ?? null;
                }
                [$log, $cut] = HostingDeployment::tail(is_string($log) ? $log : null);

                return new HostingDeployment(
                    id: (string) $deployment['id'],
                    summary: mb_substr(trim((string) ($deployment['commit_message'] ?? '')) ?: 'Deploy of '.($deployment['branch'] ?? 'unknown branch'), 0, 300),
                    state: $state,
                    startedAt: ! empty($deployment['started_at']) ? CarbonImmutable::parse($deployment['started_at']) : null,
                    completedAt: ! empty($deployment['finished_at']) ? CarbonImmutable::parse($deployment['finished_at']) : null,
                    log: $log,
                    logTruncated: $cut,
                );
            })
            ->all();
    }

    /** @param  array<string, mixed>  $environment */
    private function environment(array $environment, ?string $siteConsoleUrl = null): HostingEnvironment
    {
        $latest = is_array($environment['latest_deployment'] ?? null) ? $environment['latest_deployment'] : null;
        $url = $environment['url'] ?? null;

        return new HostingEnvironment(
            id: (string) $environment['slug'],
            name: (string) ($environment['name'] ?? $environment['slug']),
            status: match ($environment['status'] ?? null) {
                'active' => HostingEnvironment::STATUS_ACTIVE,
                'provisioning', 'deploying', 'building', 'syncing' => HostingEnvironment::STATUS_BUILDING,
                'paused', 'sleeping', 'stopped' => HostingEnvironment::STATUS_PAUSED,
                default => HostingEnvironment::STATUS_INACTIVE,
            },
            // From Lifna's response, so only used as an https link.
            url: is_string($url) && str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL) ? $url : null,
            lastDeploySucceeded: $latest ? match ($latest['status'] ?? null) {
                'success' => true,
                'failed' => false,
                default => null,
            } : null,
            lastDeployAt: ! empty($latest['finished_at'] ?? $latest['started_at'] ?? null) ? CarbonImmutable::parse($latest['finished_at'] ?? $latest['started_at']) : null,
            // Lifna's environment page lists its deploys and their logs.
            consoleUrl: $siteConsoleUrl ? $siteConsoleUrl.'/environments/'.rawurlencode((string) $environment['slug']) : null,
        );
    }
}
