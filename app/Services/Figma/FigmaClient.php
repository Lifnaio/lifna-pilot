<?php

namespace App\Services\Figma;

use App\Models\FigmaConnection;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Figma OAuth 2 and the few REST calls Pilot needs, all of them reads. Calls run as a person's own sign-in, so
 * Figma's own sharing decides which files Pilot can open.
 */
class FigmaClient
{
    /** Read only. There is no scope here that lets Pilot edit, comment on or share anything. */
    public const SCOPES = ['current_user:read', 'file_content:read', 'file_metadata:read'];

    // A frame with thousands of layers can come back as tens of megabytes. Past this Pilot keeps the picture only.
    private const MAX_JSON_BYTES = 8 * 1024 * 1024;

    // Before re-encoding, which is where the limit people know about applies.
    private const MAX_IMAGE_BYTES = 25 * 1024 * 1024;

    public function isConfigured(): bool
    {
        return filled(config('services.figma.client_id')) && filled(config('services.figma.client_secret'));
    }

    public function authorizeUrl(string $state, string $verifier): string
    {
        return rtrim(config('services.figma.web_url'), '/').'/oauth?'.http_build_query([
            'client_id' => config('services.figma.client_id'),
            'redirect_uri' => route('figma.callback'),
            'scope' => implode(' ', self::SCOPES),
            'state' => $state,
            'response_type' => 'code',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array{user_id: string, access_token: string, refresh_token: string, expires_in: int} */
    public function exchangeCode(string $code, string $verifier): array
    {
        $body = $this->tokenRequest('/v1/oauth/token', [
            'redirect_uri' => route('figma.callback'),
            'code' => $code,
            'grant_type' => 'authorization_code',
            'code_verifier' => $verifier,
        ]);

        if (empty($body['refresh_token'])) {
            throw new FigmaNeedsReconnect('Figma did not finish the sign-in. Please try again.');
        }

        return [
            'user_id' => (string) ($body['user_id_string'] ?? $body['user_id'] ?? ''),
            'access_token' => (string) $body['access_token'],
            'refresh_token' => (string) $body['refresh_token'],
            'expires_in' => (int) ($body['expires_in'] ?? 0),
        ];
    }

    /** The name on the account that has just signed in. */
    public function accountName(string $accessToken): string
    {
        $body = Http::baseUrl($this->api())->withToken($accessToken)->acceptJson()->timeout(10)->get('/v1/me')->throw()->json();

        return trim((string) ($body['handle'] ?? '')) ?: 'your Figma account';
    }

    /**
     * Frames and everything in them. A frame Figma can't find is null.
     *
     * @param  list<string>  $ids
     * @param  int|null  $depth  how many layers down to read, or null for all of them
     * @return array{name: string, version: ?string, nodes: array<string, ?array<string, mixed>>}|null null when there is too much to read
     */
    public function nodes(FigmaConnection $connection, string $fileKey, array $ids, ?int $depth = null): ?array
    {
        $json = $this->body($this->read($connection, "/v1/files/{$fileKey}/nodes", array_filter(['ids' => implode(',', $ids), 'depth' => $depth])), self::MAX_JSON_BYTES);

        if ($json === null) {
            return null;
        }

        $body = json_decode($json, true);

        return [
            'name' => (string) ($body['name'] ?? ''),
            'version' => isset($body['version']) ? (string) $body['version'] : null,
            'nodes' => collect($ids)->mapWithKeys(fn (string $id) => [$id => $body['nodes'][$id]['document'] ?? null])->all(),
        ];
    }

    /**
     * Addresses of a PNG of each frame. They work for anyone for a while, so they are downloaded at once and never kept.
     *
     * @param  list<string>  $ids
     * @return array<string, ?string>
     */
    public function images(FigmaConnection $connection, string $fileKey, array $ids, float $scale): array
    {
        $body = $this->read($connection, "/v1/images/{$fileKey}", ['ids' => implode(',', $ids), 'format' => 'png', 'scale' => $scale], timeout: 30)->json();

        return collect($ids)->mapWithKeys(fn (string $id) => [$id => $body['images'][$id] ?? null])->all();
    }

    /**
     * When a file last changed and who changed it. Figma counts these separately from reads, so checking for changes
     * doesn't use up the few reads a viewer has.
     *
     * @return array{version: ?string, edited_at: ?Carbon, edited_by: ?string}
     */
    public function meta(FigmaConnection $connection, string $fileKey): array
    {
        $file = $this->send($connection, "/v1/files/{$fileKey}/meta", [], 6)->json('file') ?? [];

        return [
            'version' => isset($file['version']) ? (string) $file['version'] : null,
            'edited_at' => isset($file['last_touched_at']) ? Carbon::parse($file['last_touched_at']) : null,
            'edited_by' => trim((string) ($file['last_touched_by']['handle'] ?? '')) ?: null,
        ];
    }

    /** The picture at an address Figma gave for a frame, or null when it can't be fetched or is too large. */
    public function download(string $url): ?string
    {
        // Figma's answer decides this address, so it may only be a plain https fetch: no other scheme and no redirects.
        if (! str_starts_with($url, 'https://')) {
            return null;
        }

        $response = Http::timeout(20)->withOptions(['allow_redirects' => false, 'stream' => true])->get($url);

        return $response->successful() ? $this->body($response, self::MAX_IMAGE_BYTES) : null;
    }

    /** @param  array<string, mixed>  $query */
    private function read(FigmaConnection $connection, string $path, array $query, int $timeout = 20): Response
    {
        if ($connection->isPaused()) {
            throw new FigmaPaused($connection->paused_until);
        }

        try {
            return $this->send($connection, $path, $query, $timeout);
        } catch (FigmaPaused $e) {
            $connection->update(['paused_until' => $e->until]);

            throw $e;
        }
    }

    /** @param  array<string, mixed>  $query */
    private function send(FigmaConnection $connection, string $path, array $query, int $timeout): Response
    {
        if ($connection->expires_at->isBefore(now()->addMinutes(5))) {
            $this->refresh($connection);
        }

        for ($attempt = 1; ; $attempt++) {
            $response = Http::baseUrl($this->api())->withToken($connection->access_token)->acceptJson()
                ->withOptions(['stream' => true])->timeout($timeout)->get($path, $query);

            if ($response->successful()) {
                return $response;
            }

            if ($response->status() === 429) {
                throw new FigmaPaused(now()->addSeconds(max(60, (int) $response->header('Retry-After'))));
            }

            // Figma answers 403 both for a sign-in that has ended and for a file the person can't open; only its words tell them apart.
            $signIn = $response->status() === 401 || ($response->status() === 403 && preg_match('/token|scope|auth/i', (string) ($response->json('err') ?? $response->json('message'))));

            if ($signIn && $attempt === 1) {
                $this->refresh($connection);

                continue;
            }

            throw match (true) {
                $signIn => new FigmaNeedsReconnect,
                in_array($response->status(), [403, 404], true) => new FigmaNoAccess,
                default => new RequestException($response),
            };
        }
    }

    private function refresh(FigmaConnection $connection): void
    {
        $used = $connection->access_token;

        // Figma keeps one working token per person for each app, so a second refresh would end the first one's.
        DB::transaction(function () use ($connection, $used): void {
            $fresh = FigmaConnection::whereKey($connection->id)->lockForUpdate()->first() ?? throw new FigmaNeedsReconnect;

            if ($fresh->access_token === $used) {
                $body = $this->tokenRequest('/v1/oauth/refresh', ['refresh_token' => $fresh->refresh_token]);
                $fresh->update([
                    'access_token' => (string) $body['access_token'],
                    // The refresh token stays good, but keep a new one if Figma ever sends it.
                    'refresh_token' => (string) ($body['refresh_token'] ?? $fresh->refresh_token),
                    'expires_at' => now()->addSeconds((int) ($body['expires_in'] ?? 0)),
                ]);
            }

            $connection->setRawAttributes($fresh->getAttributes(), true);
        });
    }

    /**
     * @param  array<string, string>  $params
     * @return array<string, mixed>
     */
    private function tokenRequest(string $path, array $params): array
    {
        $response = Http::baseUrl($this->api())->asForm()->acceptJson()->timeout(15)
            ->withBasicAuth((string) config('services.figma.client_id'), (string) config('services.figma.client_secret'))
            ->post($path, $params);

        if (in_array($response->status(), [400, 401, 403, 404], true)) {
            throw new FigmaNeedsReconnect('Figma did not accept the sign-in. Connect Figma again.');
        }

        $body = $response->throw()->json();

        return empty($body['access_token']) ? throw new FigmaNeedsReconnect('Figma did not finish the sign-in. Please try again.') : $body;
    }

    /** Reads an answer up to a limit, so an enormous one is never held in memory. */
    private function body(Response $response, int $limit): ?string
    {
        $stream = $response->toPsrResponse()->getBody();
        $body = '';

        while (! $stream->eof()) {
            $body .= $stream->read(65536);

            if (strlen($body) > $limit) {
                return null;
            }
        }

        return $body;
    }

    private function api(): string
    {
        return rtrim(config('services.figma.api_url'), '/');
    }
}
