<?php

namespace App\Support;

/**
 * Stand-in for lifna-ui's LogLines (Lifnaio/lifna-ui#12, v0.3.1), copied unchanged. Delete it with
 * resources/views/components/ui/log-viewer.blade.php once Pilot is on a lifna-ui release that has it.
 *
 * Splits raw log output into lines a viewer can show: an optional leading timestamp, a severity worked out from the
 * words in the line, and the text itself. Product-agnostic: it knows nothing about who wrote the log.
 */
final class LogLines
{
    private const TIMESTAMP = '/^\s*\[?(\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2})?(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?|\d{2}:\d{2}:\d{2})\]?\s+/';

    /**
     * @param  string|iterable<int, string|array{text?: string, time?: string|null, level?: string|null}>|null  $log
     * @return array{lines: list<array{number: int, time: ?string, level: string, text: string}>, total: int, firstError: ?int}
     */
    public static function parse(string|iterable|null $log, int $maxLines = 2000): array
    {
        $raw = [];
        if (is_string($log)) {
            $log = rtrim(str_replace("\r\n", "\n", $log), "\n");
            $raw = $log === '' ? [] : explode("\n", $log);
        } elseif ($log !== null) {
            foreach ($log as $entry) {
                $raw[] = $entry;
            }
        }

        $total = count($raw);
        $offset = max(0, $total - $maxLines);
        $lines = [];
        $firstError = null;

        foreach (array_slice($raw, $offset) as $i => $entry) {
            $text = is_array($entry) ? (string) ($entry['text'] ?? '') : (string) $entry;
            $time = is_array($entry) ? ($entry['time'] ?? null) : null;
            $level = is_array($entry) ? ($entry['level'] ?? null) : null;

            if ($time === null && preg_match(self::TIMESTAMP, $text, $m) === 1) {
                $time = $m[1];
                $text = substr($text, strlen($m[0]));
            }

            $level ??= self::level($text);
            $number = $offset + $i + 1;
            if ($level === 'error' && $firstError === null) {
                $firstError = $number;
            }

            $lines[] = ['number' => $number, 'time' => $time, 'level' => $level, 'text' => $text];
        }

        return ['lines' => $lines, 'total' => $total, 'firstError' => $firstError];
    }

    public static function level(string $text): string
    {
        return match (true) {
            preg_match('/\b(error|errors|fatal|panic|exception|fail(ed|ure)?|critical|emergency|alert)\b/i', $text) === 1 && preg_match('/\b(0 errors|no errors|without errors)\b/i', $text) !== 1 => 'error',
            preg_match('/\b(warn(ing)?|deprecated|notice)\b/i', $text) === 1 => 'warning',
            preg_match('/^\s*(✓|✔|\[ok\]|\[success\])|\b(succeeded|completed successfully|done\.?$)/i', $text) === 1 => 'success',
            preg_match('/^\s*(\$|>|#)\s|^Running .+\.\.\.$/', $text) === 1 => 'command',
            default => 'info',
        };
    }
}
