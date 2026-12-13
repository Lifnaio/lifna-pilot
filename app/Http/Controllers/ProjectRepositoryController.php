<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\ProjectRepository;
use App\Services\GitHub\GitHubApp;
use App\Services\ProjectRepositoryService;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ProjectRepositoryController extends Controller
{
    public function __construct(private readonly ProjectRepositoryService $repositories) {}

    public function create(Project $project, GitHubApp $github): View
    {
        $this->authorize('update', $project);

        try {
            $available = $github->isConfigured() ? $this->repositories->available($project) : [];
            $error = null;
        } catch (RequestException) {
            $available = [];
            $error = 'GitHub could not be reached. Please try again.';
        }

        return view('projects.repositories.create', [
            'project' => $project,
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
