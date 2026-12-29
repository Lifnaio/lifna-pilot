<?php

namespace App\Services\Jira;

use App\Models\JiraAppInstallation;
use App\Models\JiraConnection;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Atlassian OAuth 2.0 (3LO) and the few Jira Cloud REST calls Pilot needs. Calls run as a person's own sign-in,
 * or as the Pilot app where a team turned it on, so Jira's own permissions decide what each can see and change.
 */
class JiraClient
{
    public const SCOPES = ['read:jira-work', 'write:jira-work', 'offline_access'];

    /** Set on every comment Pilot posts, so comments coming back from Jira can tell Pilot's own apart from people's. */
    public const PILOT_COMMENT_PROPERTY = 'lifna.pilot';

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
    public function search(JiraConnection|JiraAppInstallation $connection, string $cloudId, string $jql, ?string $nextPageToken = null): array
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
    public function issue(JiraConnection|JiraAppInstallation $connection, string $cloudId, string $key): ?array
    {
        $response = $this->site($connection, $cloudId)
            ->get('/rest/api/3/issue/'.rawurlencode($key), ['fields' => implode(',', [...self::ISSUE_FIELDS, 'description', 'attachment'])]);

        if ($response->status() === 404) {
            return null;
        }

        $issue = $response->throw()->json();
        $description = $issue['fields']['description'] ?? null;

        return [
            ...$this->summary($issue),
            'description' => $this->adfToText($description),
            'attachments' => $this->attachments($issue['fields']['attachment'] ?? []),
            'links' => $this->links($description),
        ];
    }

    /**
     * Downloads one attachment, refusing anything over $maxBytes before or while it arrives, so a huge
     * file can't fill memory. Returns null when it is gone or this person can't see it.
     */
    public function attachmentContent(JiraConnection|JiraAppInstallation $connection, string $cloudId, string $id, int $maxBytes): ?string
    {
        if (! preg_match('/^[0-9]{1,18}$/', $id)) {
            return null;
        }

        // Jira redirects to Atlassian's media service with a short-lived signed link; the bearer token isn't forwarded across hosts.
        $response = $this->site($connection, $cloudId)->timeout(30)
            ->withOptions(['stream' => true, 'allow_redirects' => ['max' => 3, 'protocols' => ['https']]])
            ->accept('*/*')
            ->get('/rest/api/3/attachment/content/'.$id);

        if (in_array($response->status(), [403, 404], true)) {
            return null;
        }

        $response->throw();
        $declared = (int) ($response->header('Content-Length') ?: 0);

        if ($declared > $maxBytes) {
            throw new AttachmentTooLarge;
        }

        $stream = $response->toPsrResponse()->getBody();
        $body = '';

        while (! $stream->eof()) {
            $body .= $stream->read(65536);

            if (strlen($body) > $maxBytes) {
                $stream->close();

                throw new AttachmentTooLarge;
            }
        }

        return $body;
    }

    /** @return list<array{key: string, name: string}> */
    public function projects(JiraConnection|JiraAppInstallation $connection, string $cloudId): array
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
    public function statuses(JiraConnection|JiraAppInstallation $connection, string $cloudId, string $projectKey): array
    {
        $response = $this->site($connection, $cloudId)->get('/rest/api/3/project/'.rawurlencode($projectKey).'/statuses');

        return $this->readStatuses($response);
    }

    /**
     * The same for many Jira projects, asked at once so a page about fifty of them doesn't wait for one after another.
     * One that can't be read is left out.
     *
     * @param  list<string>  $projectKeys
     * @return array<string, list<array{id: string, name: string, category: string}>>
     */
    public function statusesOfEach(JiraConnection|JiraAppInstallation $connection, string $cloudId, array $projectKeys): array
    {
        $statuses = [];
        $token = $this->token($connection);

        // Ten at a time, well inside what Jira allows.
        foreach (array_chunk($projectKeys, 10) as $keys) {
            $responses = Http::pool(fn (Pool $pool) => array_map(fn (string $key) => $pool->as($key)
                ->baseUrl(rtrim(config('services.atlassian.api_url'), '/').'/ex/jira/'.rawurlencode($cloudId))
                ->withToken($token)->acceptJson()->timeout(20)->get('/rest/api/3/project/'.rawurlencode($key).'/statuses'), $keys));

            foreach ($responses as $key => $response) {
                if ($response instanceof Response && ($response->successful() || $response->status() === 404)) {
                    $statuses[$key] = $this->readStatuses($response);
                }
            }
        }

        return $statuses;
    }

