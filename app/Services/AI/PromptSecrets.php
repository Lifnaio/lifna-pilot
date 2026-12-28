<?php

namespace App\Services\AI;

/**
 * Takes credentials out of what people and tickets say before it goes to the AI provider (T8, A90). Unlike log
 * masking (LogRedactor), it only touches what is plainly a credential, because a requirement such as "session: 30
 * minutes" or "password: at least 12 characters" has to reach the agent as written.
 *
 * Repository code never goes through this: the agent writes files back, and a masked value would end up committed.
 */
class PromptSecrets
{
    public const REMOVED = '[secret removed by Pilot]';

    private const PATTERNS = [
        // The key's lines, whether or not its end was pasted too.
        '/-----BEGIN [A-Z ]*PRIVATE KEY(?: BLOCK)?-----[A-Za-z0-9+\/=\s,:.-]*?(?:-----END [A-Z ]*PRIVATE KEY(?: BLOCK)?-----|(?=\n\s*\n)|\z)/' => self::REMOVED,
        // Tokens whose issuer gives them a recognisable start.
        '/\b(?:sk-(?:ant-|proj-)?[A-Za-z0-9_-]{20,}|(?:sk|rk)_(?:live|test)_[A-Za-z0-9]{10,}|whsec_[A-Za-z0-9+\/=]{16,}|gh[pousr]_[A-Za-z0-9]{20,}|github_pat_\w{20,}|glpat-[\w-]{16,}'
            .'|xox[abeprs]-[\w-]{10,}|(?:AKIA|ASIA)[0-9A-Z]{16}|AIza[\w-]{35}|ATATT3[\w=-]{20,}|ATCTT3[\w=-]{20,}|figd_[\w-]{20,}|re_[A-Za-z0-9]{6,}_[A-Za-z0-9]{16,}|npm_[A-Za-z0-9]{30,}|SG\.[\w-]{16,}\.[\w-]{16,}|lmc[pr]_\w{16,})/' => self::REMOVED,
        '/\beyJ[\w-]{8,}\.eyJ[\w-]{8,}\.[\w-]{8,}/' => self::REMOVED,
        '~(https://hooks\.slack\.com/services/)[\w/]+~' => '$1'.self::REMOVED,
        // A user and password before the host, as in a database or clone address.
        '~\b([a-z][a-z0-9+.-]*://)[^\s/@:]+:[^\s/@]+@~i' => '$1'.self::REMOVED.'@',
        '/\b(authorization\s*:\s*(?:bearer|basic|token)\s+)[\w.~+\/=-]{8,}/i' => '$1'.self::REMOVED,
        // "Password: hunter2!" in a ticket. The value needs a digit or symbol, and code such as env('X') or $x is left alone.
        '/\b((?:password|passwd|passphrase|pwd|api[ _-]?key|secret[ _-]?key|client[ _-]?secret|access[ _-]?(?:key|token))["\'`*]*\s*[:=]["\'`*]*\s*["\'`*]*)(?=[^\s"\'`(){}<>$\[\],;]*[\d!@#%^&?])[^\s"\'`(){}<>$\[\],;]{6,}/i' => '$1'.self::REMOVED,
    ];

    public static function mask(?string $text): string
    {
        return preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), (string) $text)
            // Never sent unchecked.
            ?? '[text left out: Pilot could not check it for secrets]';
    }

    /**
     * Masks the text of conversation turns, leaving images and documents as they are.
     *
     * @param  list<array{role: string, content: string|list<array<string, mixed>>}>  $turns
     * @return list<array{role: string, content: string|list<array<string, mixed>>}>
     */
    public static function maskTurns(array $turns): array
    {
        return array_map(fn (array $turn) => [...$turn, 'content' => is_string($turn['content'])
            ? self::mask($turn['content'])
            : array_map(fn (array $block) => ($block['type'] ?? null) === 'text' ? [...$block, 'text' => self::mask($block['text'])] : $block, $turn['content'])], $turns);
    }
}
