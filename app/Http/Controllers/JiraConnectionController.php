<?php

namespace App\Http\Controllers;

use App\Models\JiraProjectLink;
use App\Models\Organisation;
use App\Services\CurrentOrganisation;
use App\Services\Jira\JiraApp;
use App\Services\Jira\JiraClient;
use App\Services\Jira\JiraConnectionService;
use App\Services\Jira\JiraNeedsReconnect;
use App\Services\Jira\JiraProjectLinks;
use App\Services\Tasks\JiraIssueImporter;
use App\Services\Tasks\JiraPickup;
use App\Services\Tasks\PlanAhead;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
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
        private readonly JiraIssueImporter $importer,
        private readonly JiraProjectLinks $links,
        private readonly JiraPickup $pickup,
        private readonly PlanAhead $planAhead,
        private readonly JiraApp $app,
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

        $projects = $organisation->hasJiraSite() ? $organisation->projects()->with(['jiraLinks.pickupUser', 'jiraLinks.planAheadUser', 'repositories' => fn ($query) => $query->orderBy('full_name')])->orderBy('name')->get()->filter(fn ($project) => $request->user()->can('update', $project))->values() : collect();
        $jiraProjects = [];
        $linkStatuses = [];

        if ($connection && $projects->isNotEmpty()) {
            try {
                $jiraProjects = $this->importer->jiraProjects($organisation, $connection);

            } catch (JiraNeedsReconnect|RequestException|ConnectionException) {
                // The mapping falls back to typing project keys.
            }

            foreach ($projects->flatMap->jiraLinks->unique('jira_project_key') as $link) {
                try {
                    $linkStatuses[$link->jira_project_key] = $this->importer->jiraStatuses($link->project, $connection, $link->jira_project_key);
                } catch (JiraNeedsReconnect|RequestException|ConnectionException) {
                    // That project's saved statuses are kept as they are, and the page says why they can't be changed.
                }
            }
        }

        return view('settings.jira', [
            'organisation' => $organisation,
            'configured' => $this->jira->isConfigured(),
            'connection' => $connection,
            'sites' => $sites,
            'projects' => $projects,
            'jiraProjects' => $jiraProjects,
            'linkStatuses' => $linkStatuses,
            'pickupBlockers' => $projects->flatMap->jiraLinks->mapWithKeys(fn ($link) => [$link->id => $this->pickup->blocker($link)]),
            'planAheadBlockers' => $projects->flatMap->jiraLinks->mapWithKeys(fn ($link) => [$link->id => $this->planAhead->blocker($link)]),
            'pickupLabel' => config('pilot.jira.pickup_label'),
            'linkedCount' => $organisation->jiraConnections()->count(),
            'appConfigured' => $this->app->isConfigured(),
            'appInstallation' => $this->app->installationFor($organisation),
            'error' => $error,
        ]);
    }

    public function connect(Request $request): RedirectResponse
    {
        abort_unless($this->jira->isConfigured(), 404);
        $organisation = $this->organisation($request);

        $request->session()->put(self::SESSION_KEY, ['organisation_id' => $organisation->id, 'state' => $state = Str::random(40)]);

        return redirect()->away($this->jira->authorizeUrl($state));
    }

    public function callback(Request $request): RedirectResponse
    {
        $pending = $request->session()->pull(self::SESSION_KEY);

        if (! $pending || ! hash_equals($pending['state'], (string) $request->query('state'))) {
            return $this->fail('That Atlassian link has expired. Start again from Pilot.');
        }

        if ($request->filled('error')) {
            return $this->fail('Atlassian sign-in was cancelled, so nothing was connected.');
        }

        // Re-check membership: the person may have been removed or switched team while on Atlassian.
        $organisation = $request->user()->organisations()->whereKey($pending['organisation_id'])->first();

        if (! $organisation || ! $request->filled('code')) {
            return $this->fail('Atlassian did not finish the sign-in. Please try again.');
        }

        try {
            $sites = $this->connections->complete($organisation, $request->user(), (string) $request->query('code'));
        } catch (InvalidArgumentException|JiraNeedsReconnect $e) {
            return $this->fail($e->getMessage());
        } catch (RequestException|ConnectionException) {
            return $this->fail(self::UNREACHABLE);
        }

        return redirect()->route('settings.jira')->with('status', $sites === []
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

    public function linkProjects(Request $request): RedirectResponse
    {
        $organisation = $this->organisation($request);
        abort_unless($organisation->hasJiraSite(), 404);

        $data = $request->validate([
            'links' => ['required', 'array', 'max:500'],
            'links.*' => ['array', 'max:'.(JiraProjectLinks::MAX_LINKS + 1)],
            'links.*.*.key' => ['nullable', 'string', 'max:50', 'regex:/^[A-Za-z][A-Za-z0-9_]{0,49}$/'],
            'links.*.*.purpose' => ['nullable', Rule::in(array_keys(JiraProjectLink::PURPOSES))],
            'links.*.*.pickup' => ['sometimes', 'boolean'],
            'links.*.*.overnight' => ['sometimes', 'boolean'],
            'links.*.*.remove' => ['sometimes', 'boolean'],
            'links.*.*.filter_label' => ['nullable', 'string', 'max:100', 'regex:'.JiraIssueImporter::LABEL_PATTERN],
            'links.*.*.hidden_statuses' => ['sometimes', 'array', 'max:'.JiraProjectLink::MAX_HIDDEN_STATUSES],
            'links.*.*.hidden_statuses.*' => ['string', 'regex:'.JiraIssueImporter::STATUS_NUMBER_PATTERN],
            'links.*.*.trigger' => ['nullable', Rule::in(JiraProjectLink::TRIGGERS)],
            'links.*.*.pickup_statuses' => ['sometimes', 'array', 'max:'.JiraProjectLink::MAX_HIDDEN_STATUSES],
            'links.*.*.pickup_statuses.*' => ['string', 'regex:'.JiraIssueImporter::STATUS_NUMBER_PATTERN],
            'links.*.*.moves' => ['sometimes', 'array:'.implode(',', array_keys(JiraProjectLink::STAGES))],
            'links.*.*.moves.*' => ['nullable', 'string', 'regex:'.JiraIssueImporter::STATUS_NUMBER_PATTERN],
            'links.*.*.comment_on_pr' => ['sometimes', 'boolean'],
            'links.*.*.comment_on_plan' => ['sometimes', 'boolean'],
            'links.*.*.comment_test_steps' => ['sometimes', 'boolean'],
            'links.*.*.plan_ahead' => ['sometimes', 'boolean'],
            'links.*.*.plan_ahead_per_night' => ['sometimes', 'integer', 'min:1', 'max:'.JiraProjectLink::MAX_PLAN_AHEAD_PER_NIGHT],
            'links.*.*.plan_ahead_comment' => ['sometimes', 'boolean'],
            'routes' => ['sometimes', 'array', 'max:500'],
            'routes.*' => ['array', 'max:100'],
            'routes.*.*' => ['nullable', 'string', 'max:1000', 'regex:/^[A-Za-z0-9_.,\s-]*$/'],
            'default_repository' => ['sometimes', 'array', 'max:500'],
            'default_repository.*' => ['nullable', 'integer'],
        ], [
            'routes.*.*.regex' => 'Labels are letters, numbers, dots, dashes and underscores, separated by commas.',
            'links.*.*.key.regex' => 'A Jira project key is letters and numbers, like SHOP.',
            'links.*.*.filter_label.regex' => 'A Jira label is letters, numbers, dots, dashes and underscores.',
        ]);

        foreach ($organisation->projects()->whereIn('id', array_keys($data['links']))->get() as $project) {
            if ($request->user()->can('update', $project)) {
                $this->links->sync($project, $request->user(), array_map(fn (array $link) => [
                    'key' => empty($link['remove']) ? (string) ($link['key'] ?? '') : '',
                    'purpose' => $link['purpose'] ?? null,
                    'pickup' => (bool) ($link['pickup'] ?? false),
                    'overnight' => (bool) ($link['overnight'] ?? false),
                    'filter_label' => (string) ($link['filter_label'] ?? ''),
                    'hidden_statuses' => array_values($link['hidden_statuses'] ?? []),
                    'trigger' => $link['trigger'] ?? null,
                    'pickup_statuses' => array_values($link['pickup_statuses'] ?? []),
                    'moves' => $link['moves'] ?? [],
                    'comment_on_pr' => (bool) ($link['comment_on_pr'] ?? false),
                    'comment_on_plan' => (bool) ($link['comment_on_plan'] ?? false),
                    'comment_test_steps' => (bool) ($link['comment_test_steps'] ?? false),
                    'plan_ahead' => (bool) ($link['plan_ahead'] ?? false),
                    'plan_ahead_per_night' => (int) ($link['plan_ahead_per_night'] ?? 10),
                    'plan_ahead_comment' => (bool) ($link['plan_ahead_comment'] ?? false),
                ], array_values($data['links'][$project->id])));

                if (isset($data['routes'][$project->id]) || isset($data['default_repository'][$project->id])) {
                    $this->links->syncRoutes($project, $request->user(), array_map(fn ($labels) => (string) $labels, $data['routes'][$project->id] ?? []), isset($data['default_repository'][$project->id]) ? (int) $data['default_repository'][$project->id] : null);
                }
            }
        }

        return redirect()->route('settings.jira')->with('status', 'Jira projects saved.');
    }

    private function organisation(Request $request): Organisation
    {
        $organisation = $this->current->for($request->user());
        abort_unless($organisation, 404);

        return $organisation;
    }

    private function fail(string $message): RedirectResponse
    {
        return redirect()->route('settings.jira')->with('error', $message);
    }
}
