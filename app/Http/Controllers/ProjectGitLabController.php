<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Services\GitLab\GitLabClient;
use App\Services\GitLab\GitLabConnectionService;
use App\Services\ProjectRepositoryService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProjectGitLabController extends Controller
{
    public function __construct(
        private readonly GitLabClient $gitlab,
        private readonly GitLabConnectionService $connections,
        private readonly ProjectRepositoryService $repositories,
    ) {}

    public function connect(Request $request, Project $project): RedirectResponse
    {
        $this->authorize('update', $project);

        $data = $request->validate([
            'host' => ['required', 'string', Rule::in($this->gitlab->hosts())],
            'token' => ['required', 'string', 'min:20', 'max:255'],
        ]);

        $connection = $this->connections->save($project->organisation, $request->user(), $data['host'], trim($data['token']));

        return redirect()->route('projects.repositories.create', $project)
            ->with('status', "GitLab token saved. Pilot will read {$connection->host} as {$connection->gitlab_username}.");
    }

    public function disconnect(Request $request, Project $project): RedirectResponse
    {
        $this->authorize('update', $project);

        $data = $request->validate(['host' => ['required', 'string']]);
        $connection = $this->connections->connectionFor($project->organisation, $request->user(), $data['host']) ?? abort(404);

        $this->connections->remove($connection, $request->user());

        return redirect()->route('projects.repositories.create', $project)->with('status', "Your {$connection->host} token was removed.");
    }

    public function store(Request $request, Project $project): RedirectResponse
    {
        $this->authorize('update', $project);

        $data = $request->validate([
            'host' => ['required', 'string'],
            'gitlab_project_id' => ['required', 'integer'],
        ]);

        $connection = $this->connections->connectionFor($project->organisation, $request->user(), $data['host']) ?? abort(404);

        try {
            $repository = $this->repositories->addFromGitLab($project, $request->user(), $connection, (int) $data['gitlab_project_id']);
        } catch (RequestException|ConnectionException) {
            return back()->with('error', "{$connection->host} could not be reached. Please try again.");
        }

        return redirect()->route('projects.show', $project)->with('status', "Added {$repository->full_name}.");
    }
}
