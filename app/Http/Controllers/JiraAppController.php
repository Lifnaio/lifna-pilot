<?php

namespace App\Http\Controllers;

use App\Models\Organisation;
use App\Services\CurrentOrganisation;
use App\Services\Jira\JiraApp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class JiraAppController extends Controller
{
    public function __construct(
        private readonly CurrentOrganisation $current,
        private readonly JiraApp $app,
    ) {}

    /** Forge calls this on install, upgrade and every hour, carrying the app's token for one Jira site. */
    public function receive(Request $request): Response
    {
        abort_unless($this->app->isConfigured(), 404);

        try {
            $this->app->receive((string) $request->header('Authorization'), (string) $request->header('x-forge-oauth-system'));
        } catch (InvalidArgumentException $e) {
            Log::notice('Rejected a Forge call.', ['reason' => $e->getMessage()]);

            return response()->noContent(401);
        }

        return response()->noContent();
    }

    public function enable(Request $request): RedirectResponse
    {
        $organisation = $this->organisation($request);
        $this->authorize('manageIntegrations', $organisation);

        try {
            $this->app->enable($organisation, $request->user());
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', 'Pilot now works in Jira as the Pilot app.');
    }

    public function disable(Request $request): RedirectResponse
    {
        $organisation = $this->organisation($request);
        $this->authorize('manageIntegrations', $organisation);

        $this->app->disable($organisation, $request->user());

        return back()->with('status', 'Pilot works in Jira as the people who pick up tickets again.');
    }

    private function organisation(Request $request): Organisation
    {
        $organisation = $this->current->for($request->user());
        abort_unless($organisation && $organisation->hasJiraSite(), 404);

        return $organisation;
    }
}
