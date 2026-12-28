<?php

namespace App\Services\Monitoring;

use App\Enums\FindingSeverity;
use App\Enums\FindingStatus;
use App\Enums\MonitoringCategory;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** The filters shared by the Monitoring overview and the findings inbox. Anything unrecognised is ignored, never reported back. */
final readonly class FindingFilters
{
    public const PERIODS = ['1' => 'Last 24 hours', '7' => 'Last 7 days', '30' => 'Last 30 days', '90' => 'Last 90 days'];

    public const SORTS = ['severity' => 'Most severe', 'recent' => 'Last seen', 'oldest' => 'Open longest', 'occurrences' => 'Most often'];

    public const DEFAULT_PERIOD = '30';

    public function __construct(
        public ?int $repository = null,
        public ?string $site = null,
        public ?string $environment = null,
        public ?MonitoringCategory $category = null,
        public ?FindingSeverity $severity = null,
        public string $status = 'active',
        public string $period = self::DEFAULT_PERIOD,
        public string $search = '',
        public string $sort = 'severity',
    ) {}

    public static function from(Request $request): self
    {
        $text = fn (string $key): ?string => is_string($value = $request->query($key)) && trim($value) !== '' ? mb_substr(trim($value), 0, 120) : null;
        $status = $text('status');

        return new self(
            repository: ctype_digit((string) $text('repository')) ? (int) $text('repository') : null,
            site: $text('site'),
            environment: $text('environment'),
            category: MonitoringCategory::tryFrom((string) $text('category')),
            severity: FindingSeverity::tryFrom((string) $text('severity')),
            status: $status === 'all' || FindingStatus::tryFrom((string) $status) ? $status : 'active',
            period: array_key_exists((string) $text('period'), self::PERIODS) ? (string) $text('period') : self::DEFAULT_PERIOD,
            search: (string) $text('q'),
            sort: array_key_exists((string) $text('sort'), self::SORTS) ? (string) $text('sort') : 'severity',
        );
    }

    /**
     * @param  Collection<string, Finding>  $findings
     * @return Collection<string, Finding>
     */
    public function apply(Collection $findings, bool $anyStatus = false): Collection
    {
        $since = now()->subDays((int) $this->period);
        $words = mb_strtolower($this->search);

        $found = $findings->filter(fn (Finding $finding) => $finding->lastSeen->gte($since)
            && ($this->repository === null || $finding->repositories->contains('id', $this->repository))
            && ($this->site === null || $finding->siteKey === $this->site)
            && ($this->environment === null || strcasecmp((string) $finding->environment, $this->environment) === 0)
            && ($this->category === null || $finding->category === $this->category)
            && ($this->severity === null || $finding->severity === $this->severity)
            && ($anyStatus || $this->status === 'all' || ($this->status === 'active' ? $finding->status->isActive() : $finding->status->value === $this->status))
            && ($words === '' || str_contains(mb_strtolower(implode(' ', [$finding->title, $finding->summary, $finding->where(), $finding->capabilityLabel(), $finding->ticket['id'] ?? ''])), $words)));

        return match ($this->sort) {
            'recent' => $found->sortByDesc(fn (Finding $finding) => $finding->lastSeen->getTimestamp()),
            'oldest' => $found->sortBy(fn (Finding $finding) => $finding->firstSeen->getTimestamp()),
            'occurrences' => $found->sortByDesc('occurrences'),
            default => $found->sortBy(fn (Finding $finding) => [$finding->severity->rank(), -$finding->lastSeen->getTimestamp()]),
        };
    }

    /** @return array<string, string|int> for links that keep the filters someone chose */
    public function query(): array
    {
        return array_filter([
            'repository' => $this->repository,
            'site' => $this->site,
            'environment' => $this->environment,
            'category' => $this->category?->value,
            'severity' => $this->severity?->value,
            'status' => $this->status === 'active' ? null : $this->status,
            'period' => $this->period === self::DEFAULT_PERIOD ? null : $this->period,
            'q' => $this->search,
            'sort' => $this->sort === 'severity' ? null : $this->sort,
        ], fn ($value) => $value !== null && $value !== '');
    }

    public function isNarrowed(): bool
    {
        return array_diff_key($this->query(), ['sort' => true]) !== [];
    }
}
