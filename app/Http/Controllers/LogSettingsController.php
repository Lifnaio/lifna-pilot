<?php

namespace App\Http\Controllers;

use App\Models\Organisation;
use App\Models\ProjectRepository;
use App\Services\CurrentOrganisation;
use App\Services\Logs\LogConnectionService;
use App\Services\Logs\LogProvider;
use App\Services\Logs\LogProviders;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class LogSettingsController extends Controller
{
    public function __construct(
        private readonly CurrentOrganisation $current,
        private readonly LogProviders $providers,
        private readonly LogConnectionService $connections,
    ) {}

    public function show(Request $request): View
    {
        $organisation = $this->organisation($request);

        return view('settings.logs', [
            'organisation' => $organisation,
            'providers' => $this->providers->all(),
            'connections' => $organisation->logConnections()->get()->keyBy('provider'),
            // Connecting the token isn't enough on its own, so the page shows where search is actually on.
            'repositories' => ProjectRepository::query()
                ->whereIn('project_id', $organisation->projects()->select('id'))
                ->with('project')
                ->orderBy('full_name')
                ->get(),
        ]);
    }

    public function update(Request $request, string $provider): RedirectResponse
    {
        $organisation = $this->organisation($request);
        $provider = $this->provider($provider);

        $data = $request->validate([
            'region' => ['required', 'string', 'max:8'],
            'credential' => ['required', 'string', 'min:20', 'max:255'],
        ]);

        $this->connections->save($organisation, $request->user(), $provider, $data['region'], trim($data['credential']));

        return redirect()->route('settings.logs')->with('status', $provider->name().' token saved and verified.');
    }

    public function destroy(Request $request, string $provider): RedirectResponse
    {
        $organisation = $this->organisation($request);
        $provider = $this->provider($provider);

        $this->connections->remove($organisation->logConnections()->where('provider', $provider->key())->firstOrFail(), $request->user());

        return redirect()->route('settings.logs')->with('status', $provider->name().' token removed, and log search is off for every repository.');
    }

    private function provider(string $key): LogProvider
    {
        return $this->providers->find($key) ?? abort(404);
    }

    private function organisation(Request $request): Organisation
    {
        $organisation = $this->current->for($request->user());
        abort_unless($organisation, 404);
        $this->authorize('manageIntegrations', $organisation);

        return $organisation;
    }
}
