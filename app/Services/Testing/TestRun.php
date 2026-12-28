<?php

namespace App\Services\Testing;

use App\Models\ProjectRepository;
use Carbon\CarbonImmutable;

/** One automated run: a suite in CI, or a browser journey. It is never a manual test result, which stays on its task. */
final readonly class TestRun
{
    public const STATUSES = ['passed' => ['Passed', 'success'], 'failed' => ['Failed', 'danger'], 'flaky' => ['Passed on retry', 'warning'], 'running' => ['Running', 'running'], 'cancelled' => ['Cancelled', 'pending']];

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3?: string}>  $results  name, status, time taken and what went wrong
     * @param  array<string, mixed>  $details  console, shots, visual, files, ci and note, each drawn only when present
     */
    public function __construct(
        public string $key,
        public string $name,
        public string $suite,
        public ProjectRepository $repository,
        public ?string $site,
        public ?string $environment,
        public string $status,
        public CarbonImmutable $startedAt,
        public string $duration,
        public string $commit,
        public string $branch,
        public string $trigger,
        public ?string $deployment = null,
        public ?string $journey = null,
        public ?string $previous = null,
        public array $results = [],
        public array $details = [],
    ) {}

    public function label(): string
    {
        return self::STATUSES[$this->status][0];
    }

    public function tone(): string
    {
        return self::STATUSES[$this->status][1];
    }

    /** @return array{passed: int, failed: int, skipped: int, total: int} */
    public function counts(): array
    {
        $by = array_count_values(array_column($this->results, 1));

        return $this->details['counts'] ?? ['passed' => ($by['passed'] ?? 0) + ($by['flaky'] ?? 0), 'failed' => $by['failed'] ?? 0, 'skipped' => $by['skipped'] ?? 0, 'total' => count($this->results)];
    }
}
