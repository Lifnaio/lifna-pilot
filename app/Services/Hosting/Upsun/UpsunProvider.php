<?php

namespace App\Services\Hosting\Upsun;

use App\Models\HostingConnection;
use App\Services\Hosting\CredentialRejected;
use App\Services\Hosting\HostingDeployment;
use App\Services\Hosting\HostingEnvironment;
use App\Services\Hosting\HostingProvider;
use App\Services\Hosting\HostingSite;
use App\Services\Hosting\HostingUnavailable;
use App\Services\Hosting\ProvidesDeployments;
use App\Services\Hosting\ProvidesPreviews;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Upsun's REST API. Pilot exchanges the team's API token for a 15-minute access token and only ever
 * sends GET requests with it. Upsun tokens carry their user's roles, so docs/upsun.md asks teams to
 * create the token as a machine user with the Viewer role only.
 */
class UpsunProvider implements HostingProvider, ProvidesDeployments, ProvidesPreviews
{
    // Pinned, not configurable, so a changed setting can't send a team's token to another host.
    public const AUTH_URL = 'https://auth.upsun.com/oauth2/token';

    public const API_URL = 'https://api.upsun.com';

    /** @var array<string, string> access tokens for this request, by a hash of the API token */
    private array $accessTokens = [];

    public function key(): string
    {
        return 'upsun';
    }

    public function name(): string
    {
        return 'Upsun';
    }

    public function isValidSiteId(string $siteId): bool
    {
        return preg_match('/^[a-z0-9]{8,32}$/', $siteId) === 1;
    }

    public function verify(#[\SensitiveParameter] string $credential): void
    {
        $this->accessToken($credential);
    }

    public function site(HostingConnection $connection, string $siteId): ?HostingSite
    {
        if (! $this->isValidSiteId($siteId)) {
            return null;
        }

        $project = $this->get($connection, '/projects/'.$siteId);

        return $project === null ? null : new HostingSite($siteId, (string) ($project['title'] ?? '') ?: $siteId);
    }

    public function preview(HostingConnection $connection, string $siteId, ?string $branch, ?int $pullRequest): ?HostingEnvironment
    {
        if (! $this->isValidSiteId($siteId) || ($branch === null && $pullRequest === null)) {
            return null;
        }

        $environments = collect($this->get($connection, '/projects/'.$siteId.'/environments') ?? [])
            ->filter(fn ($environment) => is_array($environment) && ($environment['status'] ?? '') !== 'deleting');

        // Upsun's GitHub integration names pull request environments pr-<number>; branch environments take the branch name.
        $match = ($pullRequest ? $environments->first(fn (array $e) => ($e['name'] ?? null) === 'pr-'.$pullRequest) : null)
            ?? ($branch ? $environments->first(fn (array $e) => ($e['name'] ?? null) === $branch) : null);

        return $match ? $this->environment($match) : null;
    }

    // Activity types that build or deploy code, so backups, variable changes and the like are left out.
    private const DEPLOY_TYPES = [
        'environment.push', 'environment.redeploy', 'environment.branch', 'environment.activate', 'environment.merge',
        'environment.synchronize', 'environment.maintenance.redeploy', 'environment.deploy',
    ];

    public function deployments(HostingConnection $connection, string $siteId, HostingEnvironment $environment, int $limit = 5): array
    {
        if (! $this->isValidSiteId($siteId)) {
            return [];
        }

        // Environment ids are branch names, which can contain slashes, so they are encoded as one path segment.
        $activities = $this->get($connection, '/projects/'.$siteId.'/environments/'.rawurlencode($environment->id).'/activities') ?? [];

        return collect($activities)
            ->filter(fn ($activity) => is_array($activity) && in_array($activity['type'] ?? null, self::DEPLOY_TYPES, true))
            ->sortByDesc(fn (array $activity) => (string) ($activity['created_at'] ?? ''))
            ->take($limit)
            ->map(function (array $activity) {
                [$log, $cut] = HostingDeployment::tail(is_string($activity['log'] ?? null) ? $activity['log'] : null);

                return new HostingDeployment(
                    id: (string) ($activity['id'] ?? ''),
                    // text is Upsun's plain-text summary; description holds the same with markup.
                    summary: mb_substr(trim((string) ($activity['text'] ?? strip_tags((string) ($activity['description'] ?? '')))), 0, 300) ?: (string) $activity['type'],
                    state: match (true) {
                        ($activity['state'] ?? null) === 'cancelled' => HostingDeployment::STATE_CANCELLED,
                        ($activity['state'] ?? null) === 'in_progress' => HostingDeployment::STATE_RUNNING,
                        ($activity['state'] ?? null) !== 'complete' => HostingDeployment::STATE_PENDING,
                        ($activity['result'] ?? null) === 'success' => HostingDeployment::STATE_SUCCEEDED,
                        default => HostingDeployment::STATE_FAILED,
                    },
                    startedAt: ! empty($activity['started_at'] ?? $activity['created_at'] ?? null) ? CarbonImmutable::parse($activity['started_at'] ?? $activity['created_at']) : null,
                    completedAt: ! empty($activity['completed_at']) ? CarbonImmutable::parse($activity['completed_at']) : null,
                    log: $log,
                    logTruncated: $cut,
                );
            })
            ->values()
            ->all();
    }

    /** @param  array<string, mixed>  $environment */
    private function environment(array $environment): HostingEnvironment
    {
        $deployment = is_array($environment['deployment_state'] ?? null) ? $environment['deployment_state'] : [];
        $access = is_array($environment['http_access'] ?? null) ? $environment['http_access'] : [];

        return new HostingEnvironment(
            id: (string) ($environment['id'] ?? $environment['name']),
            name: (string) $environment['name'],
            status: match ($environment['status'] ?? null) {
                'active' => HostingEnvironment::STATUS_ACTIVE,
                // Upsun marks an environment dirty while an activity, such as a deploy, is running on it.
                'dirty' => HostingEnvironment::STATUS_BUILDING,
                'paused' => HostingEnvironment::STATUS_PAUSED,
                default => HostingEnvironment::STATUS_INACTIVE,
            },
            url: $this->publicUrl($environment),
            // basic_auth holds usernames and passwords: only whether there are any is kept.
            passwordProtected: ! empty($access['is_enabled']) && ! empty($access['basic_auth']),
            lastDeploySucceeded: isset($deployment['last_deployment_successful']) ? (bool) $deployment['last_deployment_successful'] : null,
            lastDeployAt: ! empty($deployment['last_deployment_at']) ? CarbonImmutable::parse($deployment['last_deployment_at']) : null,
        );
    }

    /**
     * The address people open. It comes from Upsun's response, so it is only used as an https link.
     *
     * @param  array<string, mixed>  $environment
     */
    private function publicUrl(array $environment): ?string
    {
        $url = $environment['_links']['public-url']['href'] ?? null;

        if (! is_string($url) && is_string($environment['default_domain'] ?? null) && $environment['default_domain'] !== '') {
            $url = 'https://'.$environment['default_domain'].'/';
        }

        return is_string($url) && str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL) ? $url : null;
    }

