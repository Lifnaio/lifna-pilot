<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\ProjectRepository;
use App\Services\Billing\Billing;
use App\Services\GitHub\GitHubApp;
use App\Services\GitLab\GitLabClient;
use App\Services\GitLab\GitLabConnectionService;
use App\Services\Monitoring\Finding;
use App\Services\Monitoring\Monitoring;
use App\Services\ProjectRepositoryService;
use App\Services\Reports\Dashboard;
use App\Services\Testing\Testing;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ProjectRepositoryController extends Controller
{
    public function __construct(private readonly ProjectRepositoryService $repositories) {}

    public function index(Request $request, Project $project, Monitoring $monitoring, Testing $testing): View
    {
        $this->authorize('view', $project);
        $watching = Monitoring::enabled() ? [
            'sites' => $monitoring->sites($project->organisation, $request->user()),
            'findings' => $monitoring->findings($project->organisation, $request->user())->filter(fn (Finding $finding) => $finding->status->isActive())->sortBy(fn (Finding $finding) => $finding->severity->rank()),
            'runs' => $testing->runs($project->organisation, $request->user()),
        ] : null;

        return view('projects.repositories.index', [
            'project' => $project,
            'repositories' => $project->repositories()->orderBy('full_name')->with(['siteFindings' => fn ($query) => $query->open()->latest('opened_at'), 'vulnerabilities' => fn ($query) => $query->open()->with('task:id,project_id,title,status'), 'workflow'])->get(),
            'watching' => $watching,
            'canUpdate' => $request->user()->can('update', $project),
            'canCreateTask' => $request->user()->can('createTask', $project),
        ]);
    }

    public function create(Request $request, Project $project, GitHubApp $github, GitLabClient $gitlab, GitLabConnectionService $connections): View
    {
        $this->authorize('update', $project);

        try {
            $available = $github->isConfigured() ? $this->repositories->available($project) : [];
            $error = null;
        } catch (RequestException) {
            $available = [];
            $error = 'GitHub could not be reached. Please try again.';
        }

        $gitlabSites = collect($gitlab->hosts())->map(function (string $host) use ($request, $project, $connections) {
            $connection = $connections->connectionFor($project->organisation, $request->user(), $host);
            $projects = [];
            $error = null;

            if ($connection) {
                try {
                    $projects = $this->repositories->availableOnGitLab($project, $connection);
                } catch (RequestException $e) {
                    $error = in_array($e->response->status(), [401, 403], true)
                        ? "{$host} no longer accepts your token. It may have expired: save a new one below."
                        : "{$host} could not be reached. Please try again.";
                } catch (ConnectionException) {
                    $error = "{$host} could not be reached. Please try again.";
                }
            }

            return ['host' => $host, 'connection' => $connection, 'projects' => $projects, 'error' => $error];
        })->all();

        return view('projects.repositories.create', [
            'project' => $project,
            'gitlabSites' => $gitlabSites,
            'available' => $available,
            'githubConfigured' => $github->isConfigured(),
            'loadError' => $error,
            'planLimit' => app(Billing::class)->repositoryBlockReason($project->organisation),
        ]);
    }

    public function store(Request $request, Project $project, GitLabConnectionService $connections): RedirectResponse
    {
        $this->authorize('update', $project);

        // One picker covers every source, so each option names its own: github:{installation}:{repository} or gitlab:{host}:{project}.
        $data = $request->validate([
            'source' => ['required', 'string', 'max:300', 'regex:/^(github:\d+|gitlab:[a-z0-9.-]+):\d+$/i'],
        ], ['source.*' => 'Choose a repository.']);

        [$kind, $account, $id] = explode(':', $data['source']);

        if ($kind === 'github') {
            $installation = $project->organisation->githubInstallations()->findOrFail((int) $account);

            try {
                $repository = $this->repositories->add($project, $request->user(), $installation, (int) $id);
            } catch (RequestException|ConnectionException) {
                return back()->with('error', 'GitHub could not be reached. Please try again.');
            }
        } else {
            $connection = $connections->connectionFor($project->organisation, $request->user(), strtolower($account)) ?? abort(404);

            try {
                $repository = $this->repositories->addFromGitLab($project, $request->user(), $connection, (int) $id);
            } catch (RequestException|ConnectionException) {
                return back()->with('error', "{$connection->host} could not be reached. Please try again.");
            }
        }

        if (app(Dashboard::class)->settingUp($project->organisation, $request->user())) {
            return redirect()->route('dashboard')->with('status', "Added {$repository->full_name}.");
        }

        return redirect()->route('projects.repositories.index', $project)->with('status', "Added {$repository->full_name}.");
    }

    public function destroy(Request $request, Project $project, ProjectRepository $repository): RedirectResponse
    {
        $this->authorize('update', $project);

        $this->repositories->remove($repository, $request->user());

        return redirect()->route('projects.repositories.index', $project)->with('status', "Removed {$repository->full_name}.");
    }
}
