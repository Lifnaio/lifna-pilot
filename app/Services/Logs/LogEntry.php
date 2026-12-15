<?php

namespace App\Services\Logs;

use Carbon\CarbonImmutable;

final readonly class LogEntry
{
    public function __construct(
        public ?CarbonImmutable $at,
        public ?string $level,
        public string $message,
    ) {}
}
