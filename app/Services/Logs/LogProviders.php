<?php

namespace App\Services\Logs;

use Illuminate\Contracts\Container\Container;

class LogProviders
{
    public function __construct(private readonly Container $container) {}

    /** @return array<string, LogProvider> */
    public function all(): array
    {
        $providers = [];

        foreach (config('pilot.logs.providers', []) as $class) {
            $provider = $this->container->make($class);
            $providers[$provider->key()] = $provider;
        }

        return $providers;
    }

    public function find(?string $key): ?LogProvider
    {
        return $key === null ? null : ($this->all()[$key] ?? null);
    }
}
