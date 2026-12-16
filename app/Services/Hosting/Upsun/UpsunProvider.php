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
use App\Services\Hosting\ProvidesSiteSignals;
use App\Services\Hosting\SiteSignals;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Upsun's REST API. Pilot exchanges the team's API token for a 15-minute access token and only ever
 * sends GET requests with it. Upsun tokens carry their user's roles, so docs/upsun.md asks teams to
 * create the token as a machine user with the Viewer role only.
 */
class UpsunProvider implements HostingProvider, ProvidesDeployments, ProvidesPreviews, ProvidesSiteSignals
{
    // Pinned, not configurable, so a changed setting can't send a team's token to another host.
    public const AUTH_URL = 'https://auth.upsun.com/oauth2/token';

    public const API_URL = 'https://api.upsun.com';

    public const CONSOLE_URL = 'https://console.upsun.com';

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

        return $match ? $this->environment($match, $this->consoleUrl($connection, $siteId)) : null;
    }

    /**
     * The project's address in the Upsun Console, built as the Upsun CLI builds it: organisation name, then
     * project ID. The organisation's ID stands in for its name when the token can't read the organisation.
     */
    private function consoleUrl(HostingConnection $connection, string $siteId): ?string
    {
        // A project rarely changes organisation, so this saves two calls each time a preview is looked up.
        return Cache::remember('upsun-console:'.$connection->id.':'.$siteId, now()->addDay(), function () use ($connection, $siteId) {
            try {
                $organisation = $this->get($connection, '/projects/'.$siteId)['organization'] ?? null;

                if (! is_string($organisation) || preg_match('/^[A-Za-z0-9]+$/', $organisation) !== 1) {
                    return null;
                }

                $name = $this->get($connection, '/organizations/'.$organisation)['name'] ?? null;
            } catch (HostingUnavailable) {
                // The preview is still worth showing without the link.
                return null;
            }

            $segment = is_string($name) && preg_match('/^[a-z0-9-]+$/', $name) === 1 ? $name : $organisation;

            return self::CONSOLE_URL.'/'.$segment.'/'.$siteId;
        });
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

    public function siteSignals(HostingConnection $connection, string $siteId, CarbonImmutable $now): ?SiteSignals
    {
        if (! $this->isValidSiteId($siteId)) {
            return null;
        }

        $production = collect($this->get($connection, '/projects/'.$siteId.'/environments') ?? [])
            ->first(fn ($environment) => is_array($environment) && ($environment['type'] ?? null) === 'production' && ($environment['status'] ?? null) === 'active');

        if (! $production) {
            return null;
        }

        $base = '/projects/'.$siteId.'/environments/'.rawurlencode((string) ($production['id'] ?? $production['name'])).'/observability';
        $hourAgo = $now->subHour()->getTimestamp();
        $dayBefore = $now->subHours(25)->getTimestamp();
        $to = $now->getTimestamp();

        $recentHttp = $this->http($this->observe($connection, $base.'/http/breakdown/urls', ['from' => $hourAgo, 'to' => $to, 'limit' => 300]));
        $baselineHttp = $this->http($this->observe($connection, $base.'/http/breakdown/urls', ['from' => $dayBefore, 'to' => $hourAgo, 'limit' => 300]));
        $resources = $this->observe($connection, $base.'/resources/summary', ['from' => $hourAgo, 'to' => $to, 'aggs' => ['p95'], 'types' => ['cpu', 'memory']]);
        $disk = $this->observe($connection, $base.'/resources/summary', ['from' => $now->subDay()->getTimestamp(), 'to' => $to, 'aggs' => ['min', 'max'], 'types' => ['disk']]);

        return new SiteSignals(
            environment: (string) $production['name'],
            recentRequests: $recentHttp['requests'],
            recentServerErrors: $recentHttp['server_errors'],
            recentResponseMs: $recentHttp['response_ms'],
            baselineRequests: $baselineHttp['requests'],
            baselineServerErrors: $baselineHttp['server_errors'],
            baselineResponseMs: $baselineHttp['response_ms'],
            recentLogs: $this->logs($this->observe($connection, $base.'/logs/overview', ['from' => $hourAgo, 'to' => $to])),
            baselineLogs: $this->logs($this->observe($connection, $base.'/logs/overview', ['from' => $dayBefore, 'to' => $hourAgo])),
            instances: $this->instances($resources),
            disks: $this->disks($disk),
            slowestPages: $recentHttp['slowest'],
        );
    }

    /**
     * Upsun's observability endpoints, which take repeated `name[]` parameters.
     *
     * @param  array<string, int|list<string>>  $query
     * @return array<mixed>|null null when the data isn't available for this environment or region
     *
     * @throws HostingUnavailable
     */
    private function observe(HostingConnection $connection, string $path, array $query): ?array
    {
        $parts = [];
        foreach ($query as $name => $value) {
            foreach ((array) $value as $item) {
                $parts[] = (is_array($value) ? $name.'[]' : $name).'='.rawurlencode((string) $item);
            }
        }

        try {
            $response = $this->api($this->accessToken($connection->credential))->get($path.'?'.implode('&', $parts));
        } catch (ConnectionException) {
            throw new HostingUnavailable('Upsun could not be reached.');
        } catch (CredentialRejected) {
            throw new HostingUnavailable('Upsun no longer accepts this team\'s API token.');
        }

        // 501: the region has no such data, such as logs in some regions.
        if (in_array($response->status(), [403, 404, 501], true)) {
            return null;
        }

        if ($response->failed()) {
            throw new HostingUnavailable('Upsun returned an error ('.$response->status().') for the site\'s monitoring data.');
        }

        return (array) $response->json();
    }

    /**
     * @param  array<mixed>|null  $body
     * @return array{requests: int, server_errors: int, response_ms: float|null, slowest: list<array{method: string, path: string, p96_ms: float, count: int}>}
     */
    private function http(?array $body): array
    {
        $timeline = collect($body['top_hits_timeline']['data'] ?? [])->filter(fn ($point) => is_array($point));
        $pages = collect($body['breakdown']['data'] ?? [])->filter(fn ($page) => is_array($page) && is_numeric($page['count'] ?? null) && is_numeric($page['average'] ?? null));
        $counted = (int) $pages->sum(fn (array $page) => (int) $page['count']);

        return [
            'requests' => (int) ($timeline->sum(fn (array $point) => (int) ($point['_total_count'] ?? 0)) ?: ($body['breakdown']['total'] ?? 0)),
            'server_errors' => (int) $timeline->sum(fn (array $point) => (int) ($point['codes']['5XX'] ?? 0)),
            // Weighted by request count across the busiest pages Upsun returns, in milliseconds.
            'response_ms' => $counted > 0 ? round($pages->sum(fn (array $page) => (float) $page['average'] * (int) $page['count']) / $counted, 1) : null,
            'slowest' => $pages
                ->filter(fn (array $page) => (int) $page['count'] >= 5 && is_numeric($page['p_96'] ?? null))
                ->sortByDesc(fn (array $page) => (float) $page['p_96'])
                ->take(3)
                ->map(fn (array $page) => [
                    'method' => mb_substr(strtoupper((string) ($page['method'] ?? 'GET')), 0, 10),
                    'path' => mb_substr((string) (parse_url((string) ($page['url'] ?? ''), PHP_URL_PATH) ?: '/'), 0, 200),
                    'p96_ms' => round((float) $page['p_96'], 1),
                    'count' => (int) $page['count'],
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * @param  array<mixed>|null  $body
     * @return array<string, int>|null
     */
    private function logs(?array $body): ?array
    {
        if ($body === null) {
            return null;
        }

        $counts = [];
        foreach ($body['data'] ?? [] as $point) {
            foreach (is_array($point) ? ($point['values'] ?? []) : [] as $value) {
                if (is_array($value) && is_string($value['severity'] ?? null)) {
                    $level = strtolower($value['severity']);
                    $counts[$level] = ($counts[$level] ?? 0) + (int) ($value['count'] ?? 0);
                }
            }
        }

        return $counts;
    }

    /**
     * @param  array<mixed>|null  $body
     * @return list<array{service: string, instance: string, cpu_p95: float|null, cpu_limit: float|null, memory_p95: float|null, memory_limit: float|null}>
     */
    private function instances(?array $body): array
    {
        $instances = [];
        foreach ($body['data']['services'] ?? [] as $service => $members) {
            foreach (is_array($members) ? $members : [] as $instance => $metrics) {
                if (! is_array($metrics)) {
                    continue;
                }

                $instances[] = [
                    'service' => mb_substr((string) $service, 0, 60),
                    'instance' => mb_substr((string) $instance, 0, 60),
                    'cpu_p95' => $this->number($metrics['cpu_used']['p95'] ?? null),
                    'cpu_limit' => $this->number($metrics['cpu_limit']['max'] ?? null),
                    'memory_p95' => $this->number($metrics['memory_used']['p95'] ?? null),
                    'memory_limit' => $this->number($metrics['memory_limit']['max'] ?? null),
                ];
            }
        }

        return $instances;
    }

    /**
     * @param  array<mixed>|null  $body
     * @return list<array{service: string, instance: string, mount: string, used: float, lowest_in_day: float, limit: float}>
     */
    private function disks(?array $body): array
    {
        $disks = [];
        foreach ($body['data']['services'] ?? [] as $service => $members) {
            foreach (is_array($members) ? $members : [] as $instance => $metrics) {
                foreach (is_array($metrics['mountpoints'] ?? null) ? $metrics['mountpoints'] : [] as $mount => $disk) {
                    $used = $this->number($disk['disk_used']['max'] ?? null);
                    $limit = $this->number($disk['disk_limit']['max'] ?? null);

                    if ($used === null || ! $limit) {
                        continue;
                    }

                    $disks[] = [
                        'service' => mb_substr((string) $service, 0, 60),
                        'instance' => mb_substr((string) $instance, 0, 60),
                        'mount' => mb_substr((string) $mount, 0, 120) ?: '/',
                        'used' => $used,
                        'lowest_in_day' => $this->number($disk['disk_used']['min'] ?? null) ?? $used,
                        'limit' => $limit,
                    ];
                }
            }
        }

        return $disks;
    }

    private function number(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    /** @param  array<string, mixed>  $environment */
    private function environment(array $environment, ?string $projectConsoleUrl = null): HostingEnvironment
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
            // The Console shows an environment's activity log, including each deploy's log, on its page.
            consoleUrl: $projectConsoleUrl ? $projectConsoleUrl.'/'.rawurlencode((string) ($environment['id'] ?? $environment['name'])) : null,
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
