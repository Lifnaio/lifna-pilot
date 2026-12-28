<?php

namespace App\Services\Monitoring;

use App\Enums\MonitoringCategory;
use App\Enums\MonitorState;
use App\Models\ProjectRepository;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/** A website Pilot watches. Several repositories can build one site, and one repository can run several. */
final readonly class MonitoredSite
{
    /**
     * @param  Collection<int, ProjectRepository>  $repositories
     * @param  list<string>  $environments
     * @param  array<string, MonitorState>  $states  by capability
     * @param  array<string, string>  $reasons  why a check isn't reporting, by capability
     */
    public function __construct(
        public string $key,
        public string $name,
        public ?string $url,
        public string $hosting,
        public Collection $repositories,
        public array $environments,
        public array $states,
        public array $reasons = [],
        public ?CarbonInterface $checkedAt = null,
    ) {}

    public function state(string $capability): MonitorState
    {
        return $this->states[$capability] ?? MonitorState::NotConfigured;
    }

    /** @return list<MonitorState> */
    public function statesIn(MonitoringCategory $category): array
    {
        return array_map(fn (string $key) => $this->state($key), array_keys(Capabilities::in($category)));
    }

    public function overall(?MonitoringCategory $category = null): MonitorState
    {
        return MonitorState::overall($category ? $this->statesIn($category) : array_merge(...array_map(fn (MonitoringCategory $each) => $this->statesIn($each), MonitoringCategory::sections())));
    }

    /** @return array{reporting: int, possible: int} checks bringing in data, out of those this site could have */
    public function coverage(?MonitoringCategory $category = null): array
    {
        $states = collect($category ? [$category] : MonitoringCategory::sections())->flatMap(fn (MonitoringCategory $each) => $this->statesIn($each));

        return [
            'reporting' => $states->filter(fn (MonitorState $state) => $state->isReporting())->count(),
            'possible' => $states->reject(fn (MonitorState $state) => $state === MonitorState::Unsupported)->count(),
        ];
    }

    public function uses(int $repositoryId): bool
    {
        return $this->repositories->contains('id', $repositoryId);
    }
}
