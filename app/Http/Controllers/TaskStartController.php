<?php

namespace App\Http\Controllers;

use App\Http\Requests\StartTaskRequest;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Services\Billing\Billing;
use App\Services\CurrentOrganisation;
use App\Services\ProjectService;
use App\Services\Tasks\TaskService;
use App\Services\Workflows\WorkflowService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * Starting a task from anywhere in the app: the person chooses repositories, not a project. The
 * task is filed under its main repository's group behind the scenes.
 */
class TaskStartController extends Controller
{
    public function __construct(
        private readonly CurrentOrganisation $current,
        private readonly TaskService $tasks,
        private readonly Billing $billing,
        private readonly ProjectService $projects,
        private readonly WorkflowService $workflows,
    ) {}

    public function create(Request $request): View
    {
        $organisation = $this->organisation($request);
        abort_unless((bool) $organisation->roleOf($request->user())?->canCreateTasks(), 403);

        $repositories = $this->repositories($organisation)->with(['project.organisation', 'workflow'])->orderBy('full_name')->get();
        $workflows = $organisation->workflows()->with('latestVersion')->orderByDesc('is_default')->orderBy('name')->get();
        $selected = $repositories->firstWhere('id', (int) old('repository_id', $request->query('repository'))) ?? ($repositories->count() === 1 ? $repositories->first() : null);

        return view('tasks.start', [
            'organisation' => $organisation,
            'repositories' => $repositories,
            'workflows' => $workflows,
            'selected' => $selected,
            'chosen' => collect([$selected?->id, ...array_map('intval', (array) old('also', []))])->filter()->unique()
                ->map(fn (int $id) => $repositories->firstWhere('id', $id))->filter()->values(),
            // What each repository's own workflow asks for, so the form can show the policy checks as people choose.
            // The server applies the same rule again when the task starts (WorkflowService::versionForTask).
            'policies' => [
                'repositories' => $repositories->mapWithKeys(function (ProjectRepository $repository) {
                    $version = $this->workflows->currentVersionFor($repository);

                    return [$repository->id => ['name' => $repository->full_name, 'workflow' => $version->workflow->name, 'version' => $version->version, 'approvals' => $version->settings()->planApprovals]];
                }),
                'workflows' => $workflows->filter->latestVersion->mapWithKeys(fn ($workflow) => [$workflow->id => [
                    'name' => $workflow->name, 'version' => $workflow->latestVersion->version, 'approvals' => $workflow->latestVersion->settings()->planApprovals,
                ]]),
            ],
            'ticketGroups' => $organisation->projects()->whereHas('repositories')->orderBy('name')->get(['id', 'name']),
            'hasKey' => $organisation->aiCredentials()->exists(),
            'planLimit' => $this->billing->taskBlockReason($organisation),
            'canAddRepository' => $request->user()->can('createProject', $organisation),
        ]);
    }

    public function store(StartTaskRequest $request): RedirectResponse
    {
        $organisation = $this->organisation($request);
        $data = $request->validated();

        // Looked up inside the team, so an id from another team is simply not found.
        $repository = $this->repositories($organisation)->with('project')->findOrFail($data['repository_id']);
        $project = $repository->project;
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);

        $also = $this->repositories($organisation)->whereKey($data['also'] ?? [])->get();

        // A workflow from another team is not found, the same as a repository from one.
        $workflow = filled($data['workflow_id'] ?? null) ? $organisation->workflows()->findOrFail($data['workflow_id']) : null;

        try {
            $task = $this->tasks->create($project, $request->user(), $data['title'] ?? null, $data['description'], $repository, $request->boolean('overnight'), $also, $workflow);
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->withErrors([str_contains($e->getMessage(), 'plan approvals') ? 'workflow_id' : 'also' => $e->getMessage()]);
        }

        return redirect()->route('projects.tasks.show', [$project, $task]);
    }

    /**
     * Adding a repository needs somewhere to file it. A team with one group goes straight there; a new
     * team gets its first group made for it, named after the team, so nobody has to invent one.
     */
    public function addRepository(Request $request): RedirectResponse
    {
        $organisation = $this->organisation($request);
        $this->authorize('createProject', $organisation);

        $project = Project::query()->where('organisation_id', $organisation->id)->whereKey((int) $request->query('group'))->first()
            ?? $organisation->projects()->orderBy('id')->first()
            ?? $this->projects->create($organisation, $request->user(), ['name' => $organisation->name]);

        return redirect()->route('projects.repositories.create', $project);
    }

    private function organisation(Request $request): Organisation
    {
        $organisation = $this->current->for($request->user());
        abort_unless($organisation, 404);

        return $organisation;
    }

    /** @return Builder<ProjectRepository> */
    private function repositories(Organisation $organisation): Builder
    {
        return ProjectRepository::query()->whereIn('project_id', $organisation->projects()->select('id'));
    }
}
