<?php

namespace App\Services\Figma;

/** A link to one frame in a Figma file, as Figma's own "Copy link to selection" writes it. */
final readonly class FigmaLink
{
    private const PATTERN = '~https://(?:www\.)?figma\.com/(?:design|file|proto)/([A-Za-z0-9]{10,128})(?:/branch/([A-Za-z0-9]{10,128}))?(/[^\s?#<>"\')\]]*)?(\?[^\s#<>"\')\]]*)?~i';

    private function __construct(public string $fileKey, public ?string $nodeId) {}

    /** The link in $url, with no node when it points at a whole file, or null when it isn't a Figma file. */
    public static function parse(string $url): ?self
    {
        return preg_match(self::PATTERN, trim($url), $match) ? self::from($match) : null;
    }

    /**
     * Links to a frame anywhere in some text, each once. Links to a whole file are left out: there is no one picture to show.
     *
     * @return list<self>
     */
    public static function findIn(string $text): array
    {
        preg_match_all(self::PATTERN, $text, $matches, PREG_SET_ORDER);

        return collect($matches)->map(fn (array $match) => self::from($match))
            ->filter(fn (self $link) => $link->nodeId !== null)
            ->unique(fn (self $link) => "{$link->fileKey} {$link->nodeId}")
            ->values()->all();
    }

    /** @param  array<int, string>  $match */
    private static function from(array $match): self
    {
        parse_str(ltrim(html_entity_decode($match[4] ?? ''), '?'), $query);
        $node = $query['node-id'] ?? null;
        // "1-2" in a link is "1:2" in the API. Frames inside a component instance have longer ids, such as I1:2;3:4.
        $node = is_string($node) ? str_replace('-', ':', $node) : '';

        return new self(
            // A branch is a file of its own, and the link's first key is the file it was branched from.
            ($match[2] ?? '') !== '' ? $match[2] : $match[1],
            preg_match('/^I?\d+:\d+(;\d+:\d+)*$/', $node) && strlen($node) <= 64 && $node !== '0:1' ? $node : null,
        );
    }
}
