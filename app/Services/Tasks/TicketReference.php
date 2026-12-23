<?php

namespace App\Services\Tasks;

use Illuminate\Support\Str;

/**
 * What someone typed or pasted to name one ticket: a link, a Jira key such as SHOP-12, or an issue such as acme/shop#7.
 * It only reads the text. Whether the ticket exists, and whether this person may pick it up, is TicketPicker's job.
 */
final readonly class TicketReference
{
    private function __construct(
        /** jira, github, gitlab, or null when the text could mean either Git host. */
        public ?string $source,
        public ?string $key = null,
        public ?string $repository = null,
        public ?int $number = null,
        /** Only a link names its host. */
        public ?string $host = null,
        public bool $pullRequest = false,
    ) {}

    /** Null when the text doesn't name one ticket, so it is words to search for. */
    public static function parse(string $text): ?self
    {
        $text = trim($text);

        if (preg_match('#^https?://#i', $text)) {
            return self::fromUrl($text);
        }

        if (preg_match(JiraIssueImporter::KEY_PATTERN, strtoupper($text))) {
            return new self('jira', key: strtoupper($text));
        }

        // owner/name#7, a GitLab group/subgroup/name#7, or just name#7.
        if (preg_match('~^([A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*)#([1-9][0-9]{0,8})$~', $text, $match)) {
            return new self(null, repository: $match[1], number: (int) $match[2]);
        }

        return null;
    }

    /** A bare issue number, with or without its #, which could belong to any of the team's repositories. */
    public static function number(string $text): ?int
    {
        return preg_match('/^#?([1-9][0-9]{0,8})$/', trim($text), $match) ? (int) $match[1] : null;
    }

    /** Whether the text is a web address, so a link Pilot can't read is explained rather than searched for as words. */
    public static function isUrl(string $text): bool
    {
        return (bool) preg_match('#^https?://#i', trim($text));
    }

    private static function fromUrl(string $url): ?self
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = rtrim(rawurldecode((string) ($parts['path'] ?? '')), '/');
        parse_str((string) ($parts['query'] ?? ''), $query);

        if ($host === '') {
            return null;
        }

        $host = Str::chopStart($host, 'www.');

        if ($host === 'github.com') {
            return preg_match('~^/([^/]+/[^/]+)/(issues|pull)/([1-9][0-9]{0,8})(?:/|$)~', $path, $match)
                ? new self('github', repository: $match[1], number: (int) $match[3], host: $host, pullRequest: $match[2] === 'pull')
                : null;
        }

        // GitLab nests groups, and marks where the project's own path ends with /-/. Older links leave the marker out.
        if (preg_match('~^/(.+?)(?:/-)?/(issues|work_items|merge_requests)/([1-9][0-9]{0,8})(?:/|$)~', $path, $match) && str_contains($match[1], '/')) {
            return new self('gitlab', repository: $match[1], number: (int) $match[3], host: $host, pullRequest: $match[2] === 'merge_requests');
        }

        // Boards and backlogs name the open ticket in the address's query instead of its path.
        $key = strtoupper(is_string($query['selectedIssue'] ?? null) ? $query['selectedIssue'] : Str::afterLast($path, '/'));

        return preg_match(JiraIssueImporter::KEY_PATTERN, $key) ? new self('jira', key: $key, host: $host) : null;
    }
}
