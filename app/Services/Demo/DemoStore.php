<?php

namespace App\Services\Demo;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

/**
 * Where the simulated services keep what a real provider would hold: branches, commits and pull
 * requests on the simulated Git host, ticket states on the simulated Jira, the simulated outbox.
 *
 * It uses the database cache store explicitly, whatever CACHE_STORE says, so the state lives in the
 * environment's own database: it survives deployments and scale to zero, and a reset (which
 * rebuilds the database) clears it with everything else.
 */
class DemoStore
{
    private const PREFIX = 'demo:';

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->store()->get(self::PREFIX.$key, $default);
    }

    public function put(string $key, mixed $value): void
    {
        $this->store()->forever(self::PREFIX.$key, $value);
    }

    public function forget(string $key): void
    {
        $this->store()->forget(self::PREFIX.$key);
    }

    /** Changes a stored array under a lock, so two simulated steps can't overwrite each other. */
    public function update(string $key, callable $change, mixed $default = []): mixed
    {
        return $this->store()->lock(self::PREFIX.'lock:'.$key, 10)->block(5, function () use ($key, $change, $default) {
            $value = $change($this->get($key, $default));
            $this->put($key, $value);

            return $value;
        });
    }

    /** The next number in a sequence, such as pull request numbers in one repository. */
    public function next(string $sequence, int $start = 1): int
    {
        return $this->update('seq:'.$sequence, fn ($current) => is_int($current) ? $current + 1 : $start, null);
    }

    /** Appends to a capped list, newest first. */
    public function push(string $key, array $item, int $keep = 200): void
    {
        $this->update($key, fn ($items) => array_slice([$item, ...(is_array($items) ? $items : [])], 0, $keep));
    }

    private function store(): Repository
    {
        return Cache::store('database');
    }
}
