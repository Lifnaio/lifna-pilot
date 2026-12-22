<?php

namespace App\Services\Hosting\Lifna;

use App\Models\HostingConnection;
use App\Services\Hosting\HostingUnavailable;
use Carbon\CarbonImmutable;

/** What Pilot keeps, encrypted, for one Lifna connection: where Lifna is and the OAuth tokens it issued. */
final readonly class LifnaCredential
{
    public function __construct(
        public string $baseUrl,
        public string $tokenEndpoint,
        public string $clientId,
        #[\SensitiveParameter] public string $accessToken,
        #[\SensitiveParameter] public string $refreshToken,
        public CarbonImmutable $accessExpiresAt,
    ) {}

    public static function fromConnection(HostingConnection $connection): self
    {
        $data = json_decode((string) $connection->credential, true);

        if (! is_array($data) || ! isset($data['base_url'], $data['token_endpoint'], $data['client_id'], $data['access_token'], $data['refresh_token'], $data['access_expires_at'])) {
            throw new HostingUnavailable('This team\'s Lifna Cloud connection is incomplete. Connect Lifna Cloud again in team settings.');
        }

        return new self(
            $data['base_url'],
            $data['token_endpoint'],
            $data['client_id'],
            $data['access_token'],
            $data['refresh_token'],
            CarbonImmutable::parse($data['access_expires_at']),
        );
    }

    /** @param  array<string, mixed>  $tokens  a token endpoint response */
    public static function fromTokens(string $baseUrl, string $tokenEndpoint, string $clientId, array $tokens): self
    {
        return (new self($baseUrl, $tokenEndpoint, $clientId, '', '', CarbonImmutable::now()))->withTokens($tokens);
    }

    /** @param  array<string, mixed>  $tokens */
    public function withTokens(array $tokens): self
    {
        return new self(
            $this->baseUrl,
            $this->tokenEndpoint,
            $this->clientId,
            (string) $tokens['access_token'],
            (string) $tokens['refresh_token'],
            // A minute early, so a call never starts with a token about to lapse.
            CarbonImmutable::now()->addSeconds(max(60, (int) ($tokens['expires_in'] ?? 3600)) - 60),
        );
    }

    public function accessExpired(): bool
    {
        return $this->accessExpiresAt->isPast();
    }

    public function toJson(): string
    {
        return json_encode([
            'base_url' => $this->baseUrl,
            'token_endpoint' => $this->tokenEndpoint,
            'client_id' => $this->clientId,
            'access_token' => $this->accessToken,
            'refresh_token' => $this->refreshToken,
            'access_expires_at' => $this->accessExpiresAt->toIso8601String(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
