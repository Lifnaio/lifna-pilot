<?php

namespace App\Http\Controllers;

use App\Models\Organisation;
use App\Services\CurrentOrganisation;
use App\Services\Hosting\HostingConnectionService;
use App\Services\Hosting\HostingProvider;
use App\Services\Hosting\HostingProviders;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class HostingSettingsController extends Controller
{
    public function __construct(
        private readonly CurrentOrganisation $current,
        private readonly HostingProviders $providers,
        private readonly HostingConnectionService $connections,
    ) {}

    public function show(Request $request): View
    {
        $organisation = $this->organisation($request);

        return view('settings.hosting', [
            'organisation' => $organisation,
            'providers' => $this->providers->all(),
            'connections' => $organisation->hostingConnections()->get()->keyBy('provider'),
        ]);
    }

    public function update(Request $request, string $provider): RedirectResponse
    {
        $organisation = $this->organisation($request);
        $provider = $this->provider($provider);

        $data = $request->validate(['credential' => ['required', 'string', 'min:20', 'max:255']]);

        $this->connections->save($organisation, $request->user(), $provider, trim($data['credential']));

        return redirect()->route('settings.hosting')->with('status', $provider->name().' token saved and verified.');
    }

    public function destroy(Request $request, string $provider): RedirectResponse
    {
        $organisation = $this->organisation($request);
        $provider = $this->provider($provider);

        $this->connections->remove($organisation->hostingConnections()->where('provider', $provider->key())->firstOrFail(), $request->user());

        return redirect()->route('settings.hosting')->with('status', $provider->name().($provider->key() === 'lifna' ? ' disconnected.' : ' token removed.'));
    }

    private function provider(string $key): HostingProvider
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
