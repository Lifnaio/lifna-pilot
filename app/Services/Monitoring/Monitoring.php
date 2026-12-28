<?php

namespace App\Services\Monitoring;

use App\Enums\FindingKind;
use App\Enums\FindingSeverity;
use App\Enums\FindingStatus;
use App\Enums\MonitoringCategory;
use App\Enums\MonitorState;
use App\Models\Organisation;
use App\Models\ProjectRepository;
use App\Models\RepositoryVulnerability;
use App\Models\SiteFinding;
use App\Models\Task;
use App\Models\User;
use App\Services\Hosting\HostingProviders;
use App\Services\Hosting\ProvidesSiteSignals;
use App\Services\Hosting\SiteWatch\SiteWatcher;
use App\Services\Security\SecurityUpdates;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * What the Monitoring screens show. This class only ever reads what Pilot has really recorded: site watching's
 * findings (A32) and GitHub's vulnerability alerts (A48). Checks that aren't built yet report nothing. A demonstration
 * environment binds a subclass that adds simulated data (App\Services\Demo\Simulated\DemoMonitoring).
 *
 * Repositories are always read through the model, so its access rules (A49) decide what each person's lists and counts
 * hold: a finding or site is left out unless they can read every repository it names.
 */
class Monitoring
{
    public function __construct(
        protected readonly HostingProviders $hosting,
        protected readonly SiteWatcher $watcher,
        protected readonly SecurityUpdates $security,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('pilot.monitoring.enabled');
    }

    /** Whether the screens hold simulated data, which every page then says. */
    public function simulated(): bool
    {
        return false;
    }

    /** @return Collection<int, ProjectRepository> the team's repositories this person can read, by id */
    public function repositories(Organisation $organisation): Collection
    {
        return ProjectRepository::query()->whereIn('project_id', $organisation->projects()->select('id'))
            ->with('project:id,organisation_id')->orderBy('full_name')->get()->keyBy('id');
    }

    /** @return Collection<string, MonitoredSite> */
    public function sites(Organisation $organisation, User $user): Collection
    {
        return $this->repositories($organisation)
            ->filter(fn (ProjectRepository $repository) => $repository->hosting_site_id !== null)
            ->groupBy(fn (ProjectRepository $repository) => $repository->hosting_provider.'-'.$repository->hosting_site_id)
            ->mapWithKeys(function (Collection $repositories, string $key) {
                $first = $repositories->first();
                $provider = $this->hosting->find($first->hosting_provider);
                $reports = $provider instanceof ProvidesSiteSignals;
                $key = 'site-'.Str::slug($key);

                return [$key => new MonitoredSite(
                    key: $key,
                    name: $first->hosting_site_name ?: $first->shortName(),
                    url: null,
                    hosting: $provider?->name() ?? 'Hosting',
                    repositories: $repositories->values(),
                    environments: ['Production'],
                    states: ['performance' => $reports ? $this->watchState($repositories) : MonitorState::Unsupported, 'dependencies' => $this->dependencyState($repositories)],
                    reasons: array_filter(['performance' => $reports ? $repositories->pluck('watch_error')->filter()->first() : ($provider?->name() ?? 'This host').' doesn\'t report CPU, memory, disk or response times to Pilot.']),
                    checkedAt: $repositories->flatMap(fn (ProjectRepository $repository) => [$repository->watch_checked_at, $repository->security_scanned_at])->filter()->max(),
                )];
            });
    }

    /** @return Collection<string, Finding> every finding this person may see, whatever its status, by key */
    public function findings(Organisation $organisation, User $user): Collection
    {
        $repositories = $this->repositories($organisation);

        return $this->siteFindings($organisation, $repositories)->concat($this->vulnerabilities($repositories))->keyBy('key')
            ->filter(fn (Finding $finding) => $this->maySee($organisation, $user, $finding->category));
    }

    public function find(Organisation $organisation, User $user, string $key): ?Finding
    {
        return $this->findings($organisation, $user)->get($key);
    }

    /** Business figures are for the people who run the team, like Usage and spend. */
    public function maySee(Organisation $organisation, User $user, MonitoringCategory $category): bool
    {
        return $category !== MonitoringCategory::Business || $user->can('viewBusinessMonitoring', $organisation);
    }

