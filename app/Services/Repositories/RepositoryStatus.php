<?php

namespace App\Services\Repositories;

use App\Models\ProjectRepository;
use App\Models\RepositoryVulnerability;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * How a repository stands, in one set of words wherever it is shown. A check that has never run, isn't set up or failed
 * says so: only a finished check that found nothing is called healthy.
 *
 * Reads the open vulnerabilities and site findings already loaded on the repository; see relations().
 */
class RepositoryStatus
{
    /** @return array<string, callable> what to eager load, so a list of repositories makes one query for each */
    public static function relations(): array
    {
        return [
            'siteFindings' => fn ($query) => $query->open()->latest('opened_at'),
            'vulnerabilities' => fn ($query) => $query->open()->with('task:id,project_id,title,status'),
        ];
    }

    /** @return Collection<int, RepositoryVulnerability> open ones, the most serious first */
    public function vulnerabilities(ProjectRepository $repository): Collection
    {
        return $repository->vulnerabilities->sortBy(fn (RepositoryVulnerability $each) => array_search($each->severity, RepositoryVulnerability::SEVERITIES, true))->values();
    }

    public function isDisconnected(ProjectRepository $repository): bool
    {
        return $repository->isGitLab() && ! $repository->gitlab_connection_id;
    }

    public function hasRisk(ProjectRepository $repository): bool
    {
        return collect($repository->health_report['checks'] ?? [])->contains('status', RepositoryHealthScanner::STATUS_RISK);
    }

    /** @return array{security: array{name: string, state: string, tone: string, detail: string}, site: array{name: string, state: string, tone: string, detail: string}, practice: array{name: string, state: string, tone: string, detail: string}} */
    public function of(ProjectRepository $repository): array
    {
        return ['security' => $this->security($repository), 'site' => $this->site($repository), 'practice' => $this->practice($repository)];
    }

    /**
     * The one line a list has room for: the most serious thing, or that nothing was found, or that nothing has looked.
     *
     * @return array{state: string, tone: string}
     */
    public function summary(ProjectRepository $repository): array
    {
        if ($this->isDisconnected($repository)) {
            return ['state' => 'Disconnected', 'tone' => 'warning'];
        }

        $checks = collect($this->of($repository));
        $worst = $checks->firstWhere('tone', 'danger') ?? $checks->firstWhere('tone', 'warning')
            ?? ($repository->vulnerabilities->isNotEmpty() ? $checks['security'] : null);

        return match (true) {
            $worst !== null => ['state' => $worst['name'].': '.lcfirst($worst['state']), 'tone' => $worst['tone']],
            $checks->contains('tone', 'success') => ['state' => 'Healthy', 'tone' => 'success'],
            default => ['state' => 'Not checked', 'tone' => 'neutral'],
        };
    }

    /** @return array{name: string, state: string, tone: string, detail: string} */
    private function security(ProjectRepository $repository): array
    {
        $open = $this->vulnerabilities($repository);
        $scanned = $repository->security_scanned_at?->diffForHumans();
        $count = $open->count().' open '.Str::plural('vulnerability', $open->count());

        return ['name' => 'Security', ...match (true) {
            $repository->isGitLab() => ['state' => 'Not available', 'tone' => 'neutral', 'detail' => 'Scans read GitHub\'s Dependabot alerts, so they don\'t cover GitLab yet.'],
            // What an earlier scan found still stands when the latest one didn't finish.
            $open->isNotEmpty() => [
                'state' => $open->first()->severity === 'unknown' ? 'Not rated' : ucfirst($open->first()->severity),
                'tone' => $open->first()->severityTone(),
                'detail' => $count.($repository->security_scan_error ? ' · the last scan didn\'t finish' : ($scanned ? " · scanned {$scanned}" : '')),
            ],
            filled($repository->security_scan_error) => ['state' => 'Check failed', 'tone' => 'warning', 'detail' => 'The last scan didn\'t finish.'],
            $scanned === null => ['state' => 'Not scanned', 'tone' => 'neutral', 'detail' => 'Reads GitHub\'s Dependabot alerts when someone asks.'],
            default => ['state' => 'Healthy', 'tone' => 'success', 'detail' => "No open vulnerabilities · scanned {$scanned}"],
        }];
    }

    /** @return array{name: string, state: string, tone: string, detail: string} */
    private function site(ProjectRepository $repository): array
    {
        $problems = $repository->siteFindings->count();
        $checked = $repository->watch_checked_at?->diffForHumans();

        return ['name' => 'Live site', ...match (true) {
            ! $repository->watch_site => ['state' => 'Not configured', 'tone' => 'neutral', 'detail' => 'Pilot isn\'t watching a live site for this repository.'],
            filled($repository->watch_error) => ['state' => 'Check failed', 'tone' => 'warning', 'detail' => (string) $repository->watch_error],
            $problems > 0 => ['state' => 'Needs attention', 'tone' => 'warning', 'detail' => $problems.' '.Str::plural('problem', $problems).($checked ? " · checked {$checked}" : '')],
            $checked === null => ['state' => 'Not checked', 'tone' => 'neutral', 'detail' => 'Waiting for the first check.'],
            default => ['state' => 'Healthy', 'tone' => 'success', 'detail' => "No problems · checked {$checked}"],
        }];
    }

    /** @return array{name: string, state: string, tone: string, detail: string} */
    private function practice(ProjectRepository $repository): array
    {
        $checks = collect($repository->health_report['checks'] ?? []);
        $scanned = $repository->scanned_at?->diffForHumans();

        return ['name' => 'Good practice', ...match (true) {
            $scanned === null => ['state' => 'Not scanned', 'tone' => 'neutral', 'detail' => 'Checks the file list, at no Claude cost.'],
            $this->hasRisk($repository) => ['state' => 'Risk found', 'tone' => 'danger', 'detail' => "A .env file is committed · checked {$scanned}"],
            // Suggestions are advice, so a missing licence never makes a repository look broken.
            default => ['state' => $checks->where('status', RepositoryHealthScanner::STATUS_PASS)->count().' of '.$checks->count(), 'tone' => 'neutral', 'detail' => "Suggestions, not faults · checked {$scanned}"],
        }];
    }
}
