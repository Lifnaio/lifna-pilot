<?php

namespace App\Services\Hosting\SiteWatch;

/** A rule that matched on this check. $rule stays the same while the problem continues, so one finding tracks it. */
final readonly class SiteWatchResult
{
    /** @param  array<string, mixed>  $evidence */
    public function __construct(
        public string $rule,
        public string $title,
        public string $summary,
        public array $evidence,
    ) {}
}
