<?php

namespace App\Http\Controllers;

use App\Models\JiraAccountMatch;
use App\Models\JiraProjectLink;
use App\Models\Organisation;
use App\Services\CurrentOrganisation;
use App\Services\Jira\JiraApp;
use App\Services\Jira\JiraClient;
use App\Services\Jira\JiraConnectionService;
use App\Services\Jira\JiraNeedsReconnect;
use App\Services\Jira\JiraPeople;
use App\Services\Workflows\WorkflowService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;
use InvalidArgumentException;

class JiraConnectionController extends Controller
{
    private const SESSION_KEY = 'jira_connect';

    private const UNREACHABLE = 'Atlassian could not be reached. Please try again.';

    public function __construct(
        private readonly CurrentOrganisation $current,
        private readonly JiraClient $jira,
        private readonly JiraConnectionService $connections,
        private readonly JiraApp $app,
        private readonly WorkflowService $workflows,
    ) {}

    public function show(Request $request): View
    {
        $organisation = $this->organisation($request);
        $connection = $this->connections->connectionFor($organisation, $request->user());
        $sites = [];
        $error = null;

        if ($connection && ! $organisation->hasJiraSite() && $request->user()->can('manageIntegrations', $organisation)) {
            try {
                $sites = $this->connections->sitesFor($connection);
            } catch (JiraNeedsReconnect $e) {
                $this->connections->unlink($organisation, $request->user());
                $connection = null;
                $error = $e->getMessage();
            } catch (RequestException|ConnectionException) {
                $error = self::UNREACHABLE;
            }
        }

        $projects = $organisation->hasJiraSite() ? $organisation->projects()->with('jiraLinks')->orderBy('name')->get()->filter(fn ($project) => $request->user()->can('update', $project))->values() : collect();

        return view('settings.jira', [
            'organisation' => $organisation,
            'configured' => $this->jira->isConfigured(),
            'connection' => $connection,
            'sites' => $sites,
            'projects' => $projects,
            'jiraRoutes' => $projects->flatMap->jiraLinks->map(function (JiraProjectLink $link) use ($organisation) {
                $repository = $link->repositoryForTickets();
                $workflow = $repository ? $this->workflows->workflowFor($repository) : $this->workflows->defaultFor($organisation);

                return [
                    'link' => $link, 'repository' => $repository, 'workflow' => $workflow, 'support' => $link->purpose === JiraProjectLink::PURPOSE_SUPPORT,
                    'set' => $link->following($workflow->latestVersion->settings())->followsThrough(),
                ];
            }),
            'accountMatches' => $organisation->jiraAccountMatches()->with(['user:id,name', 'confirmer:id,name'])->get()->sortBy('user.name'),
            'canRemoveMatches' => $organisation->canApprovePlans($request->user()),
            'linkedCount' => $organisation->jiraConnections()->count(),
            'appConfigured' => $this->app->isConfigured(),
            'appInstallation' => $this->app->installationFor($organisation),
            'error' => $error,
        ]);
    }

    /** The people who can confirm an account can take it back, and so can the person it is about. */
    public function removeMatch(Request $request, JiraAccountMatch $match, JiraPeople $people): RedirectResponse
    {
        $organisation = $this->organisation($request);
        abort_unless($match->organisation_id === $organisation->id, 404);
        abort_unless($organisation->canApprovePlans($request->user()) || $match->user_id === $request->user()->id, 403);
        $people->remove($match, $request->user());

        return redirect()->route('settings.jira')->with('status', "Removed. Pilot no longer uses that Jira account for {$match->user->name}.");
    }

    public function connect(Request $request): RedirectResponse
    {
        abort_unless($this->jira->isConfigured(), 404);
        $organisation = $this->organisation($request);

        $request->session()->put(self::SESSION_KEY, ['organisation_id' => $organisation->id, 'state' => $state = Str::random(40), 'new_task' => $request->boolean('new_task')]);

        return redirect()->away($this->jira->authorizeUrl($state));
    }

    public function callback(Request $request): RedirectResponse
    {
        $pending = $request->session()->pull(self::SESSION_KEY);
        // Someone who came from New task goes back there, whether or not it worked.
        $back = ($pending['new_task'] ?? false) ? route('tasks.new', ['connect' => 1]) : route('settings.jira');

        if (! $pending || ! hash_equals($pending['state'], (string) $request->query('state'))) {
            return $this->fail($back, 'That Atlassian link has expired. Start again from Pilot.');
        }

        if ($request->filled('error')) {
            return $this->fail($back, 'Atlassian sign-in was cancelled, so nothing was connected.');
        }

        // Re-check membership: the person may have been removed or switched team while on Atlassian.
        $organisation = $request->user()->organisations()->whereKey($pending['organisation_id'])->first();

        if (! $organisation || ! $request->filled('code')) {
            return $this->fail($back, 'Atlassian did not finish the sign-in. Please try again.');
        }

        try {
            $sites = $this->connections->complete($organisation, $request->user(), (string) $request->query('code'));
        } catch (InvalidArgumentException|JiraNeedsReconnect $e) {
            return $this->fail($back, $e->getMessage());
        } catch (RequestException|ConnectionException) {
            return $this->fail($back, self::UNREACHABLE);
        }

        // A team without a site still has to choose one, which only Jira settings offers.
        return redirect()->to($sites === [] ? $back : route('settings.jira'))->with('status', $sites === []
            ? 'Your Atlassian account is linked.'
            : 'Your Atlassian account is linked. Now choose which Jira site this team uses.');
    }

    public function chooseSite(Request $request): RedirectResponse
    {
        $organisation = $this->organisation($request);
        $this->authorize('manageIntegrations', $organisation);
        abort_if($organisation->hasJiraSite(), 409);

        $data = $request->validate(['cloud_id' => ['required', 'string', 'max:100']]);

        try {
            $this->connections->chooseSite($organisation, $request->user(), $data['cloud_id']);
        } catch (InvalidArgumentException|JiraNeedsReconnect $e) {
            return back()->with('error', $e->getMessage());
        } catch (RequestException|ConnectionException) {
            return back()->with('error', self::UNREACHABLE);
        }

        return back()->with('status', "This team now uses {$organisation->jira_site_name}.");
    }

    public function disconnectSite(Request $request): RedirectResponse
    {
        $organisation = $this->organisation($request);
        $this->authorize('manageIntegrations', $organisation);

        $this->connections->disconnectSite($organisation, $request->user());

        return back()->with('status', 'Jira is disconnected. Everyone\'s Atlassian links for this team were removed.');
    }

    public function unlink(Request $request): RedirectResponse
    {
        $organisation = $this->organisation($request);
        $this->connections->unlink($organisation, $request->user());

        return back()->with('status', 'Your Atlassian account is unlinked from this team.');
    }

    private function organisation(Request $request): Organisation
    {
        $organisation = $this->current->for($request->user());
        abort_unless($organisation, 404);

        return $organisation;
    }

    private function fail(string $url, string $message): RedirectResponse
    {
        return redirect()->to($url)->with('error', $message);
    }
}
