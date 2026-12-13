<?php

namespace App\Services\Jira;

use App\Models\JiraConnection;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Atlassian OAuth 2.0 (3LO) and the few Jira Cloud REST calls Pilot needs. Every call runs as the
 * signed-in person, so Jira's own permissions decide which tickets they can see.
 */
class JiraClient
{
    public const SCOPES = ['read:jira-work', 'write:jira-work', 'offline_access'];

    private const ISSUE_FIELDS = ['summary', 'status', 'issuetype', 'assignee', 'reporter', 'project', 'updated', 'priority', 'labels'];

    public function isConfigured(): bool
    {
        return filled(config('services.atlassian.client_id')) && filled(config('services.atlassian.client_secret'));
    }

    public function authorizeUrl(string $state): string
    {
        return rtrim(config('services.atlassian.auth_url'), '/').'/authorize?'.http_build_query([
            'audience' => 'api.atlassian.com',
            'client_id' => config('services.atlassian.client_id'),
            'scope' => implode(' ', self::SCOPES),
            'redirect_uri' => route('jira.callback'),
            'state' => $state,
            'response_type' => 'code',
            'prompt' => 'consent',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array{access_token: string, refresh_token: string, expires_in: int} */
    public function exchangeCode(string $code): array
    {
        return $this->tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => route('jira.callback'),
        ]);
    }

    /**
     * The Jira sites this sign-in may read.
     *
     * @return list<array{id: string, url: string, name: string}>
     */
    public function sites(string $accessToken): array
    {
        return collect($this->api($accessToken)->get('/oauth/token/accessible-resources')->throw()->json())
            ->filter(fn (array $site) => in_array('read:jira-work', $site['scopes'] ?? [], true) && str_starts_with((string) ($site['url'] ?? ''), 'https://'))
            ->map(fn (array $site) => ['id' => (string) $site['id'], 'url' => rtrim($site['url'], '/'), 'name' => (string) $site['name']])
            ->values()
            ->all();
    }

    /**
     * @return array{issues: list<array<string, mixed>>, next: ?string}
     */
    public function search(JiraConnection $connection, string $cloudId, string $jql, ?string $nextPageToken = null): array
    {
        $body = $this->site($connection, $cloudId)
            ->post('/rest/api/3/search/jql', array_filter([
                'jql' => $jql,
                'fields' => self::ISSUE_FIELDS,
                'maxResults' => 50,
                'nextPageToken' => $nextPageToken,
            ]))
            ->throw()
            ->json();

        return [
            'issues' => array_map(fn (array $issue) => $this->summary($issue), $body['issues'] ?? []),
            'next' => ($body['isLast'] ?? true) ? null : ($body['nextPageToken'] ?? null),
        ];
    }

    /** @return array<string, mixed>|null */
    public function issue(JiraConnection $connection, string $cloudId, string $key): ?array
    {
        $response = $this->site($connection, $cloudId)
            ->get('/rest/api/3/issue/'.rawurlencode($key), ['fields' => implode(',', [...self::ISSUE_FIELDS, 'description'])]);

        if ($response->status() === 404) {
            return null;
        }

        $issue = $response->throw()->json();

        return [...$this->summary($issue), 'description' => $this->adfToText($issue['fields']['description'] ?? null)];
    }

    /** @return list<array{key: string, name: string}> */
    public function projects(JiraConnection $connection, string $cloudId): array
    {
        $projects = [];
        $startAt = 0;

        // Five pages of 100 covers any realistic team without letting a huge site stall the page.
        for ($i = 0; $i < 5; $i++) {
            $body = $this->site($connection, $cloudId)
                ->get('/rest/api/3/project/search', ['startAt' => $startAt, 'maxResults' => 100, 'orderBy' => 'name'])
                ->throw()
                ->json();

            foreach ($body['values'] ?? [] as $project) {
                if (isset($project['key'], $project['name'])) {
                    $projects[] = ['key' => (string) $project['key'], 'name' => (string) $project['name']];
                }
            }

            if ($body['isLast'] ?? true) {
                break;
            }
            $startAt += 100;
        }

        return $projects;
    }

    /**
     * Every status used by any issue type in the project, once each, grouped by category: to do, in progress, done.
     *
     * @return list<array{id: string, name: string, category: string}>
     */
    public function statuses(JiraConnection $connection, string $cloudId, string $projectKey): array
    {
        $response = $this->site($connection, $cloudId)->get('/rest/api/3/project/'.rawurlencode($projectKey).'/statuses');

        if ($response->status() === 404) {
            return [];
        }

        $statuses = [];

        foreach ($response->throw()->json() ?? [] as $issueType) {
            foreach ($issueType['statuses'] ?? [] as $status) {
                if (isset($status['id'], $status['name'])) {
                    $statuses[(string) $status['id']] = [
                        'id' => (string) $status['id'],
                        'name' => (string) $status['name'],
                        'category' => (string) ($status['statusCategory']['key'] ?? ''),
                    ];
                }
            }
        }

        $order = ['new' => 0, 'indeterminate' => 1, 'done' => 2];
        // Stable sort: within a category, statuses keep the order Jira lists them in, which follows the workflow.
        usort($statuses, fn (array $a, array $b) => ($order[$a['category']] ?? 3) <=> ($order[$b['category']] ?? 3));

        return $statuses;
    }

    /**
     * Posts as the signed-in person. Marked internal, so on a service desk customers never see a comment their agent didn't mean to share.
     *
     * @return string the new comment's id
     */
    public function addComment(JiraConnection $connection, string $cloudId, string $key, string $text): string
    {
        return (string) $this->site($connection, $cloudId)
            ->post('/rest/api/3/issue/'.rawurlencode($key).'/comment', [
                'body' => $this->textToAdf($text),
                'properties' => [['key' => 'sd.public.comment', 'value' => ['internal' => true]]],
            ])
            ->throw()
            ->json('id');
    }

    /** Plain text to Atlassian Document Format: blank lines split paragraphs, single newlines become line breaks. */
    public function textToAdf(string $text): array
    {
        $paragraphs = [];

        foreach (preg_split('/\R{2,}/', trim($text)) as $block) {
            $content = [];

            foreach (preg_split('/\R/', $block) as $i => $line) {
                if ($i > 0) {
                    $content[] = ['type' => 'hardBreak'];
                }
                if ($line !== '') {
                    $content[] = ['type' => 'text', 'text' => $line];
                }
            }

            $paragraphs[] = ['type' => 'paragraph', 'content' => $content];
        }

        return ['type' => 'doc', 'version' => 1, 'content' => $paragraphs];
    }

    /** Atlassian Document Format to plain text, keeping paragraphs, lists and code readable. */
    public function adfToText(mixed $node): string
    {
        if (! is_array($node)) {
            return is_string($node) ? $node : '';
        }

        $type = $node['type'] ?? null;
        $children = fn (string $glue = '') => implode($glue, array_map(fn ($child) => $this->adfToText($child), $node['content'] ?? []));

        $text = match ($type) {
            'text' => (string) ($node['text'] ?? ''),
            'hardBreak' => "\n",
            'mention' => (string) ($node['attrs']['text'] ?? ''),
            'emoji' => (string) ($node['attrs']['text'] ?? $node['attrs']['shortName'] ?? ''),
            'inlineCard', 'blockCard' => (string) ($node['attrs']['url'] ?? ''),
            'paragraph', 'heading', 'blockquote', 'panel' => $children()."\n\n",
            'codeBlock' => "```\n".$children()."\n```\n\n",
            'bulletList', 'orderedList' => $children()."\n",
            'listItem' => '- '.trim($children())."\n",
            'rule' => "---\n\n",
            'tableRow' => '| '.implode(' | ', array_map(fn ($cell) => trim($this->adfToText($cell)), $node['content'] ?? []))." |\n",
            'table' => $children()."\n",
            default => $children(),
        };

        return $type === 'doc' ? trim(preg_replace("/\n{3,}/", "\n\n", $text)) : $text;
    }

    /** A current access token, refreshing it first when it is about to expire. */
    public function token(JiraConnection $connection): string
    {
        if ($connection->expires_at->isAfter(now()->addMinute())) {
            return $connection->access_token;
        }

        // Atlassian rotates refresh tokens, so two requests refreshing at once must not both use the old one.
        return DB::transaction(function () use ($connection): string {
            $fresh = JiraConnection::whereKey($connection->id)->lockForUpdate()->first() ?? throw new JiraNeedsReconnect('Connect your Atlassian account again.');

            if ($fresh->expires_at->isAfter(now()->addMinute())) {
                $connection->setRawAttributes($fresh->getAttributes(), true);

                return $fresh->access_token;
            }

            $tokens = $this->tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $fresh->refresh_token]);
            $fresh->update([
                'access_token' => $tokens['access_token'],
                'refresh_token' => $tokens['refresh_token'],
                'expires_at' => now()->addSeconds($tokens['expires_in']),
            ]);
            $connection->setRawAttributes($fresh->getAttributes(), true);

            return $tokens['access_token'];
        });
    }

    /** @return array{access_token: string, refresh_token: string, expires_in: int} */
    private function tokenRequest(array $params): array
    {
        $response = Http::asJson()->acceptJson()->timeout(15)
            ->post(rtrim(config('services.atlassian.auth_url'), '/').'/oauth/token', [
                ...$params,
                'client_id' => config('services.atlassian.client_id'),
                'client_secret' => config('services.atlassian.client_secret'),
            ]);

        if (in_array($response->status(), [400, 401, 403], true)) {
            throw new JiraNeedsReconnect('Atlassian did not accept the sign-in. Connect your Atlassian account again.');
        }

        $body = $response->throw()->json();

        if (empty($body['access_token']) || empty($body['refresh_token'])) {
            throw new JiraNeedsReconnect('Atlassian did not return a long-lived sign-in. Connect your Atlassian account again.');
        }

        return [
            'access_token' => (string) $body['access_token'],
            'refresh_token' => (string) $body['refresh_token'],
            'expires_in' => (int) ($body['expires_in'] ?? 3600),
        ];
    }

    private function api(string $accessToken): PendingRequest
    {
        return Http::baseUrl(rtrim(config('services.atlassian.api_url'), '/'))
            ->withToken($accessToken)->acceptJson()->timeout(20);
    }

    private function site(JiraConnection $connection, string $cloudId): PendingRequest
    {
        return Http::baseUrl(rtrim(config('services.atlassian.api_url'), '/').'/ex/jira/'.rawurlencode($cloudId))
            ->withToken($this->token($connection))->acceptJson()->asJson()->timeout(20);
    }

    /** @param  array<string, mixed>  $issue */
    private function summary(array $issue): array
    {
        $fields = $issue['fields'] ?? [];

        return [
            'key' => (string) $issue['key'],
            'summary' => (string) ($fields['summary'] ?? ''),
            'status' => (string) ($fields['status']['name'] ?? ''),
            'status_category' => (string) ($fields['status']['statusCategory']['key'] ?? ''),
            'type' => (string) ($fields['issuetype']['name'] ?? ''),
            'project' => (string) ($fields['project']['key'] ?? ''),
            'assignee' => $fields['assignee']['displayName'] ?? null,
            'reporter' => $fields['reporter']['displayName'] ?? null,
            'priority' => $fields['priority']['name'] ?? null,
            'labels' => array_values(array_filter($fields['labels'] ?? [], 'is_string')),
            'updated' => $fields['updated'] ?? null,
        ];
    }
}
