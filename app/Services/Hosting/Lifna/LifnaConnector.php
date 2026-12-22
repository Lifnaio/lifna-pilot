<?php

namespace App\Services\Hosting\Lifna;

use App\Models\HostingConnection;
use App\Models\Organisation;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Hosting\CredentialRejected;
use App\Services\Hosting\HostingUnavailable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Connects a Pilot team to a Lifna installation with OAuth 2.1 and PKCE: Pilot registers itself
 * with that Lifna (dynamic client registration), sends the admin there to sign in and choose what
 * to share, then swaps the returned code for tokens. Lifna's address is typed by a team admin, so
 * it must be https and every endpoint Lifna advertises must stay on that same origin.
 */
class LifnaConnector
{
    public function __construct(
        private readonly LifnaClient $client,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{authorize_url: string, pending: array<string, string>} where to send the admin, and what to keep in their session
     */
    public function begin(string $baseUrl, string $redirectUri): array
    {
        $baseUrl = $this->normaliseBaseUrl($baseUrl);
        $metadata = $this->discover($baseUrl);

        try {
            $registration = Http::acceptJson()->timeout(10)->post($metadata['registration_endpoint'], [
                'client_name' => 'Lifna Pilot',
                'redirect_uris' => [$redirectUri],
            ]);
        } catch (ConnectionException) {
            throw $this->invalid('Pilot could not reach Lifna at that address.');
        }

        $clientId = $registration->json('client_id');
        if (! $registration->successful() || ! is_string($clientId) || $clientId === '') {
            throw $this->invalid('That Lifna would not register Pilot ('.$registration->status().'). Check that its AI connections (MCP) are turned on.');
        }

        $verifier = Str::random(64);
        $state = Str::random(40);

        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            // Read only: Pilot never deploys or changes anything on a hosting platform.
            'scope' => 'mcp:read',
            'state' => $state,
        ]);

        return [
            'authorize_url' => $metadata['authorization_endpoint'].'?'.$query,
            'pending' => [
                'base_url' => $baseUrl,
                'token_endpoint' => $metadata['token_endpoint'],
                'client_id' => $clientId,
                'verifier' => $verifier,
                'state' => $state,
                'redirect_uri' => $redirectUri,
            ],
        ];
    }

    /** @param  array<string, string>  $pending  what begin() returned */
    public function complete(Organisation $organisation, User $actor, array $pending, string $code): HostingConnection
    {
        try {
            $tokens = $this->client->token($pending['token_endpoint'], [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'client_id' => $pending['client_id'],
                'redirect_uri' => $pending['redirect_uri'],
                'code_verifier' => $pending['verifier'],
            ]);
        } catch (CredentialRejected) {
            throw $this->invalid('Lifna did not accept the sign-in. Please try connecting again.');
        } catch (HostingUnavailable) {
            throw $this->invalid('Lifna could not be reached to finish connecting. Please try again.');
        }

        $credential = LifnaCredential::fromTokens($pending['base_url'], $pending['token_endpoint'], $pending['client_id'], $tokens);
        $listed = $this->client->send($credential, 'list_sites', []);
        $team = is_array($listed) && is_array($listed['team'] ?? null) ? (string) ($listed['team']['name'] ?? '') : '';
        $host = (string) parse_url($pending['base_url'], PHP_URL_HOST);
        $label = mb_substr(($team !== '' ? $team : 'Personal sites').' on '.$host, 0, 200);

        $connection = $organisation->hostingConnections()->updateOrCreate(
            ['provider' => 'lifna'],
            [
                'credential' => $credential->toJson(),
                'credential_hint' => substr($pending['client_id'], -4),
                'label' => $label,
                'verified_at' => now(),
                'created_by' => $actor->id,
            ],
        );

        $this->audit->record($organisation, $actor, 'hosting.connection.saved', $connection, [
            'provider' => 'lifna',
            'credential_hint' => $connection->credential_hint,
            'label' => $label,
        ]);

        return $connection;
    }

    public function normaliseBaseUrl(string $url): string
    {
        $url = rtrim(trim($url), '/');
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');

        $local = app()->environment('local', 'testing') && $scheme === 'http' && ($host === 'localhost' || str_ends_with($host, '.ddev.site'));

        if (($scheme !== 'https' && ! $local) || $host === '' || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw $this->invalid('Enter your Lifna Cloud address starting with https://, like https://lifna.example.com.');
        }

        if (! $local && ! $this->isPublicHost($host)) {
            throw $this->invalid('That address is not a public Lifna installation.');
        }

        return $scheme.'://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : '').($parts['path'] ?? '');
    }

    /** @return array{authorization_endpoint: string, token_endpoint: string, registration_endpoint: string} */
    private function discover(string $baseUrl): array
    {
        try {
            $response = Http::acceptJson()->timeout(10)->get($baseUrl.'/.well-known/oauth-authorization-server');
        } catch (ConnectionException) {
            throw $this->invalid('Pilot could not reach Lifna at that address.');
        }

        $metadata = $response->successful() ? $response->json() : null;
        $origin = $this->origin($baseUrl);
        $endpoints = [];

        foreach (['authorization_endpoint', 'token_endpoint', 'registration_endpoint'] as $key) {
            $endpoint = is_array($metadata) ? ($metadata[$key] ?? null) : null;

            // Never follow an endpoint to another host: the admin approved this address, not wherever it points.
            if (! is_string($endpoint) || $this->origin($endpoint) !== $origin) {
                throw $this->invalid('That address does not look like a Lifna installation with AI connections turned on.');
            }

            $endpoints[$key] = $endpoint;
        }

        return $endpoints;
    }

    private function origin(string $url): string
    {
        $parts = parse_url($url);

        return strtolower(($parts['scheme'] ?? '').'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : ''));
    }

    private function isPublicHost(string $host): bool
    {
        // A name that doesn't resolve here can't reach an internal service either; the request will simply fail.
        $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);

        foreach ($addresses as $address) {
            if (! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return false;
            }
        }

        return true;
    }

    private function invalid(string $message): ValidationException
    {
        return ValidationException::withMessages(['lifna_url' => $message]);
    }
}
