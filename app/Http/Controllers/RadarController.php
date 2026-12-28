<?php

namespace App\Http\Controllers;

use App\Models\RepositoryVulnerability;
use App\Services\CurrentOrganisation;
use App\Services\Security\Radar;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Radar: what needs attention across the team's repositories. Security is its first section. */
class RadarController extends Controller
{
    public function __construct(private readonly CurrentOrganisation $current, private readonly Radar $radar) {}

    public function show(Request $request): View
    {
        $organisation = $this->current->for($request->user());
        abort_unless($organisation, 404);

        $repositories = $this->radar->repositories($organisation);
        $show = is_string($request->query('show')) && isset(Radar::SHOWS[$request->query('show')]) ? $request->query('show') : Radar::OPEN;
        $severity = in_array($request->query('severity'), RepositoryVulnerability::SEVERITIES, true) ? $request->query('severity') : null;
        $repository = $repositories->firstWhere('id', $request->integer('repository'));

        return view('radar.show', [
            'organisation' => $organisation,
            'repositories' => $repositories,
            'counts' => $this->radar->counts($repositories),
            'vulnerabilities' => $this->radar->vulnerabilities($repositories, $show, $severity, $repository?->id),
            'daily' => $this->radar->scannedDaily($repositories),
            'show' => $show,
            'severity' => $severity,
            'repository' => $repository,
            'canCreateTask' => (bool) $organisation->roleOf($request->user())?->canCreateTasks(),
        ]);
    }

    public function scan(Request $request): RedirectResponse
    {
        $organisation = $this->current->for($request->user());
        abort_unless($organisation, 404);
        abort_unless((bool) $organisation->roleOf($request->user())?->canCreateTasks(), 403);

        $count = $this->radar->scanAll($this->radar->repositories($organisation), $request->user());

        return $count === 0
            ? back()->with('error', 'There is no repository Pilot can scan. Scans read GitHub\'s Dependabot alerts, so they need a GitHub repository.')
            : back()->with('status', 'Scanning '.trans_choice('{1} :count repository|[2,*] :count repositories', $count).'. Reload the page in a minute to see the results.');
    }
}
