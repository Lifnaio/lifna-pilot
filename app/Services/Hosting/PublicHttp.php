<?php

namespace App\Services\Hosting;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Requests to an address somebody typed, which must never reach the operator's own network. The host is looked up and
 * checked before every request, not only when it was saved, and the connection is pinned to the addresses that were
 * checked, so a name that answers differently a moment later gains nothing. Redirects are refused for the same reason.
 */
class PublicHttp
{
    public function __construct(private readonly HostAddresses $addresses) {}

    /** @throws ConnectionException when the host doesn't resolve, or resolves to anything but public addresses */
    public function to(string $url): PendingRequest
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $request = Http::acceptJson()->timeout(10)->withoutRedirecting();

        if ($this->isLocal($url)) {
            return $request;
        }

        $addresses = $this->addresses->for($host);

        if ($addresses === [] || ! $this->allPublic($addresses)) {
            throw new ConnectionException('The address is not on the public internet.');
        }

        $port = parse_url($url, PHP_URL_PORT) ?? 443;

        return $request->withOptions(['curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:".implode(',', $addresses)]]]);
    }

    /** False for a name known to point somewhere private. One that doesn't resolve passes here and is refused by to(). */
    public function isPublicHost(string $host): bool
    {
        return $this->allPublic($this->addresses->for($host));
    }

    /** A Lifna running beside Pilot during development. */
    public function isLocal(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return app()->environment('local', 'testing') && parse_url($url, PHP_URL_SCHEME) === 'http'
            && ($host === 'localhost' || str_ends_with($host, '.ddev.site'));
    }

    /** @param  list<string>  $addresses */
    private function allPublic(array $addresses): bool
    {
        foreach ($addresses as $address) {
            // 64:ff9b::/96 carries an IPv4 address through NAT64, private ones included, yet counts as global.
            if (! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) || str_starts_with((string) inet_pton($address), "\x00\x64\xff\x9b")) {
                return false;
            }
        }

        return true;
    }
}
