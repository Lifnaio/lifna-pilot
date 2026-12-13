<?php

namespace App\Services\Hosting;

use Illuminate\Contracts\Container\Container;

/** The providers this installation offers, from config('pilot.hosting.providers'). */
class HostingProviders
{
    public function __construct(private readonly Container $container) {}

    /** @return array<string, HostingProvider> by key */
    public function all(): array
    {
        $providers = [];

        foreach (config('pilot.hosting.providers', []) as $class) {
            $provider = $this->container->make($class);
            $providers[$provider->key()] = $provider;
        }

        return $providers;
    }

    public function find(?string $key): ?HostingProvider
    {
        return $this->all()[$key] ?? null;
    }
}
