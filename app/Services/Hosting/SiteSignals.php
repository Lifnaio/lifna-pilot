<?php

namespace App\Services\Hosting;

/**
 * One reading of a live site, as plain numbers. Holds no log text and no full addresses: slow pages
 * are kept as paths without query strings, which can carry personal data or tokens.
 */
final readonly class SiteSignals
{
    /**
     * @param  array<string, int>|null  $recentLogs  entries in the last hour by lower-case level, null when the platform has no log counts
     * @param  array<string, int>|null  $baselineLogs  the same for the 24 hours before
     * @param  list<array{service: string, instance: string, cpu_p95: float|null, cpu_limit: float|null, memory_p95: float|null, memory_limit: float|null}>  $instances
     * @param  list<array{service: string, instance: string, mount: string, used: float, lowest_in_day: float, limit: float}>  $disks
     * @param  list<array{method: string, path: string, p96_ms: float, count: int}>  $slowestPages
     */
    public function __construct(
        public string $environment,
        public int $recentRequests,
        public int $recentServerErrors,
        public ?float $recentResponseMs,
        public int $baselineRequests,
        public int $baselineServerErrors,
        public ?float $baselineResponseMs,
        public ?array $recentLogs,
        public ?array $baselineLogs,
        public array $instances = [],
        public array $disks = [],
        public array $slowestPages = [],
    ) {}
}
