<?php

namespace App\Services\Hosting;

use App\Models\Task;
use Illuminate\Support\Facades\Cache;

/** Finds the preview environment for a task's branch or pull request, on its repository's linked site. */
class PreviewFinder
{
    public const NOT_LINKED = 'not_linked';

    public const NOT_CONNECTED = 'not_connected';

    public const WAITING = 'waiting';

    public const NOT_FOUND = 'not_found';

    public const UNAVAILABLE = 'unavailable';

    public const FOUND = 'found';

    // Long enough that reloading a task page doesn't call the platform each time, short enough to catch a finished deploy.
    private const CACHE_SECONDS = 60;

    public function __construct(private readonly HostingProviders $providers) {}

    /** The provider of the site the task's repository is linked to, if any. */
    public function provider(Task $task): ?HostingProvider
    {
        return $task->repository?->hosting_site_id ? $this->providers->find($task->repository->hosting_provider) : null;
    }

    /** @return array{state: string, provider: ?string, site: ?string, environment: ?HostingEnvironment} */
    public function for(Task $task): array
    {
        $repository = $task->repository;
        $provider = $this->provider($task);

        if (! $provider instanceof ProvidesPreviews) {
            return $this->result(self::NOT_LINKED);
        }

        $result = fn (string $state, ?HostingEnvironment $environment = null) => $this->result($state, $provider->name(), $repository->hosting_site_name, $environment);

        // Always the repository's own team: a repository can't borrow another team's token.
        $connection = $repository->project->organisation->hostingConnections()->where('provider', $provider->key())->first();

        if (! $connection) {
            return $result(self::NOT_CONNECTED);
        }

        if (! $task->branch && ! $task->pull_request_number) {
            return $result(self::WAITING);
        }

        $key = 'hosting-preview:'.$connection->id.':'.$repository->hosting_site_id.':'.sha1($task->branch.'#'.$task->pull_request_number);
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return $result($cached ? self::FOUND : self::NOT_FOUND, $cached ? HostingEnvironment::fromArray($cached) : null);
        }

        try {
            $environment = $provider->preview($connection, $repository->hosting_site_id, $task->branch, $task->pull_request_number);
        } catch (HostingUnavailable) {
            return $result(self::UNAVAILABLE);
        }

        Cache::put($key, $environment?->toArray() ?? [], self::CACHE_SECONDS);

        return $result($environment ? self::FOUND : self::NOT_FOUND, $environment);
    }

    /** @return array{state: string, provider: ?string, site: ?string, environment: ?HostingEnvironment} */
    private function result(string $state, ?string $provider = null, ?string $site = null, ?HostingEnvironment $environment = null): array
    {
        return ['state' => $state, 'provider' => $provider, 'site' => $site, 'environment' => $environment];
    }
}
