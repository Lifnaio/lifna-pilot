<?php

namespace App\Services\Hosting\Lifna;

use App\Models\HostingConnection;
use App\Services\Hosting\CredentialRejected;
use App\Services\Hosting\HostingUnavailable;
use App\Services\Hosting\PublicHttp;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Calls a Lifna installation's read-only MCP tools with the OAuth tokens a team admin granted
 * (docs/api/lifna-hosting-v1.md). Lifna rotates refresh tokens and revokes the whole grant when an
 * old one is replayed, so refreshing is serialised per connection.
 */
class LifnaClient
{
    public function __construct(private readonly PublicHttp $http) {}

    /**
     * The tool's structured result, or null when Lifna says the site or environment isn't available to this connection.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>|null
     *
     * @throws HostingUnavailable
     */
    public function call(HostingConnection $connection, string $tool, array $arguments = []): ?array
    {
        $credential = LifnaCredential::fromConnection($connection);

        if ($credential->accessExpired()) {
            $credential = $this->refresh($connection);
        }

        $response = $this->send($credential, $tool, $arguments);

        if ($response === false) {
            // Revoked or expired early: one refresh, then give up.
            $response = $this->send($this->refresh($connection, force: true), $tool, $arguments);

            if ($response === false) {
                throw new HostingUnavailable('Lifna Cloud no longer accepts this team\'s connection. Connect Lifna Cloud again in team settings.');
            }
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $tokens  a token endpoint response
     */
    public function store(HostingConnection $connection, LifnaCredential $credential, array $tokens): LifnaCredential
    {
        $updated = $credential->withTokens($tokens);
        $connection->forceFill(['credential' => $updated->toJson(), 'verified_at' => now()])->save();

        return $updated;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>|false|null false when the access token was refused
     */
    public function send(LifnaCredential $credential, string $tool, array $arguments): array|false|null
    {
        try {
            $response = $this->http->to($credential->baseUrl)->withToken($credential->accessToken)
                ->post($credential->baseUrl.'/api/mcp', [
                    'jsonrpc' => '2.0',
                    'id' => (string) Str::uuid(),
                    'method' => 'tools/call',
                    'params' => ['name' => $tool, 'arguments' => (object) $arguments],
                ]);
        } catch (ConnectionException) {
            throw new HostingUnavailable('Lifna could not be reached.');
        }

        if ($response->status() === 401) {
            return false;
        }

        if ($response->failed() || ! is_array($response->json('result'))) {
            throw new HostingUnavailable('Lifna returned an error ('.$response->status().').');
        }

        $result = $response->json('result');

        if ($result['isError'] ?? false) {
            // Lifna answers "not available to this connection" the same way for missing and forbidden sites.
            return null;
        }

        return is_array($result['structuredContent'] ?? null) ? $result['structuredContent'] : [];
    }

    /**
     * @param  array<string, string>  $params
     * @return array<string, mixed>
     *
     * @throws CredentialRejected|HostingUnavailable
     */
    public function token(string $tokenEndpoint, array $params): array
    {
        try {
            $response = $this->http->to($tokenEndpoint)->asForm()->post($tokenEndpoint, $params);
        } catch (ConnectionException) {
            throw new HostingUnavailable('Lifna could not be reached.');
        }

        if ($response->status() === 400 && in_array($response->json('error'), ['invalid_grant', 'invalid_client'], true)) {
            throw new CredentialRejected('Lifna refused the grant.');
        }

        $tokens = $response->successful() ? $response->json() : null;

        if (! is_array($tokens) || ! is_string($tokens['access_token'] ?? null) || ! is_string($tokens['refresh_token'] ?? null)) {
            throw new HostingUnavailable('Lifna returned an error ('.$response->status().').');
        }

        return $tokens;
    }

    private function refresh(HostingConnection $connection, bool $force = false): LifnaCredential
    {
        return Cache::lock('lifna-refresh:'.$connection->id, 20)->block(15, function () use ($connection, $force): LifnaCredential {
            // Another worker may have refreshed while this one waited for the lock.
            $connection->refresh();
            $credential = LifnaCredential::fromConnection($connection);

            if (! $force && ! $credential->accessExpired()) {
                return $credential;
            }

            try {
                $tokens = $this->token($credential->tokenEndpoint, [
                    'grant_type' => 'refresh_token',
                    'refresh_token' => $credential->refreshToken,
                    'client_id' => $credential->clientId,
                ]);
            } catch (CredentialRejected) {
                throw new HostingUnavailable('Lifna Cloud no longer accepts this team\'s connection. Connect Lifna Cloud again in team settings.');
            }

            return $this->store($connection, $credential, $tokens);
        });
    }
}
