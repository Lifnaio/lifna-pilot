<?php

namespace App\Services\Security;

use App\Jobs\ScanVulnerabilitiesNow;
use App\Models\Organisation;
use App\Models\ProjectRepository;
use App\Models\RepositoryVulnerability;
use App\Models\User;
use App\Services\Workflows\WorkflowService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Radar's security list (A97): the vulnerabilities SecurityUpdates has recorded, for every repository of the team the
 * person can read. It reads what scans stored and shows nothing of its own.
 */
class Radar
{
    public const OPEN = 'open';

    public const NOT_STARTED = 'not-started';

    public const IN_A_TASK = 'in-a-task';

    public const RESOLVED = 'resolved';

    public const SHOWS = [
        self::OPEN => 'All open',
        self::NOT_STARTED => 'Not started',
        self::IN_A_TASK => 'In a task',
        self::RESOLVED => 'No longer reported',
    ];

    public function __construct(private readonly WorkflowService $workflows) {}

    /** @return Collection<int, ProjectRepository> */
    public function repositories(Organisation $organisation): Collection
    {
        return ProjectRepository::query()
            ->whereIn('project_id', $organisation->projects()->select('id'))
            ->with('project.organisation', 'installation')
            ->withCount(['vulnerabilities as open_vulnerabilities_count' => fn (Builder $query) => $query->open()])
            ->orderBy('full_name')
            ->get();
    }

    /**
     * How many are open at each severity, worst first.
     *
     * @param  Collection<int, ProjectRepository>  $repositories
     * @return array<string, int>
     */
    public function counts(Collection $repositories): array
    {
        $counts = RepositoryVulnerability::query()->open()->whereIn('project_repository_id', $repositories->modelKeys())
            ->selectRaw('severity, count(*) as total')->groupBy('severity')->pluck('total', 'severity');

        return collect(RepositoryVulnerability::SEVERITIES)->mapWithKeys(fn (string $severity) => [$severity => (int) ($counts[$severity] ?? 0)])->all();
    }

    /**
     * Worst first, then the one that has waited longest.
     *
     * @param  Collection<int, ProjectRepository>  $repositories
     * @return LengthAwarePaginator<int, RepositoryVulnerability>
     */
    public function vulnerabilities(Collection $repositories, string $show = self::OPEN, ?string $severity = null, ?int $repositoryId = null): LengthAwarePaginator
    {
        $order = collect(RepositoryVulnerability::SEVERITIES)->map(fn (string $each, int $rank) => "when '{$each}' then {$rank}")->implode(' ');

        return RepositoryVulnerability::query()
            ->whereIn('project_repository_id', $repositories->modelKeys())
            ->when($repositoryId, fn (Builder $query) => $query->where('project_repository_id', $repositoryId))
            ->when($severity, fn (Builder $query) => $query->where('severity', $severity))
            ->where('state', $show === self::RESOLVED ? RepositoryVulnerability::STATE_RESOLVED : RepositoryVulnerability::STATE_OPEN)
            ->when($show === self::NOT_STARTED, fn (Builder $query) => $query->whereNull('task_id'))
            ->when($show === self::IN_A_TASK, fn (Builder $query) => $query->whereNotNull('task_id'))
            ->with('task')
            ->orderByRaw("case severity {$order} else 9 end")
            ->orderBy('first_seen_at')->orderBy('id')
            ->paginate(50)->withQueryString()
            // The repositories are already here, with their project and team.
            ->through(fn (RepositoryVulnerability $each) => $each->setRelation('repository', $repositories->find($each->project_repository_id)));
    }

    /**
     * Which repositories' workflows scan them every day.
     *
     * @param  Collection<int, ProjectRepository>  $repositories
     * @return list<int>
     */
    public function scannedDaily(Collection $repositories): array
    {
        return $repositories->reject->isGitLab()
            ->groupBy('workflow_id')
            ->filter(fn (Collection $following) => $this->workflows->currentVersionFor($following->first())->settings()->securityScan === 'daily')
            ->flatten(1)->pluck('id')->values()->all();
    }

    /**
     * Scans every repository Pilot can, once the page has been sent.
     *
     * @param  Collection<int, ProjectRepository>  $repositories
     */
    public function scanAll(Collection $repositories, User $actor): int
    {
        $scannable = $repositories->filter(fn (ProjectRepository $repository) => $repository->canBeScanned());
        $scannable->each(fn (ProjectRepository $repository) => ScanVulnerabilitiesNow::dispatchAfterResponse($repository, $actor));

        return $scannable->count();
    }
}
