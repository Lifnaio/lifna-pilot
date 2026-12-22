<?php

namespace App\Services\Logs;

/**
 * Masks secrets in logs before anyone sees them, and personal data as well before a line goes to the AI
 * provider. It errs on the side of masking: an error message stays useful without the token inside it.
 */
class LogRedactor
{
    /** Credentials. Masked for people as well as for the AI provider. */
    private const SECRETS = [
        // Secrets first, so the shapes below can't split one and leave part of it.
        '/-----BEGIN [A-Z ]*PRIVATE KEY-----.*?(-----END [A-Z ]*PRIVATE KEY-----|$)/s' => '[private key]',
        '/\b(authorization|proxy-authorization)\s*[:=]\s*("[^"]*"|\S+(\s+\S+)?)/i' => '$1: [secret]',
        '/\b(bearer|basic)\s+[A-Za-z0-9._~+\/=-]{8,}/i' => '$1 [secret]',
        '/\b([\w.-]*(?:password|passwd|pwd|secret|token|api[_-]?key|apikey|access[_-]?key|private[_-]?key|client[_-]?secret|session(?:id)?|sid|cookie|set-cookie|auth|credential|signature|sig|otp|pin))(["\']?\s*[:=]\s*)("[^"]*"|\'[^\']*\'|[^\s,;&}]+)/i' => '$1$2[secret]',
        '/\beyJ[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}\b/' => '[token]',
        '/\b(?:sk|pk|rk|ghp|gho|ghs|ghu|github_pat|glpat|xox[abpors])[-_][A-Za-z0-9_-]{10,}\b/' => '[token]',
        '/\bAKIA[0-9A-Z]{16}\b/' => '[token]',
        // Database and other connection strings carry a user and password before the host.
        '/\b([a-z][a-z0-9+.-]*:\/\/)[^\s\/@:]+(:[^\s\/@]*)?@/i' => '$1[user]@',
        // A credential carried in an address, such as a signed download link.
        '/([?&](?:x-amz-[\w-]+|sig|signature|key|code|state)=)[^\s&"\'<>]+/i' => '$1[secret]',
    ];

    /** Personal data and identifiers. Masked only on the way to the AI provider. */
    private const PERSONAL = [
        // Query strings hold tokens, emails and search terms; the path is enough to find the code.
        '/(\bhttps?:\/\/[^\s?#"\'<>]*|(?<=\s|^|")\/[^\s?#"\'<>]*)\?[^\s"\'<>]*/i' => '$1?[query removed]',
        '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/' => '[email]',
        '/\b(?:\d{1,3}\.){3}\d{1,3}\b/' => '[ip]',
        '/\b(?:[0-9a-f]{1,4}:){7}[0-9a-f]{1,4}\b|\b(?:[0-9a-f]{1,4}:){1,7}:(?:[0-9a-f]{1,4}(?::[0-9a-f]{1,4}){0,6})?\b/i' => '[ip]',
        // Card numbers and phone numbers: long runs of digits, with or without spaces and dashes.
        '/(?<![\w.])\+?\d(?:[ -]?\d){9,18}(?![\w.])/' => '[number]',
    ];

    // Longer lines are cut first, so a huge stack trace can't exhaust the patterns below.
    private const MAX_INPUT_CHARS = 4_000;

    /**
     * Masks credentials in a whole log before a person reads, copies or downloads it. Addresses, commit ids and email
     * addresses stay, because whoever is fixing a build needs them. Lines keep their place, so line numbers still match.
     */
    public function redactSecrets(string $log): string
    {
        $log = preg_replace_callback('/-----BEGIN [A-Z ]*PRIVATE KEY-----.*?(?:-----END [A-Z ]*PRIVATE KEY-----|$(?![\r\n]))/s',
            fn (array $m) => '[private key]'.str_repeat("\n", substr_count($m[0], "\n")), $log) ?? '[unreadable]';

        return implode("\n", array_map(function (string $line): string {
            $cut = mb_strlen($line) > self::MAX_INPUT_CHARS;
            $line = $cut ? mb_substr($line, 0, self::MAX_INPUT_CHARS) : $line;

            foreach (self::SECRETS as $pattern => $replacement) {
                $line = preg_replace($pattern, $replacement, $line) ?? '[unreadable]';
            }

            return $cut ? $line.' … [rest of a very long line left out]' : $line;
        }, explode("\n", str_replace(["\r\n", "\r"], "\n", $log))));
    }

    public function redact(string $line): string
    {
        $line = mb_substr($line, 0, self::MAX_INPUT_CHARS);

        // Control characters could hide text from people reading the reply later.
        $line = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $line) ?? '';

        foreach (self::SECRETS + self::PERSONAL as $pattern => $replacement) {
            $line = preg_replace($pattern, $replacement, $line) ?? '[unreadable]';
        }

        // Session ids, hashes and other long opaque strings: checked in PHP, since a regex for
        // "letters and digits mixed" backtracks badly on very long words.
        return preg_replace_callback('/[A-Za-z0-9_-]{32,}+/', fn (array $m) => preg_match('/\d/', $m[0]) && preg_match('/[A-Za-z]/', $m[0]) ? '[id]' : $m[0], $line) ?? '[unreadable]';
    }
}
