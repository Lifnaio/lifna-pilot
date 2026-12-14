<?php

namespace App\Services\Hosting\SiteWatch;

use App\Services\Hosting\SiteSignals;

/**
 * Plain rules over a site's numbers, compared with the site's own previous day where that matters.
 * No AI is used, so a check costs nothing and its reason can be shown as it is.
 */
class SiteWatchRules
{
    public const LEVELS = ['warning', 'error', 'critical'];

    public const SENSITIVITIES = ['low', 'normal', 'high'];

    // Syslog order, most severe first; a chosen level counts itself and everything above it.
    private const SEVERITY_ORDER = ['emergency', 'alert', 'critical', 'error', 'warning'];

    private const THRESHOLDS = [
        'low' => ['memory' => 0.95, 'cpu' => 0.98, 'disk' => 0.90, 'disk_days' => 7, 'error_share' => 0.05, 'error_min' => 50, 'log_min' => 50, 'log_factor' => 5.0, 'slow_ms' => 2000, 'slow_factor' => 3.0],
        'normal' => ['memory' => 0.85, 'cpu' => 0.90, 'disk' => 0.80, 'disk_days' => 14, 'error_share' => 0.02, 'error_min' => 20, 'log_min' => 20, 'log_factor' => 3.0, 'slow_ms' => 1000, 'slow_factor' => 2.0],
        'high' => ['memory' => 0.75, 'cpu' => 0.80, 'disk' => 0.70, 'disk_days' => 30, 'error_share' => 0.01, 'error_min' => 10, 'log_min' => 10, 'log_factor' => 2.0, 'slow_ms' => 500, 'slow_factor' => 1.5],
    ];

    // Below this many requests in the hour, response times and error shares are too noisy to judge.
    private const MIN_REQUESTS = 50;

    /** @return list<SiteWatchResult> */
    public function evaluate(SiteSignals $signals, string $level, string $sensitivity): array
    {
        $t = self::THRESHOLDS[$sensitivity] ?? self::THRESHOLDS['normal'];

        return array_values(array_filter([
            ...$this->memory($signals, $t),
            ...$this->cpu($signals, $t),
            ...$this->disk($signals, $t),
            $this->serverErrors($signals, $t),
            $this->logErrors($signals, $level, $t),
            $this->slow($signals, $t),
        ]));
    }

    /** @return list<SiteWatchResult> */
    private function memory(SiteSignals $signals, array $t): array
    {
        $results = [];
        foreach ($signals->instances as $i) {
            if ($i['memory_p95'] === null || ! $i['memory_limit'] || $t['memory'] > $i['memory_p95'] / $i['memory_limit']) {
                continue;
            }

            $share = $i['memory_p95'] / $i['memory_limit'];
            $results[] = new SiteWatchResult(
                rule: 'memory:'.$i['service'],
                title: "Memory is nearly full on {$i['service']}",
                summary: sprintf('%s used %s of its %s memory for most of the last hour (%d%%).', $i['instance'], $this->bytes($i['memory_p95']), $this->bytes($i['memory_limit']), round($share * 100)),
                evidence: ['instance' => $i['instance'], 'memory_p95_bytes' => $i['memory_p95'], 'memory_limit_bytes' => $i['memory_limit'], 'threshold' => $t['memory']],
            );
        }

        return $results;
    }

    /** @return list<SiteWatchResult> */
    private function cpu(SiteSignals $signals, array $t): array
    {
        $results = [];
        foreach ($signals->instances as $i) {
            if ($i['cpu_p95'] === null || ! $i['cpu_limit'] || $t['cpu'] > $i['cpu_p95'] / $i['cpu_limit']) {
                continue;
            }

            $results[] = new SiteWatchResult(
                rule: 'cpu:'.$i['service'],
                title: "CPU is maxed out on {$i['service']}",
                summary: sprintf('%s used %s of its %s CPU for most of the last hour.', $i['instance'], round($i['cpu_p95'], 2), round($i['cpu_limit'], 2)),
                evidence: ['instance' => $i['instance'], 'cpu_p95' => $i['cpu_p95'], 'cpu_limit' => $i['cpu_limit'], 'threshold' => $t['cpu']],
            );
        }

        return $results;
    }