    /**
     * @return array<mixed>|null null when Upsun says the thing doesn't exist or this token can't see it
     *
     * @throws HostingUnavailable
     */
    private function get(HostingConnection $connection, string $path): ?array
    {
        try {
            $response = $this->api($this->accessToken($connection->credential))->get($path);
        } catch (ConnectionException) {
            throw new HostingUnavailable('Upsun could not be reached.');
        } catch (CredentialRejected) {
            throw new HostingUnavailable('Upsun no longer accepts this team\'s API token.');
        }

        if (in_array($response->status(), [403, 404], true)) {
            return null;
        }

        if ($response->failed()) {
            throw new HostingUnavailable('Upsun returned an error ('.$response->status().').');
        }

        return (array) $response->json();
    }

    private function api(string $accessToken): PendingRequest
    {
        return Http::baseUrl(self::API_URL)->withToken($accessToken)->acceptJson()->timeout(10);
    }

    private function accessToken(#[\SensitiveParameter] string $apiToken): string
    {
        $key = hash('sha256', $apiToken);

        if (isset($this->accessTokens[$key])) {
            return $this->accessTokens[$key];
        }

        try {
            // The client id is Upsun's documented public one for API token exchange.
            $response = Http::asForm()->withBasicAuth('platform-api-user', '')->acceptJson()->timeout(10)
                ->post(self::AUTH_URL, ['grant_type' => 'api_token', 'api_token' => $apiToken]);
        } catch (ConnectionException) {
            throw new HostingUnavailable('Upsun could not be reached.');
        }

        if (in_array($response->status(), [400, 401, 403], true)) {
            throw new CredentialRejected('Upsun rejected the API token.');
        }

        $token = $response->successful() ? $response->json('access_token') : null;

        if (! is_string($token) || $token === '') {
            throw new HostingUnavailable('Upsun returned an error ('.$response->status().').');
        }

        return $this->accessTokens[$key] = $token;
    }
}
