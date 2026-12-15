<?php

namespace App\Http\Controllers;

use App\Models\Organisation;
use App\Services\CurrentOrganisation;
use App\Services\Hosting\Lifna\LifnaConnector;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class LifnaConnectionController extends Controller
{
    private const SESSION_KEY = 'lifna_connect';

    public function __construct(
        private readonly CurrentOrganisation $current,
        private readonly LifnaConnector $connector,
    ) {}

    public function start(Request $request): RedirectResponse
    {
        $organisation = $this->organisation($request);
        $data = $request->validate(['lifna_url' => ['required', 'string', 'max:255']]);

        $flow = $this->connector->begin($data['lifna_url'], route('settings.hosting.lifna.callback'));
        $request->session()->put(self::SESSION_KEY, $flow['pending'] + ['organisation_id' => (string) $organisation->id]);

        return redirect()->away($flow['authorize_url']);
    }

    public function callback(Request $request): RedirectResponse
    {
        $organisation = $this->organisation($request);
        $pending = $request->session()->pull(self::SESSION_KEY);

        // The flow must come back to the same team and browser session it started in.
        $valid = is_array($pending)
            && ($pending['organisation_id'] ?? null) === (string) $organisation->id
            && is_string($request->query('state'))
            && hash_equals((string) ($pending['state'] ?? ''), $request->query('state'));

        if (! $valid) {
            return redirect()->route('settings.hosting')->withErrors(['lifna_url' => 'That Lifna sign-in had expired or came from another session. Please connect again.']);
        }

        if (! is_string($request->query('code')) || $request->query('code') === '') {
            return redirect()->route('settings.hosting')->withErrors(['lifna_url' => 'Lifna was not connected: access was denied.']);
        }

        $connection = $this->connector->complete($organisation, $request->user(), $pending, $request->query('code'));

        return redirect()->route('settings.hosting')->with('status', 'Lifna connected: '.$connection->label.'.');
    }

    private function organisation(Request $request): Organisation
    {
        $organisation = $this->current->for($request->user());
        abort_unless($organisation, 404);
        $this->authorize('manageIntegrations', $organisation);

        return $organisation;
    }
}