    /** @return list<SiteWatchResult> */
    private function disk(SiteSignals $signals, array $t): array
    {
        $results = [];
        foreach ($signals->disks as $d) {
            $share = $d['used'] / $d['limit'];
            $growth = max(0.0, $d['used'] - $d['lowest_in_day']);
            $daysLeft = $growth > 0 ? ($d['limit'] - $d['used']) / $growth : null;

            if ($share < $t['disk'] && ($daysLeft === null || $daysLeft > $t['disk_days'])) {
                continue;
            }

            $summary = sprintf('%s on %s is %d%% full (%s of %s).', $d['mount'], $d['instance'], round($share * 100), $this->bytes($d['used']), $this->bytes($d['limit']));
            if ($daysLeft !== null && $daysLeft <= $t['disk_days']) {
                $summary .= sprintf(' At the last day\'s growth of %s it fills in about %d %s.', $this->bytes($growth), max(1, (int) floor($daysLeft)), max(1, (int) floor($daysLeft)) === 1 ? 'day' : 'days');
            }

            $results[] = new SiteWatchResult(
                rule: 'disk:'.$d['service'].':'.$d['mount'],
                title: "Disk is filling up on {$d['service']}",
                summary: $summary,
                evidence: ['instance' => $d['instance'], 'mount' => $d['mount'], 'used_bytes' => $d['used'], 'limit_bytes' => $d['limit'], 'growth_bytes_per_day' => $growth, 'days_left' => $daysLeft === null ? null : round($daysLeft, 1)],
            );
        }

        return $results;
    }

    private function serverErrors(SiteSignals $signals, array $t): ?SiteWatchResult
    {
        if ($signals->recentRequests < self::MIN_REQUESTS || $signals->recentServerErrors < $t['error_min']) {
            return null;
        }

        $share = $signals->recentServerErrors / $signals->recentRequests;
        $usual = $signals->baselineRequests > 0 ? $signals->baselineServerErrors / $signals->baselineRequests : 0.0;

        // A site that always returns this many errors needs a look too, but not a new alarm every hour.
        if ($share < $t['error_share'] || ($usual > 0 && $share < $usual * 2)) {
            return null;
        }

        return new SiteWatchResult(
            rule: 'server_errors',
            title: 'More pages are failing with server errors',
            summary: sprintf('%s of %s requests in the last hour failed with a 5xx error (%s%%), against %s%% over the day before.', number_format($signals->recentServerErrors), number_format($signals->recentRequests), round($share * 100, 1), round($usual * 100, 1)),
            evidence: ['requests' => $signals->recentRequests, 'server_errors' => $signals->recentServerErrors, 'usual_share' => round($usual, 4)],
        );
    }

    private function logErrors(SiteSignals $signals, string $level, array $t): ?SiteWatchResult
    {
        if ($signals->recentLogs === null) {
            return null;
        }

        $levels = array_slice(self::SEVERITY_ORDER, 0, array_search(in_array($level, self::LEVELS, true) ? $level : 'error', self::SEVERITY_ORDER, true) + 1);
        $count = array_sum(array_intersect_key($signals->recentLogs, array_flip($levels)));
        $usualPerHour = array_sum(array_intersect_key($signals->baselineLogs ?? [], array_flip($levels))) / 24;

        if ($count < $t['log_min'] || $count < $usualPerHour * $t['log_factor']) {
            return null;
        }

        return new SiteWatchResult(
            rule: 'log_errors',
            title: "More {$level}s in the site's logs than usual",
            summary: sprintf('%s log entries at %s or above in the last hour, against about %s an hour over the day before.', number_format($count), $level, number_format($usualPerHour, $usualPerHour < 10 ? 1 : 0)),
            evidence: ['level' => $level, 'count' => $count, 'usual_per_hour' => round($usualPerHour, 1)],
        );
    }

    private function slow(SiteSignals $signals, array $t): ?SiteWatchResult
    {
        $ms = $signals->recentResponseMs;
        $usual = $signals->baselineResponseMs;

        if ($ms === null || $signals->recentRequests < self::MIN_REQUESTS || $ms < $t['slow_ms'] || ($usual !== null && $ms < $usual * $t['slow_factor'])) {
            return null;
        }

        return new SiteWatchResult(
            rule: 'slow_responses',
            title: 'Pages are getting slower',
            summary: $usual === null
                ? sprintf('Pages took %s ms on average in the last hour.', number_format($ms))
                : sprintf('Pages took %s ms on average in the last hour, against %s ms over the day before.', number_format($ms), number_format($usual)),
            evidence: ['response_ms' => $ms, 'usual_response_ms' => $usual, 'slowest_pages' => $signals->slowestPages],
        );
    }

    private function bytes(float $bytes): string
    {
        return $bytes >= 1024 ** 3 ? round($bytes / 1024 ** 3, 1).' GB' : round($bytes / 1024 ** 2).' MB';
    }
}