    /**
     * What a check found on one site, as blocks the page draws: figures, charts and tables. Null when there is nothing
     * collected, so the page says why rather than drawing an empty chart.
     *
     * @return array{updated: string, environment: string, blocks: list<array<string, mixed>>}|null
     */
    public function panel(MonitoredSite $site, string $capability): ?array
    {
        return null;
    }

    /** @return list<array{name: string, what: string, state: MonitorState, last: ?string, note: ?string}> */
    public function sources(Organisation $organisation, User $user): array
    {
        $repositories = $this->repositories($organisation);
        $github = $repositories->reject(fn (ProjectRepository $repository) => $repository->isGitLab());
        $watched = $repositories->filter(fn (ProjectRepository $repository) => $repository->watch_site);
        $sources = [];

        if ($github->isNotEmpty()) {
            $sources[] = ['name' => 'GitHub Dependabot alerts', 'what' => 'Vulnerable packages', 'state' => $this->dependencyState($github, ignoreOpen: true),
                'last' => $github->max('security_scanned_at')?->diffForHumans(), 'note' => $github->pluck('security_scan_error')->filter()->first()];
        }

        foreach ($watched->groupBy('hosting_provider') as $provider => $group) {
            $sources[] = ['name' => $this->hosting->find((string) $provider)?->name() ?? (string) $provider, 'what' => 'Performance and availability',
                'state' => $group->contains(fn (ProjectRepository $repository) => filled($repository->watch_error)) ? MonitorState::Disconnected : ($group->max('watch_checked_at') ? MonitorState::Healthy : MonitorState::Unknown),
                'last' => $group->max('watch_checked_at')?->diffForHumans(), 'note' => $group->pluck('watch_error')->filter()->first()];
        }

        return $sources;
    }

    /**
     * How each check is set up, for the team or for one repository. Real settings still live where they always have
     * (workflows for security scans, repository defaults for site watching), so here they are read only.
     *
     * @return array<string, array{enabled: bool, frequency: string, sensitivity: string, notify: string, mode: string, own: bool, state: MonitorState, last: ?string}>
     */
    public function settings(Organisation $organisation, ?ProjectRepository $repository = null): array
    {
        $repositories = $repository ? collect([$repository]) : $this->repositories($organisation);
        $defaults = array_map(fn (array $capability) => ['enabled' => false, 'frequency' => $capability['frequency'], 'sensitivity' => 'normal', 'notify' => 'urgent', 'mode' => 'monitor',
            'own' => false, 'state' => MonitorState::NotConfigured, 'last' => null], Capabilities::all());

        $watching = $repositories->filter(fn (ProjectRepository $each) => $each->watch_site);
        $defaults['performance'] = [...$defaults['performance'], 'enabled' => $watching->isNotEmpty(), 'sensitivity' => $watching->first()?->watch_sensitivity ?? 'normal',
            'state' => $this->watchState($repositories), 'last' => $watching->max('watch_checked_at')?->diffForHumans()];
        $defaults['dependencies'] = [...$defaults['dependencies'], 'enabled' => $repositories->max('security_scanned_at') !== null,
            'state' => $this->dependencyState($repositories), 'last' => $repositories->max('security_scanned_at')?->diffForHumans()];

        return $defaults;
    }

    /** @return list<string> what this person can do with a finding now */
    public function actions(Finding $finding, Organisation $organisation, User $user): array
    {
        if (! $organisation->roleOf($user)?->canCreateTasks() || in_array($finding->status, [FindingStatus::Resolved, FindingStatus::Dismissed], true)) {
            return [];
        }

        $record = $this->record($finding, $organisation);

        return array_values(array_filter([
            $finding->taskStarted ? null : 'task',
            $record instanceof RepositoryVulnerability && $record->ticket_state === RepositoryVulnerability::TICKET_SUGGESTED ? 'ticket' : null,
            $record instanceof SiteFinding ? 'dismiss' : null,
            'recheck',
        ]));
    }

