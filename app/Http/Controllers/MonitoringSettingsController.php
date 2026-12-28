<?php

namespace App\Http\Controllers;

use App\Enums\MonitoringCategory;
use App\Models\Organisation;
use App\Models\ProjectRepository;
use App\Services\CurrentOrganisation;
use App\Services\Monitoring\Capabilities;
use App\Services\Monitoring\Monitoring;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** What each check does, for the team or for one repository that differs from it. */
class MonitoringSettingsController extends Controller
{
    public function __construct(private readonly CurrentOrganisation $current, private readonly Monitoring $monitoring) {}

    public function show(Request $request): View
    {
        $organisation = $this->organisation($request);
        $repository = $this->repository($request, $organisation);

        return view('settings.monitoring', [
            'repository' => $repository,
            'repositories' => $this->monitoring->repositories($organisation),
            'settings' => $this->monitoring->settings($organisation, $repository),
            'sites' => $repository ? $this->monitoring->sites($organisation, $request->user())->filter(fn ($site) => $site->uses($repository->id)) : $this->monitoring->sites($organisation, $request->user()),
            'categories' => array_filter(MonitoringCategory::sections(), fn (MonitoringCategory $category) => $this->monitoring->maySee($organisation, $request->user(), $category)),
            'editable' => $this->monitoring->simulated(),
        ]);
    }

    public function update(Request $request, string $capability): RedirectResponse
    {
        $organisation = $this->organisation($request);
        // Real checks keep the settings they already have until there is somewhere to save these.
        abort_unless($this->monitoring->simulated() && ($about = Capabilities::all()[$capability] ?? null) && $this->monitoring->maySee($organisation, $request->user(), $about['category']), 404);
        $repository = $this->repository($request, $organisation);
        $back = redirect()->to(route('settings.monitoring', array_filter(['repository' => $repository?->id])).'#'.$capability);

        if ($repository && $request->boolean('follow_team')) {
            $this->monitoring->saveSettings($organisation, $request->user(), $repository, $capability, null);

            return $back->with('status', 'This repository follows the team\'s settings for this check again.');
        }

        $values = $request->validate([
            'enabled' => ['required', 'boolean'],
            'frequency' => ['required', Rule::in(array_keys(Capabilities::FREQUENCIES))],
            'sensitivity' => ['required', Rule::in(array_keys(Capabilities::SENSITIVITIES))],
            'notify' => ['required', Rule::in(array_keys(Capabilities::NOTIFY))],
            'mode' => ['required', Rule::in(array_keys(Capabilities::MODES))],
        ]);
        $this->monitoring->saveSettings($organisation, $request->user(), $repository, $capability, [...$values, 'enabled' => (bool) $values['enabled']]);

        return $back->with('status', $about['label'].' saved'.($repository ? ' for '.$repository->full_name : '').'.');
    }

    private function organisation(Request $request): Organisation
    {
        $organisation = $this->current->for($request->user()) ?? abort(404);
        $this->authorize('manageIntegrations', $organisation);

        return $organisation;
    }

    private function repository(Request $request, Organisation $organisation): ?ProjectRepository
    {
        return $request->filled('repository') ? ($this->monitoring->repositories($organisation)->get((int) $request->input('repository')) ?? abort(404)) : null;
    }
}
