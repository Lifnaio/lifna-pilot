<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\ProjectRepository;
use App\Services\GitHub\GitHubApp;
use App\Services\GitLab\GitLabClient;
use App\Services\GitLab\GitLabConnectionService;
use App\Services\ProjectRepositoryService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ProjectRepositoryController extends Controller
{
    public function __construct(private readonly ProjectRepositoryService $repositories) {}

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
        ]);
    }

    public function store(Request $request, Project $project): RedirectResponse
    {
        $this->authorize('update', $project);

        $data = $request->validate([
            'installation_id' => ['required', 'integer'],
            'repository_id' => ['required', 'integer'],
        ]);

        $installation = $project->organisation->githubInstallations()->findOrFail($data['installation_id']);

        try {
            $repository = $this->repositories->add($project, $request->user(), $installation, (int) $data['repository_id']);
        } catch (RequestException) {
            return back()->with('error', 'GitHub could not be reached. Please try again.');
        }

        return redirect()->route('projects.show', $project)->with('status', "Added {$repository->full_name}.");
    }

    public function destroy(Request $request, Project $project, ProjectRepository $repository): RedirectResponse
    {
        $this->authorize('update', $project);

        $this->repositories->remove($repository, $request->user());

        return redirect()->route('projects.show', $project)->with('status', "Removed {$repository->full_name}.");
    }
}