    /**
     * Acts on a finding through the service that owns it.
     *
     * @param  array<string, mixed>  $input
     * @return array{message: string, task?: Task}
     *
     * @throws InvalidArgumentException saying why it can't be done
     */
    public function act(Finding $finding, string $action, Organisation $organisation, User $user, array $input = []): array
    {
        if (! in_array($action, $this->actions($finding, $organisation, $user), true)) {
            throw new InvalidArgumentException('That can\'t be done with this finding now. It may have changed since the page loaded.');
        }

        $record = $this->record($finding, $organisation);

        if ($record instanceof SiteFinding) {
            return match ($action) {
                'task' => ['message' => 'Task started.', 'task' => $this->watcher->startTask($record, $user)],
                'dismiss' => $this->said('Dismissed. Pilot raises it again only if it comes back after a quiet day.', fn () => $this->watcher->dismiss($record, $user)),
                default => $this->said('Checked the live site.', fn () => $this->watcher->check($record->repository)),
            };
        }

        if ($record instanceof RepositoryVulnerability) {
            return match ($action) {
                'task' => ['message' => 'Task started.', 'task' => $this->security->start($record, $user)],
                'ticket' => ['message' => 'Ticket '.$this->security->createTicket($record, $user).' created.'],
                default => $this->said('Scanned the repository again.', fn () => $this->security->scan($record->repository, $user)),
            };
        }

        throw new InvalidArgumentException('This finding no longer exists.');
    }

    /** @return array<string, string> Jira projects a ticket could be made in. Real findings use the project their own service picks. */
    public function ticketProjects(Finding $finding, Organisation $organisation, User $user): array
    {
        return [];
    }

    /** @param array<string, mixed>|null $values null goes back to the team's defaults */
    public function saveSettings(Organisation $organisation, User $user, ?ProjectRepository $repository, string $capability, ?array $values): void
    {
        throw new InvalidArgumentException('These settings can\'t be changed here yet.');
    }

    private function said(string $message, callable $work): array
    {
        $work();

        return ['message' => $message];
    }

    protected function record(Finding $finding, Organisation $organisation): SiteFinding|RepositoryVulnerability|null
    {
        $id = (int) Str::afterLast($finding->key, '-');

        return match (true) {
            str_starts_with($finding->key, 'site-') => SiteFinding::query()->where('organisation_id', $organisation->id)->find($id),
            str_starts_with($finding->key, 'vulnerability-') => RepositoryVulnerability::query()->whereIn('project_repository_id', $finding->repositories->pluck('id'))->find($id),
            default => null,
        };
    }

    /**
     * @param  Collection<int, ProjectRepository>  $repositories
     * @return Collection<int, Finding>
     */
    private function siteFindings(Organisation $organisation, Collection $repositories): Collection
    {
        return SiteFinding::query()->where('organisation_id', $organisation->id)->whereIn('project_repository_id', $repositories->keys())->with('task')->get()->toBase()
            ->map(function (SiteFinding $record) use ($repositories) {
                $repository = $repositories[$record->project_repository_id];

                return new Finding(
                    key: 'site-'.$record->id,
                    title: $record->title,
                    summary: $record->summary,
                    category: MonitoringCategory::Operations,
                    capability: 'performance',
                    severity: str_starts_with($record->rule, 'server_errors') ? FindingSeverity::High : FindingSeverity::Medium,
                    status: match ($record->status) {
                        SiteFinding::STATUS_RESOLVED => FindingStatus::Resolved,
                        SiteFinding::STATUS_DISMISSED => FindingStatus::Dismissed,
                        default => $this->remediation($record->task_id, $record->task),
                    },
                    kind: preg_match('/^(memory|cpu|disk)/', $record->rule) ? FindingKind::Infrastructure : FindingKind::Code,
                    repositories: collect([$repository]),
                    siteKey: $repository->hosting_site_id ? 'site-'.Str::slug($repository->hosting_provider.'-'.$repository->hosting_site_id) : null,
                    siteName: $repository->hosting_site_name,
                    environment: 'Production',
                    firstSeen: $record->opened_at,
                    lastSeen: $record->last_seen_at,
                    occurrences: 1,
                    source: 'Site watching · '.($this->hosting->find($repository->hosting_provider)?->name() ?? 'hosting'),
                    task: $record->task,
                    taskStarted: $record->task_id !== null,
                    details: ['evidence' => collect($record->evidence ?? [])->filter(fn ($value) => is_scalar($value))
                        ->map(fn ($value, $label) => [Str::headline((string) $label), is_float($value) ? (string) round($value, 3) : (string) $value])->values()->all()],
                );
            });
    }

