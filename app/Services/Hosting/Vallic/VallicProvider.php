<?php

namespace App\Services\Hosting\Vallic;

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
use Illuminate\Support\Facades\Http;

/**
 * Vallic Cloud's control plane API, with a team's personal access token. Pilot only sends GET requests.
 * Vallic tokens have no scopes and carry their user's role, so docs/vallic.md asks teams to create the
 * token as a Viewer limited to the projects Pilot should see, which can't deploy or change anything.
 */
class VallicProvider implements HostingProvider, ProvidesDeployments, ProvidesPreviews
{
    // Pinned, not configurable, so a changed setting can't send a team's token to another host.
    public const API_URL = 'https://console.vallic.com/api/vc/v1';

    // Builds and deploys put code live; backups, variable changes and the like are left out.
    private const DEPLOY_TYPES = 'deploy,build';

    public function key(): string
    {
        return 'vallic';
    }

    public function name(): string
    {
        return 'Vallic Cloud';
    }

    /** A project's numeric id or its machine name, as `vallic` commands and console addresses use. */
    public function isValidSiteId(string $siteId): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $siteId) === 1;
    }

    public function verify(#[\SensitiveParameter] string $credential): void
    {
        try {
            $response = Http::baseUrl(self::API_URL)->withToken($credential)->acceptJson()->timeout(10)->get('/me');
        } catch (ConnectionException) {
            throw new HostingUnavailable('Vallic Cloud could not be reached.');
        }

        if (in_array($response->status(), [401, 403], true)) {
            throw new CredentialRejected('Vallic Cloud rejected the token.');
        }

        if ($response->failed()) {
            throw new HostingUnavailable('Vallic Cloud returned an error ('.$response->status().').');
        }
    }

    public function site(HostingConnection $connection, string $siteId): ?HostingSite
    {
        if (! $this->isValidSiteId($siteId)) {
            return null;
        }

        $project = collect($this->get($connection, '/projects')['projects'] ?? [])
            ->first(fn ($project) => is_array($project) && isset($project['id'])
                && ((string) $project['id'] === $siteId || ($project['machine_name'] ?? null) === $siteId));

        // Stored by numeric id: an admin can rename a machine name, never an id.
        return $project ? new HostingSite((string) $project['id'], (string) ($project['label'] ?? '') ?: (string) ($project['machine_name'] ?? $siteId)) : null;
    }

    public function preview(HostingConnection $connection, string $siteId, ?string $branch, ?int $pullRequest): ?HostingEnvironment
    {
        // Vallic Cloud builds no pull request environments: development environments each track a branch.
        if (! ctype_digit($siteId) || $branch === null || $branch === '') {
            return null;
        }

        $match = collect($this->get($connection, '/environments')['environments'] ?? [])
            ->first(fn ($environment) => is_array($environment) && isset($environment['id'])
                && (string) ($environment['project'] ?? '') === $siteId
                && ($environment['type'] ?? null) !== 'production'
                && ($environment['git_ref'] ?? null) === $branch);

        if (! $match) {
            return null;
        }

        $detail = $this->get($connection, '/environments/'.(int) $match['id'])['environment'] ?? null;
        $environment = is_array($detail) ? $detail : $match;
        $lastDeploy = $this->tasks($connection, (int) $match['id'], 'deploy', 1)[0] ?? null;

        return new HostingEnvironment(
            id: (string) (int) $match['id'],
            name: (string) ($environment['name'] ?? $environment['slug'] ?? $branch),
            status: $this->status((string) ($environment['state'] ?? '')),
            url: $this->publicUrl($environment['hostnames']['url'] ?? null),
            lastDeploySucceeded: match ($lastDeploy['state'] ?? null) {
                'succeeded' => true,
                'failed' => false,
                default => null,
            },
            lastDeployAt: $this->time($lastDeploy['finished'] ?? null),
        );
    }

    public function deployments(HostingConnection $connection, string $siteId, HostingEnvironment $environment, int $limit = 5): array
    {
        if (! ctype_digit($siteId) || ! ctype_digit($environment->id)) {
            return [];
        }

        return collect($this->tasks($connection, (int) $environment->id, self::DEPLOY_TYPES, $limit))
            ->map(function (array $task) use ($connection) {
                [$log, $cut] = HostingDeployment::tail($this->log($connection, (int) $task['id']));

                return new HostingDeployment(
                    id: (string) $task['id'],
                    summary: mb_substr(trim((string) ($task['message'] ?? '')), 0, 300) ?: ucfirst((string) ($task['type'] ?? 'deploy')),
                    state: match ($task['state'] ?? null) {
                        'succeeded' => HostingDeployment::STATE_SUCCEEDED,
                        'failed' => HostingDeployment::STATE_FAILED,
                        'cancelled' => HostingDeployment::STATE_CANCELLED,
                        'running' => HostingDeployment::STATE_RUNNING,
                        default => HostingDeployment::STATE_PENDING,
                    },
                    startedAt: $this->time($task['started'] ?? $task['created'] ?? null),
                    completedAt: $this->time($task['finished'] ?? null),
                    log: $log,
                    logTruncated: $cut,
                );
            })
            ->values()
            ->all();
    }

    /**
     * The environment's tasks of the given types, newest first.
     *
     * @return list<array<string, mixed>>
     */
    private function tasks(HostingConnection $connection, int $environmentId, string $types, int $limit): array
    {
        $query = http_build_query(['environment' => $environmentId, 'type' => $types, 'limit' => max(1, min($limit, 100))]);

        return collect($this->get($connection, '/tasks?'.$query)['tasks'] ?? [])
            ->filter(fn ($task) => is_array($task) && is_int($task['id'] ?? null))
            ->sortByDesc(fn (array $task) => $task['id'])
            ->take($limit)
            ->values()
            ->all();
    }

    /** The end of a task's log. Vallic serves logs in windows from an offset, so a long one takes a second read from near its end. */
    private function log(HostingConnection $connection, int $taskId): ?string
    {
        $first = $this->get($connection, '/tasks/'.$taskId.'/log?offset=0');
        $content = is_string($first['content'] ?? null) ? $first['content'] : null;
        $size = (int) ($first['size'] ?? 0);
        $read = (int) ($first['next_offset'] ?? 0);

        if ($size > $read) {
            $tail = $this->get($connection, '/tasks/'.$taskId.'/log?offset='.max(0, $size - HostingDeployment::MAX_LOG_BYTES));

            if (is_string($tail['content'] ?? null)) {
                // Starting mid-file can cut the first line in half, so it is dropped.
                $content = "…\n".(str_contains($tail['content'], "\n") ? substr($tail['content'], strpos($tail['content'], "\n") + 1) : $tail['content']);
            }
        }

        return $content;
    }

    private function status(string $state): string
    {
        return match (true) {
            $state === 'running' => HostingEnvironment::STATUS_ACTIVE,
            in_array($state, ['draft', 'queued', 'building', 'deploying', 'provisioning'], true) => HostingEnvironment::STATUS_BUILDING,
            in_array($state, ['stopped', 'paused', 'suspended'], true) => HostingEnvironment::STATUS_PAUSED,
            default => HostingEnvironment::STATUS_INACTIVE,
        };
    }

    private function time(mixed $timestamp): ?CarbonImmutable
    {
        return is_int($timestamp) && $timestamp > 0 ? CarbonImmutable::createFromTimestamp($timestamp) : null;
    }

    /** The address people open. It comes from Vallic's response, so it is only used as an https link. */
    private function publicUrl(mixed $url): ?string
    {
        return is_string($url) && str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL) ? $url : null;
    }

    /**
     * @return array<mixed>|null null when Vallic says the thing doesn't exist or this token can't see it
     *
     * @throws HostingUnavailable
     */
    private function get(HostingConnection $connection, string $path): ?array
    {
        try {
            $response = Http::baseUrl(self::API_URL)->withToken($connection->credential)->acceptJson()->timeout(10)->get($path);
        } catch (ConnectionException) {
            throw new HostingUnavailable('Vallic Cloud could not be reached.');
        }

        // Tokens expire after 90 days at most, so this is the usual way a working connection stops.
        if ($response->status() === 401) {
            throw new HostingUnavailable('Vallic Cloud no longer accepts this team\'s token. It may have expired.');
        }

        if (in_array($response->status(), [403, 404], true)) {
            return null;
        }

        if ($response->failed()) {
            throw new HostingUnavailable('Vallic Cloud returned an error ('.$response->status().').');
        }

        return (array) $response->json();
    }
}