    /** @return list<array{id: string, name: string, category: string}> to do first, done last */
    private function readStatuses(Response $response): array
    {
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
     * Posts as the given person, or as the Pilot app. Marked internal, so on a service desk customers never see a comment their agent didn't mean to share.
     *
     * @param  ?string  $token  kept on the comment, where only apps see it, so findComment() can tell whether it arrived
     * @return string the new comment's id
     */
    public function addComment(JiraConnection|JiraAppInstallation $connection, string $cloudId, string $key, string $text, ?string $token = null): string
    {
        return (string) $this->site($connection, $cloudId)
            ->post('/rest/api/3/issue/'.rawurlencode($key).'/comment', [
                'body' => $this->textToAdf($text),
                'properties' => [
                    ['key' => 'sd.public.comment', 'value' => ['internal' => true]],
                    ['key' => self::PILOT_COMMENT_PROPERTY, 'value' => ['posted' => true, ...($token !== null ? ['delivery' => $token] : [])]],
                ],
            ])
            ->throw()
            ->json('id');
    }

    /**
     * Opens a ticket as the given person, or as the Pilot app, and returns its key. Only fields that were set are sent,
     * so a project without priorities or with required custom fields answers with Jira's own error. Without an issue
     * type it uses the project's Task type when it has one, then Story, then its first type that isn't a sub-task,
     * since each project names its own.
     *
     * @param  array{project: string, issue_type?: ?string, summary: string, description: string, labels?: list<string>, priority?: ?string, assignee?: ?string}  $ticket
     * @return string the new ticket's key
     */
    public function createIssue(JiraConnection|JiraAppInstallation $connection, string $cloudId, array $ticket): string
    {
        $issueType = filled($ticket['issue_type'] ?? null)
            ? ['name' => $ticket['issue_type']]
            : ['id' => $this->defaultIssueTypeId($connection, $cloudId, $ticket['project'])];

        return (string) $this->site($connection, $cloudId)
            ->post('/rest/api/3/issue', ['fields' => array_filter([
                'project' => ['key' => $ticket['project']],
                'issuetype' => $issueType,
                'summary' => mb_substr($ticket['summary'], 0, 250),
                'description' => $this->textToAdf($ticket['description']),
                'labels' => array_values($ticket['labels'] ?? []),
                'priority' => filled($ticket['priority'] ?? null) ? ['name' => $ticket['priority']] : null,
                'assignee' => filled($ticket['assignee'] ?? null) ? ['accountId' => $ticket['assignee']] : null,
            ], fn ($value) => $value !== null && $value !== [])])
            ->throw()
            ->json('key');
    }

    /** The project's Task type, then Story, then its first type that isn't a sub-task. */
    private function defaultIssueTypeId(JiraConnection|JiraAppInstallation $connection, string $cloudId, string $projectKey): string
    {
        $body = $this->site($connection, $cloudId)
            ->get('/rest/api/3/issue/createmeta/'.rawurlencode($projectKey).'/issuetypes', ['maxResults' => 50])
            ->throw()
            ->json();
        $types = collect($body['issueTypes'] ?? $body['values'] ?? [])->reject(fn ($type) => ! is_array($type) || ! empty($type['subtask']));
        $type = $types->first(fn ($type) => strcasecmp((string) ($type['name'] ?? ''), 'Task') === 0)
            ?? $types->first(fn ($type) => strcasecmp((string) ($type['name'] ?? ''), 'Story') === 0)
            ?? $types->first();

        if (! $type || ! isset($type['id'])) {
            throw new RuntimeException("The {$projectKey} Jira project has no ticket type Pilot can create.");
        }

        return (string) $type['id'];
    }

    /**
     * The ticket's latest comments, oldest first, or null when the ticket is gone or this person can't see it.
     *
     * @return list<array{id: string, author: string, author_id: ?string, author_email: ?string, created: string, body: string, from_pilot: bool}>|null
     */
    public function comments(JiraConnection|JiraAppInstallation $connection, string $cloudId, string $key, int $max = 50): ?array
    {
        $response = $this->site($connection, $cloudId)
            ->get('/rest/api/3/issue/'.rawurlencode($key).'/comment', ['orderBy' => '-created', 'maxResults' => $max, 'expand' => 'properties']);

        if ($response->status() === 404) {
            return null;
        }

        $comments = array_map(fn (array $comment) => [
            'id' => (string) $comment['id'],
            'author' => (string) ($comment['author']['displayName'] ?? 'Someone'),
            'author_id' => $comment['author']['accountId'] ?? null,
            // Left out by Jira when its owner hides it.
            'author_email' => $comment['author']['emailAddress'] ?? null,
            'created' => (string) ($comment['created'] ?? ''),
            'body' => $this->adfToText($comment['body'] ?? null),
            'from_pilot' => collect($comment['properties'] ?? [])->contains(fn ($property) => ($property['key'] ?? null) === self::PILOT_COMMENT_PROPERTY),
        ], array_filter($response->throw()->json('comments') ?? [], fn ($comment) => isset($comment['id'])));

        return array_reverse(array_values($comments));
    }

    /**
     * The id of the comment addComment() left this token on, looking no further back than $since. Null means it isn't
     * on the ticket; when that can't be established it throws, because "not there" is what lets Pilot post again.
     */
    public function findComment(JiraConnection|JiraAppInstallation $connection, string $cloudId, string $key, string $token, CarbonInterface $since): ?string
    {
        // Jira's clock and Pilot's can differ.
        $since = $since->copy()->subMinutes(10);
        $startAt = 0;

        do {
            $body = $this->site($connection, $cloudId)
                ->get('/rest/api/3/issue/'.rawurlencode($key).'/comment', ['orderBy' => '-created', 'startAt' => $startAt, 'maxResults' => 100, 'expand' => 'properties'])
                ->throw()->json();
            $comments = $body['comments'] ?? throw new RuntimeException('Jira returned no list of comments.');

            foreach ($comments as $comment) {
                if (isset($comment['created']) && Carbon::parse($comment['created'])->isBefore($since)) {
                    return null;
                }

                if ($this->deliveryToken($connection, $cloudId, $comment) === $token) {
                    return (string) $comment['id'];
                }
            }

            $startAt += count($comments);
        } while ($comments !== [] && $startAt < (int) ($body['total'] ?? 0));

        return null;
    }

    /** @param  array<string, mixed>  $comment */
    private function deliveryToken(JiraConnection|JiraAppInstallation $connection, string $cloudId, array $comment): ?string
    {
        if (isset($comment['properties'])) {
            return collect($comment['properties'])->firstWhere('key', self::PILOT_COMMENT_PROPERTY)['value']['delivery'] ?? null;
        }

        // Jira doesn't promise properties in a list of comments, so one without them is asked for its own.
        $response = $this->site($connection, $cloudId)->get('/rest/api/3/comment/'.rawurlencode((string) $comment['id']).'/properties/'.self::PILOT_COMMENT_PROPERTY);

        return $response->status() === 404 ? null : $response->throw()->json('value.delivery');
    }

    /** Adds a label as the signed-in person, leaving the ticket's other labels alone. */
    public function addLabel(JiraConnection|JiraAppInstallation $connection, string $cloudId, string $key, string $label): void
    {
        $this->site($connection, $cloudId)
            ->put('/rest/api/3/issue/'.rawurlencode($key), ['update' => ['labels' => [['add' => $label]]]])
            ->throw();
    }

    /**
     * The ticket's current status, its category (new, indeterminate or done) and who it is assigned to, or null
     * when the ticket is gone or this person can't see it. Jira leaves out the assignee's email when their profile
     * hides it.
     *
     * @return array{id: string, name: string, category: string, assignee: ?array{name: string, email: ?string}}|null
     */
    public function status(JiraConnection|JiraAppInstallation $connection, string $cloudId, string $key): ?array
    {
        $response = $this->site($connection, $cloudId)->get('/rest/api/3/issue/'.rawurlencode($key), ['fields' => 'status,assignee']);

        if ($response->status() === 404) {
            return null;
        }

        $fields = $response->throw()->json('fields');
        $status = $fields['status'] ?? null;
        $assignee = $fields['assignee'] ?? null;

        return isset($status['id']) ? [
            'id' => (string) $status['id'],
            'name' => (string) ($status['name'] ?? ''),
            'category' => (string) ($status['statusCategory']['key'] ?? ''),
            'assignee' => isset($assignee['displayName']) ? [
                'name' => (string) $assignee['displayName'],
                'email' => filled($assignee['emailAddress'] ?? null) ? (string) $assignee['emailAddress'] : null,
            ] : null,
        ] : null;
    }

    /**
     * The moves Jira's workflow allows this person from the ticket's current status.
     *
     * @return list<array{id: string, to: string, to_name: string}>
     */
    public function transitions(JiraConnection|JiraAppInstallation $connection, string $cloudId, string $key): array
    {
        $body = $this->site($connection, $cloudId)->get('/rest/api/3/issue/'.rawurlencode($key).'/transitions')->throw()->json();

        return array_values(array_map(fn (array $transition) => [
            'id' => (string) $transition['id'],
            'to' => (string) $transition['to']['id'],
            'to_name' => (string) ($transition['to']['name'] ?? ''),
        ], array_filter($body['transitions'] ?? [], fn ($transition) => isset($transition['id'], $transition['to']['id']))));
    }

    public function transition(JiraConnection|JiraAppInstallation $connection, string $cloudId, string $key, string $transitionId): void
    {
        $this->site($connection, $cloudId)
            ->post('/rest/api/3/issue/'.rawurlencode($key).'/transitions', ['transition' => ['id' => $transitionId]])
            ->throw();
    }

    /** Gives the ticket to someone by their Atlassian account id. Needs Jira's "Assign issues" permission, not "Edit issues". */
    public function assignTo(JiraConnection|JiraAppInstallation $connection, string $cloudId, string $key, string $accountId): void
    {
        $this->site($connection, $cloudId)
            ->put('/rest/api/3/issue/'.rawurlencode($key).'/assignee', ['accountId' => $accountId])
            ->throw();
    }

    /**
     * The Atlassian account id behind this sign-in, read from a ticket they are assigned to or reported, because asking
     * Jira directly needs the read:jira-user scope. Null when they have neither.
     */
    public function ownAccountId(JiraConnection $connection, string $cloudId): ?string
    {
        foreach (['assignee', 'reporter'] as $field) {
            $id = $this->site($connection, $cloudId)
                ->post('/rest/api/3/search/jql', ['jql' => "{$field} = currentUser()", 'fields' => [$field], 'maxResults' => 1])
                ->throw()
                ->json("issues.0.fields.{$field}.accountId");

            if (filled($id)) {
                return (string) $id;
            }
        }

        return null;
    }

    /**
     * The people on a Jira project's 100 most recently updated tickets, once each, with the latest ticket each was on.
     * Jira leaves out an email its owner hides.
     *
     * @return list<array{id: string, name: string, email: ?string, on: string, as: 'assignee'|'reporter', updated: ?string}>
     */
    public function peopleOn(JiraConnection|JiraAppInstallation $connection, string $cloudId, string $projectKey): array
    {
        $issues = $this->site($connection, $cloudId)
            ->post('/rest/api/3/search/jql', ['jql' => 'project = "'.addcslashes($projectKey, '"\\').'" ORDER BY updated DESC', 'fields' => ['assignee', 'reporter', 'updated'], 'maxResults' => 100])
            ->throw()
            ->json('issues') ?? [];

        return collect($issues)
            ->flatMap(fn (array $issue) => array_map(fn (string $as) => [
                'person' => $issue['fields'][$as] ?? null, 'on' => (string) ($issue['key'] ?? ''), 'as' => $as, 'updated' => $issue['fields']['updated'] ?? null,
            ], ['assignee', 'reporter']))
            // Apps and service desk customers have accounts too, but can't be given a ticket.
            ->filter(fn (array $seen) => isset($seen['person']['accountId'], $seen['person']['displayName']) && ($seen['person']['accountType'] ?? 'atlassian') === 'atlassian' && ($seen['person']['active'] ?? true))
            ->unique('person.accountId')
            ->map(fn (array $seen) => [
                'id' => (string) $seen['person']['accountId'], 'name' => (string) $seen['person']['displayName'],
                'email' => filled($seen['person']['emailAddress'] ?? null) ? (string) $seen['person']['emailAddress'] : null,
                'on' => $seen['on'], 'as' => $seen['as'], 'updated' => $seen['updated'],
            ])
            ->values()->all();
    }

    /** True when this sign-in is a Jira admin on the site, the same people who can install apps there. */
    public function isAdmin(JiraConnection $connection, string $cloudId): bool
    {
        return (bool) $this->site($connection, $cloudId)
            ->get('/rest/api/3/mypermissions', ['permissions' => 'ADMINISTER'])
            ->throw()
            ->json('permissions.ADMINISTER.havePermission');
    }

    /** Plans and replies are written in Markdown, which Jira only shows as formatting once it is Atlassian Document Format. */
    public function textToAdf(string $text): array
    {
        return (new JiraMarkdown)->toAdf($text);
    }

    /** Atlassian Document Format to plain text, keeping headings, paragraphs, lists and code readable as Markdown. */
    public function adfToText(mixed $node): string
    {
        if (! is_array($node)) {
            return is_string($node) ? $node : '';
        }

        $type = $node['type'] ?? null;
        $children = fn (string $glue = '') => implode($glue, array_map(fn ($child) => $this->adfToText($child), $node['content'] ?? []));

        $text = match ($type) {
            'hardBreak' => "\n",
            'text' => $this->linkedText($node),
            'mention' => (string) ($node['attrs']['text'] ?? ''),
            'emoji' => (string) ($node['attrs']['text'] ?? $node['attrs']['shortName'] ?? ''),
            'inlineCard', 'blockCard', 'embedCard' => (string) ($node['attrs']['url'] ?? ''),
            // Pictures and files pasted into the description; their contents are in the ticket's attachments.
            'media', 'mediaInline' => '[Attached file'.(filled($node['attrs']['alt'] ?? null) ? ': '.$node['attrs']['alt'] : '').']',
            'mediaSingle', 'mediaGroup' => $children(' ')."\n\n",
            'heading' => str_repeat('#', min(max((int) ($node['attrs']['level'] ?? 3), 1), 6)).' '.trim($children())."\n\n",
            'paragraph', 'blockquote', 'panel' => $children()."\n\n",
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

    /**
     * Text with any link mark kept as "words (address)" so it reads well as plain text, so the agent and the team can still follow it.
     *
     * @param  array<string, mixed>  $node
     */
    private function linkedText(array $node): string
    {
        $text = (string) ($node['text'] ?? '');

        foreach ($node['marks'] ?? [] as $mark) {
            $href = (string) ($mark['attrs']['href'] ?? '');

            if (($mark['type'] ?? null) === 'link' && $href !== '') {
                return rtrim($text, '/') === rtrim($href, '/') ? $href : "{$text} ({$href})";
            }
        }

        return $text;
    }

    /**
     * Every web link in a description, once each, with the words it was attached to.
     *
     * @return list<array{url: string, text: string}>
     */
    public function links(mixed $node): array
    {
        $links = [];
        $walk = function (mixed $node) use (&$walk, &$links): void {
            if (! is_array($node)) {
                return;
            }

            $url = match ($node['type'] ?? null) {
                'inlineCard', 'blockCard', 'embedCard' => (string) ($node['attrs']['url'] ?? ''),
                'text' => (string) (collect($node['marks'] ?? [])->firstWhere('type', 'link')['attrs']['href'] ?? ''),
                default => '',
            };

            // Only web links: a javascript: or data: link must never become something the page renders as clickable.
            if (preg_match('#^https?://#i', $url) && ! isset($links[$url])) {
                $text = ($node['type'] ?? null) === 'text' ? trim((string) ($node['text'] ?? '')) : '';
                $links[$url] = ['url' => $url, 'text' => $text === $url ? '' : mb_substr($text, 0, 200)];
            }

            foreach ($node['content'] ?? [] as $child) {
                $walk($child);
            }
        };
        $walk($node);

        return array_slice(array_values($links), 0, 50);
    }

    /**
     * @param  list<array<string, mixed>>  $attachments
     * @return list<array{id: string, filename: string, mime_type: string, size: int, created: ?string}>
     */
    private function attachments(array $attachments): array
    {
        return collect($attachments)
            ->filter(fn ($file) => is_array($file) && preg_match('/^[0-9]{1,18}$/', (string) ($file['id'] ?? '')))
            ->map(fn (array $file) => [
                'id' => (string) $file['id'],
                'filename' => mb_substr((string) ($file['filename'] ?? 'Attachment'), 0, 255),
                'mime_type' => mb_substr((string) ($file['mimeType'] ?? ''), 0, 100),
                'size' => (int) ($file['size'] ?? 0),
                'created' => isset($file['created']) ? (string) $file['created'] : null,
            ])
            ->take(100)
            ->values()
            ->all();
    }

    /** A current access token, refreshing a person's first when it is about to expire. */
    public function token(JiraConnection|JiraAppInstallation $connection): string
    {
        // Forge hands Pilot the app's token; there is nothing to refresh, only to wait for the next one.
        if ($connection instanceof JiraAppInstallation) {
            return $connection->isWorking() ? $connection->system_token : throw new JiraAppUnavailable('The Pilot app has no current token for this Jira site.');
        }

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

    private function site(JiraConnection|JiraAppInstallation $connection, string $cloudId): PendingRequest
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