    /**
     * @param  Collection<int, ProjectRepository>  $repositories
     * @return Collection<int, Finding>
     */
    private function vulnerabilities(Collection $repositories): Collection
    {
        return RepositoryVulnerability::query()->whereIn('project_repository_id', $repositories->keys())->with('task')->get()->toBase()
            ->map(function (RepositoryVulnerability $record) use ($repositories) {
                return new Finding(
                    key: 'vulnerability-'.$record->id,
                    title: $record->summary,
                    summary: $record->patched_version
                        ? "{$record->package} needs updating to {$record->patched_version} or later."
                        : "{$record->package} has a known vulnerability and no patched version yet.",
                    category: MonitoringCategory::Security,
                    capability: 'dependencies',
                    severity: FindingSeverity::tryFrom($record->severity) ?? FindingSeverity::Unknown,
                    status: $record->state === RepositoryVulnerability::STATE_RESOLVED ? FindingStatus::Resolved : $this->remediation($record->task_id, $record->task),
                    kind: FindingKind::Code,
                    repositories: collect([$repositories[$record->project_repository_id]]),
                    siteKey: null,
                    siteName: null,
                    environment: null,
                    firstSeen: $record->first_seen_at ?? $record->created_at,
                    lastSeen: $record->last_seen_at ?? $record->updated_at,
                    occurrences: 1,
                    source: 'GitHub Dependabot alerts',
                    task: $record->task,
                    taskStarted: $record->task_id !== null,
                    ticket: $record->ticket_key ? ['id' => $record->ticket_key, 'url' => $record->ticket_url] : null,
                    details: array_filter([
                        'package' => ['name' => $record->package, 'ecosystem' => $record->ecosystem, 'affected' => $record->vulnerable_range, 'patched' => $record->patched_version, 'reference' => $record->reference(), 'url' => $record->url],
                        'evidence' => array_values(array_filter([
                            ['Package', $record->package], ['Affected versions', $record->vulnerable_range ?: 'Not given'], ['Fixed in', $record->patched_version ?: 'No patched version yet'],
                            ['Advisory', $record->reference()], $record->manifest_path ? ['Found in', $record->manifest_path] : null,
                        ])),
                        'components' => array_values(array_filter([$record->manifest_path])),
                        'steps' => [$record->patched_version ? "Create a task to update {$record->package} to {$record->patched_version} or later." : 'Read the advisory for a workaround until a patched version is published.', 'Scan again after the update is merged. The finding is resolved only when GitHub stops reporting it.'],
                    ]),
                );
            });
    }

    /** What a finding that is still being reported counts as, given the task started from it. A merged fix isn't proof: the next check is. */
    protected function remediation(?int $taskId, ?Task $task): FindingStatus
    {
        return match (true) {
            $taskId === null => FindingStatus::Open,
            $task?->status === Task::STATUS_MERGED => FindingStatus::AwaitingVerification,
            default => FindingStatus::TaskCreated,
        };
    }

    /** @param Collection<int, ProjectRepository> $repositories */
    private function watchState(Collection $repositories): MonitorState
    {
        $watched = $repositories->filter(fn (ProjectRepository $repository) => $repository->watch_site);

        return match (true) {
            $watched->isEmpty() => $repositories->max('watch_checked_at') ? MonitorState::Paused : MonitorState::NotConfigured,
            $watched->contains(fn (ProjectRepository $repository) => filled($repository->watch_error)) => MonitorState::Disconnected,
            $watched->max('watch_checked_at') === null => MonitorState::Unknown,
            SiteFinding::query()->open()->whereIn('project_repository_id', $watched->pluck('id'))->exists() => MonitorState::Degraded,
            default => MonitorState::Healthy,
        };
    }

    /** @param Collection<int, ProjectRepository> $repositories */
    protected function dependencyState(Collection $repositories, bool $ignoreOpen = false): MonitorState
    {
        $github = $repositories->reject(fn (ProjectRepository $repository) => $repository->isGitLab());

        return match (true) {
            $github->isEmpty() => MonitorState::Unsupported,
            ! $ignoreOpen && RepositoryVulnerability::query()->open()->whereIn('project_repository_id', $github->pluck('id'))->exists() => MonitorState::Degraded,
            $github->contains(fn (ProjectRepository $repository) => filled($repository->security_scan_error)) => MonitorState::Disconnected,
            // Part of a site that was never scanned can't be called healthy.
            $github->contains(fn (ProjectRepository $repository) => $repository->security_scanned_at === null) => $ignoreOpen && $github->max('security_scanned_at') ? MonitorState::Healthy : MonitorState::Unknown,
            default => MonitorState::Healthy,
        };
    }
}
