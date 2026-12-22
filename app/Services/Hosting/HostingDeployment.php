<?php

namespace App\Services\Hosting;

use App\Services\Logs\LogRedactor;
use Carbon\CarbonImmutable;

final readonly class HostingDeployment
{
    public const STATE_PENDING = 'pending';

    public const STATE_RUNNING = 'running';

    public const STATE_SUCCEEDED = 'succeeded';

    public const STATE_FAILED = 'failed';

    public const STATE_CANCELLED = 'cancelled';

    /** Logs are cut to their last lines: the end is where a deploy fails. */
    public const MAX_LOG_LINES = 300;

    public const MAX_LOG_BYTES = 40000;

    public function __construct(
        public string $id,
        public string $summary,
        public string $state,
        public ?CarbonImmutable $startedAt,
        public ?CarbonImmutable $completedAt,
        public ?string $log,
        public bool $logTruncated = false,
    ) {}

    /** @return array{0: ?string, 1: bool} the log's tail, and whether anything was cut */
    public static function tail(?string $log): array
    {
        if ($log === null || trim($log) === '') {
            return [null, false];
        }

        // Before cutting, so a cut can't separate a secret from the name that gives it away.
        $lines = preg_split('/\r\n|\r|\n/', app(LogRedactor::class)->redactSecrets(rtrim($log)));
        $cut = count($lines) > self::MAX_LOG_LINES;
        $tail = implode("\n", array_slice($lines, -self::MAX_LOG_LINES));

        if (strlen($tail) > self::MAX_LOG_BYTES) {
            $tail = mb_strcut($tail, strlen($tail) - self::MAX_LOG_BYTES);
            $cut = true;
        }

        return [$tail, $cut];
    }
}
