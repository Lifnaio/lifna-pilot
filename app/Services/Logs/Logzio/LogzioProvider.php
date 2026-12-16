<?php

namespace App\Services\Logs\Logzio;

use App\Models\LogConnection;
use App\Services\Logs\LogCredentialRejected;
use App\Services\Logs\LogEntry;
use App\Services\Logs\LogProvider;
use App\Services\Logs\LogQueryRejected;
use App\Services\Logs\LogsUnavailable;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Logz.io's Search API. Pilot only ever calls POST /v1/search. Logz.io API tokens can't be limited to
 * reading, so docs/logs.md asks teams to make one in a sub account that holds only the site's logs.
 */
class LogzioProvider implements LogProvider
{
    // Pinned, not configurable, so a changed setting can't send a team's token to another host.
    public const HOSTS = [
        'us' => 'https://api.logz.io',
        'eu' => 'https://api-eu.logz.io',
        'uk' => 'https://api-uk.logz.io',
        'ca' => 'https://api-ca.logz.io',
        'au' => 'https://api-au.logz.io',
    ];

    // Only these fields are asked for, so request headers, user ids and the like stay in Logz.io.
    private const LEVEL_FIELDS = ['log_level', 'level', 'severity', 'level_name'];

    public function key(): string
    {
        return 'logzio';
    }

    public function name(): string
    {
        return 'Logz.io';
    }

    public function regions(): array
    {
        return [
            'us' => 'United States (app.logz.io)',
            'eu' => 'Europe, Frankfurt (app-eu.logz.io)',
            'uk' => 'United Kingdom, London (app-uk.logz.io)',
            'ca' => 'Canada (app-ca.logz.io)',
            'au' => 'Australia (app-au.logz.io)',
        ];
    }

    public function verify(string $region, #[\SensitiveParameter] string $credential): void
    {
        $this->post($region, $credential, ['size' => 0, 'query' => ['match_all' => new \stdClass]]);
    }

    public function search(LogConnection $connection, string $scope, ?string $errors, ?string $text, int $hours, int $limit): array
    {
        // Each filter is its own clause, so neither the free text nor one filter can widen another.
        $filter = [
            $this->queryString($scope),
            ['range' => ['@timestamp' => ['gte' => 'now-'.max(1, min(48, $hours)).'h', 'lte' => 'now']]],
        ];

        if ($errors !== null && trim($errors) !== '') {
            $filter[] = $this->queryString($errors);
        }

        $bool = ['filter' => $filter];

        if ($text !== null && trim($text) !== '') {
            $bool['must'] = [['simple_query_string' => ['query' => $text, 'fields' => ['message'], 'default_operator' => 'and']]];
        }

        $body = $this->post($connection->region, $connection->credential, [
            'size' => max(1, min(100, $limit)),
            'sort' => [['@timestamp' => ['order' => 'desc']]],
            '_source' => ['includes' => ['@timestamp', 'message', ...self::LEVEL_FIELDS]],
            'query' => ['bool' => $bool],
        ]);

        return collect($body['hits']['hits'] ?? [])
            ->map(fn ($hit) => is_array($hit['_source'] ?? null) ? $this->entry($hit['_source']) : null)
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Logz.io refuses a query_string search unless it explicitly turns leading wildcards off, even
     * when the query has none. Lenient, because a level field often holds numbers in one site's logs
     * (Drupal's severity 0 to 7) and words in another's, and level:error on a number field is
     * otherwise a 400 for the whole search rather than simply no match.
     *
     * @return array<string, mixed>
     */
    private function queryString(string $query): array
    {
        return ['query_string' => ['query' => $query, 'allow_leading_wildcard' => false, 'lenient' => true]];
    }

    /** @param  array<string, mixed>  $source */
    private function entry(array $source): ?LogEntry
    {
        $message = $source['message'] ?? null;

        if (! is_string($message) || trim($message) === '') {
            return null;
        }

        $level = collect(self::LEVEL_FIELDS)->map(fn ($field) => $source[$field] ?? null)->first(fn ($value) => is_string($value) || is_int($value));

        try {
            $at = is_string($source['@timestamp'] ?? null) ? CarbonImmutable::parse($source['@timestamp']) : null;
        } catch (Throwable) {
            $at = null;
        }

        return new LogEntry($at, $level === null ? null : mb_substr((string) $level, 0, 20), $message);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function post(string $region, #[\SensitiveParameter] string $credential, array $query): array
    {
        $host = self::HOSTS[$region] ?? throw new LogsUnavailable('Unknown Logz.io region.');

        try {
            $response = Http::baseUrl($host)
                ->withHeaders(['X-API-TOKEN' => $credential, 'Accept-Encoding' => 'gzip'])
                ->acceptJson()
                ->withoutRedirecting()
                ->timeout(15)
                ->post('/v1/search', $query);
        } catch (ConnectionException) {
            throw new LogsUnavailable('Logz.io could not be reached.');
        }

        return $this->body($response);
    }

    /** Logz.io's own explanation of a refused search, kept short and plain so it can be shown in a form. */
    private function reason(Response $response): string
    {
        $json = $response->json();
        $reason = is_array($json) ? ($json['message'] ?? $json['errorMessage'] ?? $json['error'] ?? null) : null;
        $reason = is_string($reason) ? $reason : $response->body();
        $reason = trim(preg_replace('/\s+/', ' ', preg_replace('/[\x00-\x1F\x7F]/u', ' ', $reason) ?? '') ?? '');

        return mb_substr($reason, 0, 200);
    }

    /** @return array<string, mixed> */
    private function body(Response $response): array
    {
        return match (true) {
            in_array($response->status(), [401, 403], true) => throw new LogCredentialRejected('Logz.io rejected the API token.'),
            $response->status() === 400 => throw new LogQueryRejected($this->reason($response)),
            $response->failed() || $response->redirect() => throw new LogsUnavailable('Logz.io returned an error ('.$response->status().').'),
            default => (array) $response->json(),
        };
    }
}
