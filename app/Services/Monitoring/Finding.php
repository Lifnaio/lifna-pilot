<?php

namespace App\Services\Monitoring;

use App\Enums\FindingKind;
use App\Enums\FindingSeverity;
use App\Enums\FindingStatus;
use App\Enums\MonitoringCategory;
use App\Models\ProjectRepository;
use App\Models\Task;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * One problem or opportunity, whichever check raised it. It is a read model: site watching's findings and GitHub's
 * vulnerabilities stay in their own tables, and this gives the inbox one shape to list without a second copy of either.
 */
final readonly class Finding
{
    /**
     * @param  string  $key  stable address: the source and its own id
     * @param  Collection<int, ProjectRepository>  $repositories  every repository it may involve; someone who can't read one of them never sees the finding
     * @param  ?Task  $task  null as well when there is one this person can't open; $taskStarted still says so
     * @param  array{id: string, url: ?string}|null  $ticket
     * @param  array<string, mixed>  $details  what the finding's own page shows, by section; a missing section isn't drawn
     */
    public function __construct(
        public string $key,
        public string $title,
        public string $summary,
        public MonitoringCategory $category,
        public string $capability,
        public FindingSeverity $severity,
        public FindingStatus $status,
        public FindingKind $kind,
        public Collection $repositories,
        public ?string $siteKey,
        public ?string $siteName,
        public ?string $environment,
        public CarbonInterface $firstSeen,
        public CarbonInterface $lastSeen,
        public int $occurrences,
        public string $source,
        public ?Task $task = null,
        public bool $taskStarted = false,
        public ?array $ticket = null,
        public ?CarbonInterface $snoozedUntil = null,
        public array $details = [],
    ) {}

    public function capabilityLabel(): string
    {
        return Capabilities::find($this->capability)['label'] ?? $this->category->label();
    }

    public function url(): string
    {
        return route($this->category === MonitoringCategory::Testing ? 'testing.regressions.show' : 'monitoring.findings.show', $this->key);
    }

    /** "Saltmarsh Auctions · Production", or the repository when the finding isn't about a site. */
    public function where(): string
    {
        return implode(' · ', array_filter([$this->siteName ?? $this->repositories->map(fn (ProjectRepository $repository) => $repository->shortName())->join(', '), $this->environment]));
    }
}
