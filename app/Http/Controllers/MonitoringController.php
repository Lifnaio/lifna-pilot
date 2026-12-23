<?php

namespace App\Http\Controllers;

use App\Enums\FindingStatus;
use App\Enums\MonitoringCategory;
use App\Models\Organisation;
use App\Services\CurrentOrganisation;
use App\Services\Monitoring\Capabilities;
use App\Services\Monitoring\Finding;
use App\Services\Monitoring\FindingFilters;
use App\Services\Monitoring\MonitoredSite;
use App\Services\Monitoring\Monitoring;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/** Monitoring: how the team's sites stand, and one page for each kind of check. Findings have their own controller. */
class MonitoringController extends Controller
{
    public function __construct(private readonly CurrentOrganisation $current, private readonly Monitoring $monitoring) {}

    public function overview(Request $request): View
    {
        $organisation = $this->organisation($request);
        $user = $request->user();
        $filters = FindingFilters::from($request);
        $sites = $this->sites($organisation, $request, $filters);
        $all = $this->monitoring->findings($organisation, $user);
        $findings = $filters->apply($all, anyStatus: true);
        $active = $findings->filter(fn (Finding $finding) => $finding->status->isActive());
        $sections = array_values(array_filter(MonitoringCategory::sections(), fn (MonitoringCategory $category) => $this->monitoring->maySee($organisation, $user, $category)));
        $coverage = $sites->map(fn (MonitoredSite $site) => collect($sections)->map(fn (MonitoringCategory $category) => $site->coverage($category)));

        return view('monitoring.overview', [
            'organisation' => $organisation,
            'filters' => $filters,
            'options' => FindingController::options($all, $this->monitoring->sites($organisation, $user), $this->monitoring->repositories($organisation), $this->monitoring->maySee($organisation, $user, MonitoringCategory::Business)),
            'sites' => $sites,
            'sections' => $sections,
            'coverage' => ['reporting' => $coverage->flatten(1)->sum('reporting'), 'possible' => $coverage->flatten(1)->sum('possible')],
            'urgent' => $active->filter(fn (Finding $finding) => $finding->severity->isUrgent()),
            'attention' => $active->filter(fn (Finding $finding) => $finding->status->needsAttention()),
            'working' => $active->reject(fn (Finding $finding) => $finding->status->needsAttention()),
            'resolved' => $findings->filter(fn (Finding $finding) => $finding->status === FindingStatus::Resolved)->sortByDesc('lastSeen'),
            'sources' => $this->monitoring->sources($organisation, $user),
        ]);
    }

    public function section(Request $request, MonitoringCategory $category): View
    {
        $organisation = $this->organisation($request);
        $user = $request->user();
        abort_unless(in_array($category, MonitoringCategory::sections(), true) && $this->monitoring->maySee($organisation, $user, $category), 404);
        $findings = $this->monitoring->findings($organisation, $user)->filter(fn (Finding $finding) => $finding->category === $category)
            ->sortBy(fn (Finding $finding) => [$finding->severity->rank(), -$finding->lastSeen->getTimestamp()]);

        return view($category === MonitoringCategory::Security ? 'monitoring.security' : 'monitoring.section', [
            'category' => $category,
            'capabilities' => Capabilities::in($category),
            'sites' => $this->monitoring->sites($organisation, $user),
            'findings' => $findings->filter(fn (Finding $finding) => $finding->status->isActive()),
            'all' => $findings,
            'repositories' => $this->monitoring->repositories($organisation),
        ]);
    }

    public function capability(Request $request, MonitoringCategory $category, string $capability): View
    {
        $organisation = $this->organisation($request);
        $user = $request->user();
        $about = Capabilities::find($capability);
        abort_unless($about && $about['category'] === $category && in_array($category, MonitoringCategory::sections(), true) && $this->monitoring->maySee($organisation, $user, $category), 404);

        $sites = $this->monitoring->sites($organisation, $user);
        // Without a choice, the site with something to show comes first.
        $site = $sites->get(is_string($chosen = $request->query('site')) ? $chosen : '')
            ?? $sites->sortBy(fn (MonitoredSite $site) => [$site->state($capability)->value === 'degraded' ? 0 : 1, $site->state($capability)->isReporting() ? 0 : 1])->first();

        return view('monitoring.capability', [
            'category' => $category,
            'key' => $capability,
            'capability' => $about,
            'siblings' => Capabilities::in($category),
            'sites' => $sites,
            'site' => $site,
            'panel' => $site ? $this->monitoring->panel($site, $capability) : null,
            'findings' => $site ? $this->monitoring->findings($organisation, $user)->filter(fn (Finding $finding) => $finding->capability === $capability && $finding->status->isActive()
                && ($finding->siteKey === $site->key || ($finding->siteKey === null && $finding->repositories->every(fn ($repository) => $site->uses($repository->id))))) : collect(),
            'canManage' => $user->can('manageIntegrations', $organisation),
        ]);
    }

    private function organisation(Request $request): Organisation
    {
        return $this->current->for($request->user()) ?? abort(404);
    }

    /** @return Collection<string, MonitoredSite> */
    private function sites(Organisation $organisation, Request $request, FindingFilters $filters): Collection
    {
        return $this->monitoring->sites($organisation, $request->user())->filter(fn (MonitoredSite $site) => ($filters->site === null || $site->key === $filters->site)
            && ($filters->repository === null || $site->uses($filters->repository))
            && ($filters->environment === null || in_array($filters->environment, $site->environments, true)));
    }
}
