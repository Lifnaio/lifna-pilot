<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreTaskRequest;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Services\Billing\Billing;
use App\Services\Hosting\PreviewFinder;
use App\Services\Jira\JiraFollowThrough;
use App\Services\Jira\JiraTicketStatus;
use App\Services\Tasks\ConflictResolver;
use App\Services\Tasks\OvernightPlanner;
use App\Services\Tasks\PullRequestSync;
use App\Services\Tasks\TaskCollaborators;
use App\Services\Tasks\TaskLiveSite;
use App\Services\Tasks\TaskProgress;
use App\Services\Tasks\TaskService;
use App\Services\Tasks\TicketCreator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TaskController extends Controller
{
    public function __construct(
        private readonly TaskService $tasks,
        private readonly TaskProgress $progress,
        private readonly PullRequestSync $pullRequests,
        private readonly ConflictResolver $conflicts,
        private readonly OvernightPlanner $overnight,
        private readonly PreviewFinder $previews,
        private readonly Billing $billing,
        private readonly TaskCollaborators $collaborators,
        private readonly JiraFollowThrough $jira,
        private readonly TaskLiveSite $liveSite,
        private readonly JiraTicketStatus $tickets,
        private readonly TicketCreator $ticketCreator,
    ) {}

    public function create(Request $request, Project $project): View|RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);

        $repositories = $project->repositories()->orderBy('full_name')->get();

        // Most work arrives as a ticket, so New task starts there once a repository brings GitHub issues (and Jira, if linked).
        if ($repositories->isNotEmpty() && ! $request->boolean('write')) {
            return redirect()->route('projects.tickets', $project);
        }

        return view('tasks.create', [
            'project' => $project,
            'repositories' => $repositories,
            'hasKey' => $project->organisation->aiCredentials()->exists(),
            'planLimit' => $this->billing->taskBlockReason($project->organisation),
        ]);
    }

    public function store(StoreTaskRequest $request, Project $project): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);
        $data = $request->validated();

        $repository = isset($data['repository_id'])
            ? $project->repositories()->findOrFail($data['repository_id'])
            : null;

        $task = $this->tasks->create($project, $request->user(), $data['title'] ?? null, $data['description'], $repository, $request->boolean('overnight'));

        return redirect()->route('projects.tasks.show', [$project, $task]);
    }

    public function show(Request $request, Project $project, Task $task): View
    {
        $this->authorize('view', $project);

        // Only on the full page: the chat partial is polled and shouldn't call the hosting platform.
        $canShare = $this->collaborators->canShare($task, $request->user());

        return view('tasks.show', [
            ...$this->viewData($request, $project, $task),
            'preview' => $this->previews->for($task),
            'jiraUpdate' => $this->jira->lastUpdate($task),
            'canMoveToUat' => $this->jira->canMoveToUat($task),
            'collaborators' => $this->collaborators->current($task),
            'canShare' => $canShare,
            'canArchive' => $request->user()->can('archive', $task),
            'ticketDestinations' => $request->user()->can('createTask', $project) ? $this->ticketCreator->destinations($task, $request->user()) : ['options' => [], 'link_jira' => false],
            'shareCandidates' => $canShare ? $this->collaborators->candidates($task) : collect(),
            'mentionPeople' => $this->mentionPeople($request, $task, $canShare),
        ]);
    }

    public function messages(Request $request, Project $project, Task $task): View
    {
        $this->authorize('view', $project);

        return view('tasks.partials.chat', $this->viewData($request, $project, $task));
    }

    /**
     * Who the chat box suggests after "@": people on the task, plus teammates who could be added
     * when this person may add them. Never anyone outside the team.
     *
     * @return list<array{name: string, hint: string}>
     */
    private function mentionPeople(Request $request, Task $task, bool $canShare): array
    {
        return $this->collaborators->mentionable($task)
            ->reject(fn (User $person) => $person->is($request->user()))
            ->map(fn (User $person) => ['person' => $person, 'on' => $task->involves($person)])
            ->filter(fn ($row) => $row['on'] || $canShare)
            ->map(fn ($row) => ['name' => $row['person']->name, 'hint' => $row['on'] ? 'On this task' : $row['person']->membership->role->label().', will be added'])
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    private function viewData(Request $request, Project $project, Task $task): array
    {
        $this->tasks->recoverStalled($task);
        $this->pullRequests->refresh($task);
        $this->tickets->refreshForPage($task);
        // The check may have finished the task, started a fix or found failing checks.
        $task->refresh();
        $this->overnight->pollTask($task);

        $messages = $task->messages()->with('user:id,name,github_user_id', 'images', 'helperRuns')->get();
        $notes = $task->notes()->with('author:id,name,github_user_id')->get();

        return [
            'project' => $project,
            'task' => $task->load('creator:id,name,github_user_id', 'repository'),
            'messages' => $messages,
            'notes' => $notes,
            'noteNames' => User::whereIn('id', $notes->pluck('mentioned_user_ids')->flatten()->unique())->pluck('name', 'id')->all(),
            'pending' => $messages->contains(fn ($m) => $m->isPending()),
            'openQuestions' => $messages->last()?->hasOpenQuestions($messages) ? $messages->last() : null,
            // A task planned ahead overnight is read-only until someone picks the ticket up.
            'canPickUp' => $task->isWaitingForPickup() && $request->user()->can('createTask', $project),
            'canChat' => ! $task->isWaitingForPickup() && $request->user()->can('chat', $task),
            // Deploy logs and refreshing ticket files stay with people who can start tasks, not reviewers added to one.
            'canStartTasks' => ! $task->isWaitingForPickup() && $request->user()->can('createTask', $project),
            'canApprove' => ! $task->isWaitingForPickup() && $request->user()->can('approvePlan', $project),
            'canFixAndPush' => ! $task->isWaitingForPickup() && $request->user()->can('chat', $task) && $this->tasks->canFixAndPush($task, $request->user()),
            'plans' => $task->plans()->with('decider:id,name')->get()->keyBy('task_message_id'),
            'latestPlanId' => $task->latestPlan()?->id,
            'conflictMessageId' => $this->conflicts->openNotice($task, $messages),
            'jiraComments' => $task->jiraComments()->with('poster:id,name')->get()->keyBy('task_message_id'),
            'steps' => $this->progress->steps($task, $request->user()),
            'withSomeoneElse' => $task->ticketHolder($request->user()) !== null,
            // Provider error text can name request internals, so only people who manage the project see it.
            'canSeeErrorDetail' => $request->user()->can('update', $project),
            'canSeeSpend' => $request->user()->can('update', $project) || $task->involves($request->user()),
            'liveSite' => $this->liveSite->available($task) ? $this->liveSite->isOn($task) : null,
            'liveSiteLabel' => $this->liveSite->label($task),
            'liveSiteShortLabel' => $this->liveSite->shortLabel($task),
            'logsNotSetUp' => $this->liveSite->logsNotSetUp($task),
            'canSetUpLogs' => $request->user()->can('manageIntegrations', $project->organisation),
        ];
    }
}
