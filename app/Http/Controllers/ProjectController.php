<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreProjectRequest;
use App\Models\Project;
use App\Services\Billing\Billing;
use App\Services\CurrentOrganisation;
use App\Services\ProjectService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ProjectController extends Controller
{
    public function __construct(
        private readonly CurrentOrganisation $current,
        private readonly ProjectService $projects,
        private readonly Billing $billing,
    ) {}

    public function index(Request $request): View
    {
        $organisation = $this->current->for($request->user());
        abort_unless($organisation, 404);

        return view('projects.index', [
            'organisation' => $organisation,
            'projects' => $organisation->projects()->orderBy('name')->get(),
            'canCreate' => $request->user()->can('createProject', $organisation),
        ]);
    }

    public function create(Request $request): View
    {
        $organisation = $this->current->for($request->user());
        abort_unless($organisation, 404);
        $this->authorize('createProject', $organisation);

        return view('projects.create', [
            'organisation' => $organisation,
            'planLimit' => $this->billing->projectBlockReason($organisation),
        ]);
    }

    public function store(StoreProjectRequest $request): RedirectResponse
    {
        $organisation = $this->current->for($request->user());
        abort_unless($organisation, 404);
        $this->authorize('createProject', $organisation);

        $project = $this->projects->create($organisation, $request->user(), $request->validated());

        return redirect()->route('projects.show', $project)->with('status', 'Project created.');
    }

    public function show(Request $request, Project $project): View
    {
        $this->authorize('view', $project);

        return view('projects.show', [
            'project' => $project,
            'repositories' => $project->repositories()->orderBy('full_name')->with(['siteFindings' => fn ($query) => $query->open()->latest('opened_at')])->get(),
            'canUpdate' => $request->user()->can('update', $project),
            'canCreateTask' => $request->user()->can('createTask', $project),
            'tasks' => $project->tasks()->latest('updated_at')->with('creator:id,name')->limit(50)->get(),
        ]);
    }
}
