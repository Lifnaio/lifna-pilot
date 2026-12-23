<?php

namespace App\Services\Notifications;

use App\Services\Demo\DemoMode;

/** Whether this installation can send push notifications, and to where. */
class PushSettings
{
    /** Off until the operator sets a key pair, and in a demonstration environment unless they ask for it there too. */
    public function enabled(): bool
    {
        return filled(config('pilot.push.public_key')) && filled(config('pilot.push.private_key'))
            && (! DemoMode::active() || config('pilot.push.in_demo'));
    }

    public function publicKey(): string
    {
        return (string) config('pilot.push.public_key');
    }

    /** A short name for the current key, kept with each device so ones made for an earlier key are known. */
    public function keyId(): string
    {
        return substr(hash('sha256', $this->publicKey()), 0, 16);
    }

    /**
     * A subscription's address comes from a browser and Pilot sends requests to it, so only the push services browsers
     * really use are accepted. Anything else could point Pilot at a server inside the operator's own network.
     */
    public function allows(string $endpoint): bool
    {
        $url = parse_url($endpoint);

        if (! is_array($url) || ($url['scheme'] ?? '') !== 'https' || isset($url['user']) || isset($url['pass']) || ($url['port'] ?? 443) !== 443) {
            return false;
        }

        $host = strtolower($url['host'] ?? '');

        return collect((array) config('pilot.push.services'))->contains(fn (string $service) => str_starts_with($service, '*.')
            ? str_ends_with($host, substr($service, 1))
            : $host === $service);
    }
}
