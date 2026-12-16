<?php

namespace App\Services\Hosting\SiteWatch;

use App\Models\ProjectRepository;
use App\Models\SiteFinding;
use App\Models\Task;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Hosting\HostingProviders;
use App\Services\Hosting\HostingUnavailable;
use App\Services\Hosting\ProvidesSiteSignals;
use App\Services\Tasks\TaskService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use InvalidArgumentException;

class SiteWatcher
{
    // A finding closes once its rule has not matched for this long, so a problem that comes and goes stays one finding.
    public const QUIET_HOURS = 24;

    public function __construct(
        private readonly HostingProviders $providers,
        private readonly SiteWatchRules $rules,
        private readonly AuditLogger $audit,
        private readonly TaskService $tasks,
    ) {}

    /** @return Builder<ProjectRepository> repositories with watching on, linked to a site on a provider that reports signals */
    public function watched(): Builder
    {
        $keys = collect($this->providers->all())->filter(fn ($provider) => $provider instanceof ProvidesSiteSignals)->keys()->all();

        return ProjectRepository::query()
            ->where('watch_site', true)
            ->whereIn('hosting_provider', $keys)
            ->whereNotNull('hosting_site_id');
    }

    public function supports(ProjectRepository $repository): bool
    {
        return $repository->hosting_site_id !== null && $this->providers->find($repository->hosting_provider) instanceof ProvidesSiteSignals;
    }

    /** @return Collection<int, SiteFinding> findings opened on this check */
    public function check(ProjectRepository $repository): Collection
    {
        $provider = $this->providers->find($repository->hosting_provider);
        $connection = $repository->project->organisation->hostingConnections()->where('provider', $repository->hosting_provider)->first();
        $now = CarbonImmutable::now();

        if (! $repository->watch_site || ! $provider instanceof ProvidesSiteSignals || ! $connection || ! $repository->hosting_site_id) {
            return collect();
        }

        try {
            $signals = $provider->siteSignals($connection, $repository->hosting_site_id, $now);
        } catch (HostingUnavailable $e) {
            $repository->update(['watch_checked_at' => $now, 'watch_error' => mb_substr($e->getMessage(), 0, 300)]);

            return collect();
        }

        if (! $signals) {
            $repository->update(['watch_checked_at' => $now, 'watch_error' => 'No active production environment was found on '.$provider->name().'.']);

            return collect();
        }

        $opened = collect();
        foreach ($this->rules->evaluate($signals, $repository->watch_log_level ?? 'error', $repository->watch_sensitivity ?? 'normal') as $result) {
            $finding = $repository->siteFindings()->open()->where('rule', $result->rule)->first();

            if ($finding) {
                $finding->update(['summary' => mb_substr($result->summary, 0, 1000), 'evidence' => $result->evidence, 'last_seen_at' => $now]);

                continue;
            }

            // A dismissed problem that is still going on stays dismissed; it comes back only after a quiet day.
            $dismissed = $repository->siteFindings()->where('status', SiteFinding::STATUS_DISMISSED)->where('rule', $result->rule)
                ->where('last_seen_at', '>=', $now->subHours(self::QUIET_HOURS))->latest('id')->first();

            if ($dismissed) {
                $dismissed->update(['last_seen_at' => $now]);

                continue;
            }

            $opened->push($repository->siteFindings()->create([
                'organisation_id' => $repository->project->organisation_id,
                'rule' => $result->rule,
                'title' => mb_substr($result->title, 0, 200),
                'summary' => mb_substr($result->summary, 0, 1000),
                'evidence' => $result->evidence,
                'environment' => mb_substr($signals->environment, 0, 200),
                'opened_at' => $now,
                'last_seen_at' => $now,
            ]));
        }

        $repository->siteFindings()->open()->where('last_seen_at', '<', $now->subHours(self::QUIET_HOURS))
            ->update(['status' => SiteFinding::STATUS_RESOLVED, 'resolved_at' => $now]);

        $repository->update(['watch_checked_at' => $now, 'watch_error' => null]);

        return $opened;
    }

    /** @param  array{watch_site: bool, watch_log_level: string, watch_sensitivity: string}  $settings */
    public function updateSettings(ProjectRepository $repository, User $actor, array $settings): void
    {
        if ($settings['watch_site'] && ! $this->supports($repository)) {
            throw new InvalidArgumentException('Link this repository to a hosting project that reports site numbers first.');
        }

        $repository->update($settings);

        $this->audit->record($repository->project->organisation, $actor, 'repository.site_watch_updated', $repository, $settings);
    }

    public function dismiss(SiteFinding $finding, User $actor): void
    {
        $finding->update(['status' => SiteFinding::STATUS_DISMISSED, 'resolved_at' => now(), 'resolved_by' => $actor->id]);

        $this->audit->record($finding->organisation, $actor, 'site_finding.dismissed', $finding, ['rule' => $finding->rule]);
    }

    /** The task text comes from Pilot's own wording of the finding: numbers and page paths, no log text. */
    public function startTask(SiteFinding $finding, User $actor): Task
    {
        if ($finding->task_id && $finding->task) {
            return $finding->task;
        }

        $repository = $finding->repository;
        $description = implode("\n\n", array_filter([
            "Site watching spotted this on the {$finding->environment} environment of {$repository->hosting_site_name}: {$finding->summary}",
            $this->pagesList($finding->evidence['slowest_pages'] ?? []),
            'Find the likely cause in the code and plan a fix. If it needs a hosting change rather than a code change, such as more memory or disk, say so instead.',
        ]));

        $task = $this->tasks->create($repository->project, $actor, $finding->title, $description, $repository);
        // A task about a live site problem starts with the agent able to look at the live site.
        $task->update(['live_site' => true]);
        $finding->update(['task_id' => $task->id]);

        return $task;
    }

    /** @param  array<mixed>  $pages */
    private function pagesList(array $pages): ?string
    {
        $lines = collect($pages)
            ->filter(fn ($page) => is_array($page) && isset($page['path'], $page['p96_ms']))
            ->map(fn (array $page) => sprintf('- %s %s: %s ms for the slowest 4%% (%d requests)', $page['method'] ?? 'GET', $page['path'], number_format((float) $page['p96_ms']), (int) ($page['count'] ?? 0)));

        return $lines->isEmpty() ? null : "Slowest pages in the last hour:\n".$lines->implode("\n");
    }
}
