<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Services\CurrentOrganisation;
use App\Services\ProjectSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ProjectController extends Controller
{
    public function __construct(
        private readonly CurrentOrganisation $current,
    ) {}

    /** Projects and groups aren't shown any more (21 Dec 2026): old links land on Repositories. */
    public function index(): RedirectResponse
    {
        return redirect()->route('repositories.index');
    }

    /**
     * Repository defaults: the team's Jira, issue, hosting, log and branch settings, which every
     * repository follows unless its own settings say otherwise.
     */
    public function defaults(Request $request, ProjectSettings $settings): View|RedirectResponse
    {
        $organisation = $this->current->for($request->user());
        abort_unless($organisation, 404);
        $project = $organisation->projects()->orderBy('id')->first();

        if ($project === null) {
            // Nothing to set until the first repository arrives; the workspace is made with it.
            return redirect()->route('repositories.index')->with('status', 'Add a repository first, then set the defaults it follows.');
        }

        return $this->settings($request, $project, $settings);
    }

    /** Projects are gone from the product (A57); an old link to one lands on the team's tasks. */
    public function show(Request $request, Project $project): RedirectResponse
    {
        $this->authorize('view', $project);

        return redirect()->route('tasks.index', ['scope' => $request->boolean('archived') ? 'archived' : 'all']);
    }

    public function settings(Request $request, Project $project, ProjectSettings $settings): View
    {
        $this->authorize('view', $project);
        $this->authorize('update', $project);

        return view('projects.settings', [
            'project' => $project,
            'canCreateTask' => $request->user()->can('createTask', $project),
            'taskCount' => $project->tasks()->count(),
            ...$settings->for($project, $request->user()),
        ]);
    }
}
