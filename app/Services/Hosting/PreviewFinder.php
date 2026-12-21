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

    public const WAIT_NO_PULL_REQUEST = 'no_pull_request';

    public const WAIT_DRAFT = 'draft';

    public const WAIT_READY = 'ready';

    // Long enough that reloading a task page doesn't call the platform each time, short enough to catch a finished deploy.
    private const CACHE_SECONDS = 60;

    public function __construct(private readonly HostingProviders $providers) {}

    /** The provider of the site the task's repository is linked to, if any. */
    public function provider(Task $task): ?HostingProvider
    {
        return $task->repository?->hosting_site_id ? $this->providers->find($task->repository->hosting_provider) : null;
    }

    /** @return array{state: string, provider: ?string, site: ?string, environment: ?HostingEnvironment, waiting_for: ?string} */
    public function for(Task $task): array
    {
        $repository = $task->repository;
        $provider = $this->provider($task);

        if (! $provider instanceof ProvidesPreviews) {
            return $this->result(self::NOT_LINKED);
        }

        $result = fn (string $state, ?HostingEnvironment $environment = null) => $this->result($state, $provider->name(), $repository->hosting_site_name, $environment, $this->pullRequestWait($task, $provider, $state, $environment), $provider->key());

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

    /**
     * What a pull request preview is waiting for, on a platform that builds one per pull request.
     * Upsun does, and can be set to skip drafts, so until the pull request's own environment is
     * running, the branch's environment (which Upsun keeps switched off) says nothing useful.
     * Vallic Cloud and Lifna build per branch, so they get null.
     */
    private function pullRequestWait(Task $task, HostingProvider $provider, string $state, ?HostingEnvironment $environment): ?string
    {
        if ($provider->key() !== 'upsun' || ! in_array($state, [self::WAITING, self::NOT_FOUND, self::FOUND], true)) {
            return null;
        }

        if ($environment && ($environment->status !== HostingEnvironment::STATUS_INACTIVE || $environment->name === 'pr-'.$task->pull_request_number)) {
            return null;
        }

        return match (true) {
            ! $task->pull_request_number => self::WAIT_NO_PULL_REQUEST,
            $task->pull_request_draft === true => self::WAIT_DRAFT,
            default => self::WAIT_READY,
        };
    }

    /** @return array{state: string, provider: ?string, provider_key: ?string, site: ?string, environment: ?HostingEnvironment, waiting_for: ?string} */
    private function result(string $state, ?string $provider = null, ?string $site = null, ?HostingEnvironment $environment = null, ?string $waitingFor = null, ?string $providerKey = null): array
    {
        // The key picks the provider's logo; the name is what people read.
        return ['state' => $state, 'provider' => $provider, 'provider_key' => $providerKey, 'site' => $site, 'environment' => $environment, 'waiting_for' => $waitingFor];
    }
}
