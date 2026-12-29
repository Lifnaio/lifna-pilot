<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreTaskRequest;
use App\Models\AiCredential;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\TaskRepository;
use App\Models\TaskTestRun;
use App\Models\TicketSuggestion;
use App\Models\User;
use App\Services\Billing\Billing;
use App\Services\Hosting\PreviewFinder;
use App\Services\Jira\JiraFollowThrough;
use App\Services\Jira\JiraTicketStatus;
use App\Services\Search\RecentTasks;
use App\Services\Tasks\CheckFix;
use App\Services\Tasks\ConflictResolver;
use App\Services\Tasks\DesignChanges;
use App\Services\Tasks\IgnoredChecks;
use App\Services\Tasks\JiraCommentAlerts;
use App\Services\Tasks\MergeReadiness;
use App\Services\Tasks\OvernightPlanner;
use App\Services\Tasks\PlanReviewers;
use App\Services\Tasks\PlanSections;
use App\Services\Tasks\PlanService;
use App\Services\Tasks\PullRequestReview;
use App\Services\Tasks\PullRequestSync;
use App\Services\Tasks\TaskActivity;
use App\Services\Tasks\TaskAttention;
use App\Services\Tasks\TaskCollaborators;
use App\Services\Tasks\TaskDesigns;
use App\Services\Tasks\TaskLifecycle;
use App\Services\Tasks\TaskLiveSite;
use App\Services\Tasks\TaskNextAction;
use App\Services\Tasks\TaskProgress;
use App\Services\Tasks\TaskRepositories;
use App\Services\Tasks\TaskService;
use App\Services\Tasks\TaskTesting;
use App\Services\Tasks\TestingPlace;
use App\Services\Tasks\TicketCreator;
use App\Services\Tasks\TicketDraft;
use App\Services\Tasks\WaitingMessages;
use App\Services\Workflows\WorkflowService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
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
        private readonly TaskAttention $attention,
        private readonly TaskLifecycle $lifecycle,
        private readonly TicketCreator $ticketCreator,
    ) {}

    /** The old per-project form; New task now starts from repositories (tasks.create). */
    public function create(Request $request, Project $project): RedirectResponse
    {
        $this->authorize('view', $project);
        $this->authorize('createTask', $project);

        return redirect()->route('tasks.create');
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

        app(RecentTasks::class)->remember($request, $task);

        // Only on the full page: the chat partial is polled and shouldn't call the hosting platform.
        $data = $this->viewData($request, $project, $task);
        $canShare = $data['canShare'];

        return view('tasks.show', [
            ...$data,
            'designsDue' => app(DesignChanges::class)->isDue($task),
            'preview' => $this->previews->for($task),
            'jiraUpdate' => $this->jira->lastUpdate($task),
            'planNotPosted' => $this->jira->planNotPosted($task),
            'testResultNotPosted' => $this->jira->testResultNotPosted($task),
            'collaborators' => $this->collaborators->current($task),
            'canArchive' => $request->user()->can('archive', $task),
            'ticketDestinations' => $ticketDestinations = $request->user()->can('createTask', $project) ? $this->ticketCreator->destinations($task, $request->user()) : ['options' => [], 'link_jira' => false],
            'ticketDraft' => $this->ticketDraft($request, $task, $ticketDestinations['options']),
            'shareCandidates' => $candidates = $canShare ? $this->collaborators->candidates($task) : collect(),
            'restrictedCandidates' => $candidates->reject(fn ($person) => $this->collaborators->canOpen($task, $person))->pluck('id'),
            'mentionPeople' => $this->mentionPeople($request, $task, $canShare),
            // Changing the model changes what the task costs, so it stays with people who can start tasks.
            'canChooseModel' => $data['canStartTasks'] && count(config('pilot.ai.chat_models')) > 1,
            'chatModels' => config('pilot.ai.chat_models'),
            // What Auto means today: the team's own choice in AI settings, named in the model menu.
            'teamModel' => config('pilot.ai.chat_models')[$project->organisation->aiCredentials()->where('provider', AiCredential::ANTHROPIC)->first()?->chatModel() ?? array_key_first(config('pilot.ai.chat_models'))] ?? null,
        ]);
    }

    /**
     * The ticket this person asked Pilot to write and hasn't created yet, while they could still create it.
     *
     * @param  array<string, string>  $destinations
     * @return array{destination: string, label: string, title: string, description: string, note: ?string}|null
     */
    private function ticketDraft(Request $request, Task $task, array $destinations): ?array
    {
        $draft = $request->query('ticket') === 'draft' ? app(TicketDraft::class)->for($task, $request->user()) : null;
        $label = $destinations[$draft['destination'] ?? ''] ?? null;

        return $label === null ? null : [...$draft, 'label' => $label];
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

    /**
     * Where the work stands in each repository of the task. The main repository's branch, pull request
     * and checks live on the task; the others carry their own.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function repositoryRows(Task $task, ?TaskMessage $checkFix): Collection
    {
        $fixes = app(CheckFix::class);
        $legs = $task->legs();
        $readiness = app(MergeReadiness::class);
        $conflicted = $task->status === Task::STATUS_PR_OPEN ? $readiness->conflictedHead($task) : null;

        if ($legs->count() === 1) {
            return $task->repositories->map(fn ($repository) => [
                'repository' => $repository,
                'primary' => true,
                'branch' => $task->branch,
                'number' => $task->pull_request_number,
                'url' => $task->pull_request_url,
                'checks' => $task->hasOpenPullRequest() ? $task->checks_state : null,
                'failing' => $task->checks_failing,
                ...$this->checkChoices($task),
                'fixing' => $checkFix !== null && $fixes->covers($checkFix, (string) $repository->full_name, $task->checks_sha),
                'conflicts' => $readiness->isConflicted($task, $conflicted),
                'merged' => $task->status === Task::STATUS_MERGED,
                'closed' => $task->status === Task::STATUS_PR_CLOSED,
                'unchanged' => false,
                'order' => null,
            ])->values();
        }

        // Merging stays with people, so the order is advice: each repository names the one to merge before it.
        $waiting = $legs->filter(fn (Task $leg) => $leg->leg->status === null || $leg->leg->status === Task::STATUS_PR_OPEN)->values();

        return $legs->map(function (Task $leg) use ($waiting, $readiness, $conflicted, $checkFix, $fixes) {
            $place = $waiting->search(fn (Task $other) => $other->leg->id === $leg->leg->id);

            return [
                'repository' => $leg->repository,
                'primary' => $leg->leg->primary,
                'branch' => $leg->branch,
                'number' => $leg->pull_request_number,
                'url' => $leg->pull_request_url,
                'checks' => $leg->hasOpenPullRequest() ? $leg->checks_state : null,
                'failing' => $leg->checks_failing,
                ...$this->checkChoices($leg),
                'fixing' => $checkFix !== null && $fixes->covers($checkFix, (string) $leg->repository?->full_name, $leg->checks_sha),
                'conflicts' => $leg->hasOpenPullRequest() && $readiness->isConflicted($leg, $conflicted),
                'merged' => $leg->leg->status === Task::STATUS_MERGED,
                'closed' => $leg->leg->status === Task::STATUS_PR_CLOSED,
                'unchanged' => $leg->leg->status === TaskRepository::STATUS_UNCHANGED,
                'order' => match (true) {
                    $place === false || $waiting->count() < 2 => null,
                    $place === 0 => 'Merge first',
                    default => 'Merge after '.$waiting[$place - 1]->repository->full_name,
                },
            ];
        })->values();
    }

    /**
     * What people can do, or did, about one repository's failing checks besides fixing them (A96).
     *
     * @return array{sha: ?string, ignored: ?array{by_name: string, reason: string}, before: ?array{by_name: string, reason: string}, followUp: ?Task}
     */
    private function checkChoices(Task $leg): array
    {
        $failing = $leg->hasOpenPullRequest() && in_array($leg->checks_state, [Task::CHECKS_FAILING, Task::CHECKS_IGNORED], true);

        $choice = $failing && $leg->checks_ignored !== null ? ['by_name' => $leg->checksIgnoredBy(), 'reason' => $leg->checks_ignored['reason']] : null;

        return [
            'sha' => $leg->checks_sha,
            'ignored' => $leg->checks_state === Task::CHECKS_IGNORED ? $choice : null,
            'before' => $choice !== null && $leg->hasChecksLeftToPeople() ? $choice : null,
            'followUp' => $failing ? app(IgnoredChecks::class)->openFollowUp($leg) : null,
        ];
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

        $messages = $task->messages()->with('user:id,name,github_user_id', 'images', 'files', 'attachedDesigns.latestSnapshot', 'helperRuns')->get();
        $notes = $task->notes()->with('author:id,name,github_user_id')->get();

        $task->load('creator:id,name,github_user_id', 'repository', 'repositories', 'latestMessage', 'workflowVersion.workflow:id,name', 'planReviewer:id,name', 'tester:id,name');
        $task->setRelation('project', $project);

        $data = [
            'project' => $project,
            'task' => $task,
            'attention' => $attention = $this->attention->forUser($request->user(), collect([$task]))->first(),
            // The ticket comment to act on, when that is what this person's task waits for.
            'jiraCommentId' => $attention['state']['reason'] === TaskAttention::JIRA_COMMENT ? $task->jira_comment_message_id : null,
            'jiraUnreadable' => app(JiraCommentAlerts::class)->unreadable($task, $request->user()),
            // Pilot stops fixing failed checks on its own at the workflow's limit and says so on the plan it is holding (A45).
            'checkFixPause' => $task->status === Task::STATUS_PLAN_READY && $task->hasFailingChecks() ? app(PlanService::class)->checkFixPause($task) : null,
            'ticketSuggestions' => $task->ticketSuggestions()->where('status', TicketSuggestion::STATUS_PENDING)->oldest('id')->get()->each->setRelation('task', $task),
            'canAnswerSuggestions' => $request->user()->can('createTask', $project),
            'planApprovalsNeeded' => app(WorkflowService::class)->settingsFor($task)->planApprovals,
            'lifecycle' => $this->lifecycle->stages($task),
            'lifecycleState' => $this->lifecycle->stateOf($task),
            // A task from before workflows were pinned follows its repository's current workflow, so name that one.
            'workflowName' => $task->workflowVersion?->workflow?->name
                ?? ($task->repository ? app(WorkflowService::class)->currentVersionFor($task->repository)->workflow?->name : null),
            'repositories' => $task->repositories,
            // The report or request Pilot is fixing failed checks for right now, if it is.
            'checkFix' => $checkFix = app(CheckFix::class)->underWay($task),
            'checkFixPushes' => $checkFix !== null && app(CheckFix::class)->pushesByItself($task, $checkFix),
            'repositoryRows' => $this->repositoryRows($task, $checkFix),
            'canAddRepository' => $canAdd = $request->user()->can('createTask', $project) && ! $task->isWaitingForPickup()
                && ! in_array($task->status, [Task::STATUS_IMPLEMENTING, ...Task::FINISHED, ...Task::DONE_WITHOUT_CHANGE], true)
                && $task->repositories->count() < TaskRepositories::LIMIT && $task->project_repository_id !== null,
            // People can set which repository merges first until the first pull request says so.
            'canOrderRepositories' => $canAdd && $task->pull_request_number === null && $task->open_pull_requests === 0,
            'removableRepositories' => $request->user()->can('createTask', $project) ? app(PlanService::class)->removable($task) : [],
            'cannotWrite' => $task->status === Task::STATUS_PLAN_READY && ($latest = $task->latestPlan()) ? app(TaskRepositories::class)->cannotWrite($task, $latest) : collect(),
            'repositoryCandidates' => $canAdd ? app(TaskRepositories::class)->candidates($task) : collect(),
            'canShare' => $this->collaborators->canShare($task, $request->user()),
            'messages' => $messages,
            'waitingMessages' => $waiting = $task->waitingMessages()->with('user:id,name,github_user_id', 'images', 'files', 'attachedDesigns.latestSnapshot')->get(),
            'waitingHeldBy' => $held = $waiting->isEmpty() ? null : app(WaitingMessages::class)->heldBy($task),
            // Between a reply ending and the waiting messages going, nothing is pending, but more is about to happen.
            'waitingToGo' => $held === null && $waiting->contains(fn ($message) => app(WaitingMessages::class)->mayStillSend($task, $message)),
            'canClearWaiting' => $request->user()->can('update', $project),
            'notes' => $notes,
            'activity' => app(TaskActivity::class)->for($task, $request->user()),
            'noteNames' => User::whereIn('id', $notes->pluck('mentioned_user_ids')->flatten()->unique())->pluck('name', 'id')->all(),
            'pending' => $messages->contains(fn ($m) => $m->isPending()),
            'openQuestions' => $messages->last()?->hasOpenQuestions($messages) ? $messages->last() : null,
            // A task planned ahead overnight is read-only until someone picks the ticket up.
            'canPickUp' => $task->isWaitingForPickup() && $request->user()->can('createTask', $project),
            'canChat' => ! $task->isWaitingForPickup() && $request->user()->can('chat', $task),
            // Deploy logs and refreshing ticket files stay with people who can start tasks, not reviewers added to one.
            'canStartTasks' => ! $task->isWaitingForPickup() && $request->user()->can('createTask', $project),
            'canApprove' => ! $task->isWaitingForPickup() && $request->user()->can('approvePlan', $project),
            // Stop is offered only while Pilot is writing a change, the one long run it can still give up before pushing.
            'canStop' => $task->status === Task::STATUS_IMPLEMENTING && $request->user()->can('chat', $task)
                && $task->messages()->where('role', TaskMessage::ROLE_ASSISTANT)->where('status', TaskMessage::STATUS_PENDING)->exists(),
            'canFixAndPush' => ! $task->isWaitingForPickup() && $request->user()->can('chat', $task) && $this->tasks->canFixAndPush($task, $request->user()),
            'plans' => $task->plans()->with('decider:id,name')->get()->keyBy('task_message_id'),
            'latestPlanId' => $task->latestPlan()?->id,
            // Only shown while a plan waits for approval and nobody has been asked yet.
            'reviewCandidates' => $task->status === Task::STATUS_PLAN_READY && $task->plan_reviewer_id === null && ! $task->isWaitingForPickup() && $request->user()->can('approvePlan', $project)
                ? app(PlanReviewers::class)->candidates($task, $request->user()) : collect(),
            // Testing inside Pilot: offered when the workflow's testing step is due, and the open test for the tester.
            ...$this->testingData($task, $request->user()),
            // Here and not only on the full page: the testing card often first appears when the chat refreshes itself.
            'canMoveToUat' => $this->jira->canMoveToUat($task),
            'canPostNotes' => $this->jira->canPostTestSteps($task),
            'canAssignTester' => $this->jira->canAssignTester($task),
            'canPostTestResult' => $this->jira->canPostTestResult($task),
            'testResult' => $task->testResult(),
            ...$this->reviewData($task, $request->user()),
            ...$this->buildData($task, $request->user()),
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
            ...$this->designData($request, $project, $task),
        ];

        // Last, because it only leads to cards the page is about to show; while Pilot is working most of them wait.
        $settled = ! $data['pending'];

        return [...$data, 'nextAction' => app(TaskNextAction::class)->for($task, $attention, [
            'questions' => $data['openQuestions'] !== null,
            'testing' => ($data['openTest'] ?? null) || ($data['testingReady'] ?? null),
            'review' => $settled && ($data['reviewDue'] ?? false),
            'part_built' => $settled && ($data['partBuilt'] ?? null),
            'check' => $settled && $task->status === Task::STATUS_PR_OPEN && $task->hasFailingChecks(),
            'conflicts' => $data['conflictMessageId'] !== null,
            'jira_comment' => $data['jiraCommentId'] !== null,
            'jira_unreadable' => $data['jiraUnreadable'] !== null,
            'comment' => $data['jiraComments']->where('status', 'proposed')->last()?->id,
        ])];
    }

    /**
     * What the Designs card, the plan and the notice about a changed design show. Shared with TaskDesignController, which
     * draws the same parts again when Figma has something new.
     *
     * @return array<string, mixed>
     */
    public function designData(Request $request, Project $project, Task $task): array
    {
        $plan = $task->latestPlan();

        return [
            'project' => $project,
            'task' => $task,
            'designs' => $task->designs()->onTask()->with('user:id,name', 'user.figmaConnection', 'latestSnapshot')->get(),
            'figmaAvailable' => app(TaskDesigns::class)->isAvailable(),
            'figmaConnection' => $request->user()->figmaConnection,
            'canEditDesigns' => ! $task->isWaitingForPickup() && $request->user()->can('chat', $task),
            'designPlan' => $plan,
            'designChanges' => $plan ? app(DesignChanges::class)->since($plan) : collect(),
            'canKeepPlan' => ! $task->isWaitingForPickup() && $request->user()->can('approvePlan', $project),
        ];
    }

    /**
     * Reviewed and Make changes on Pilot's pull request, or testing notes that still have to reach the ticket after a review.
     *
     * @return array<string, mixed>
     */
    private function reviewData(Task $task, User $user): array
    {
        $review = app(PullRequestReview::class);

        // Offered beside the review as well: notes can also be asked for by handing the task to a tester, before anyone reviews it.
        $unsent = [
            'notesUnsent' => $user->can('approvePlan', $task->project) && $this->jira->testStepsUnsent($task),
            'awaitingTicket' => $awaiting = $user->can('approvePlan', $task->project) ? $this->jira->testerAwaitingTicket($task) : null,
            'accountChoices' => $awaiting ? $this->jira->accountChoices($task, $awaiting) : collect(),
        ];

        if (! $review->isDue($task, $user)) {
            return ['reviewDue' => false, ...$unsent];
        }

        return [
            ...$unsent,
            'reviewDue' => true,
            'reviewCommits' => $review->fingerprint($task),
            'reviewNotes' => $this->jira->testStepsPlan($task),
            'reviewCanPost' => $this->jira->canPostTestSteps($task),
            'reviewPostsByDefault' => $this->jira->postsTestSteps($task),
        ];
    }

    /**
     * The parts a long plan will be built in, while it waits for approval, and what an earlier build left out.
     *
     * @return array{planParts: array<string, list<array{title: string, files: list<string>}>>, partBuilt: ?TaskPlan, stillToBuild: array<string, list<string>>, canBuildRest: bool}
     */
    private function buildData(Task $task, User $user): array
    {
        $latest = $task->latestPlan();
        $waiting = $latest?->status === TaskPlan::STATUS_PROPOSED && ($task->hasOpenPullRequest() || app(WorkflowService::class)->settingsFor($task)->build);
        $partBuilt = $task->status === Task::STATUS_PR_OPEN && ! $task->isArchived() && $user->can('approvePlan', $task->project) ? $task->partBuiltPlan() : null;

        return [
            'planParts' => $waiting ? PlanSections::partsIn($latest->body, $task->legs()->map(fn (Task $leg) => (string) $leg->repository?->full_name)->all()) : [],
            'partBuilt' => $partBuilt,
            'stillToBuild' => $partBuilt ? $task->unbuiltFiles($partBuilt) : [],
            // A plan that a newer one replaced isn't approved any more, so its rest needs a plan of its own.
            'canBuildRest' => $partBuilt !== null && $partBuilt->is($latest) && $latest->status === TaskPlan::STATUS_APPROVED,
        ];
    }

    /** @return array{testingReady: ?string, testCandidates: Collection, openTest: ?TaskTestRun, testingPlace: ?array<string, mixed>, testSteps: ?string, testStepsPlanId: ?int} */
    private function testingData(Task $task, User $user): array
    {
        $testing = app(TaskTesting::class);
        $ready = $user->can('chat', $task) ? $testing->readiness($task) : null;
        $open = $task->tester_id === $user->id ? $task->testRuns()->where('status', TaskTestRun::STATUS_REQUESTED)->with('requester:id,name')->first() : null;
        $plan = $task->plans()->where('status', TaskPlan::STATUS_APPROVED)->reorder('version', 'desc')->first();

        return [
            'testingReady' => $ready,
            'testCandidates' => $ready ? $testing->candidates($task) : collect(),
            'openTest' => $open,
            // The hosting platform is asked at most once a minute, and only while someone has something to test.
            'testingPlace' => $ready || $open ? app(TestingPlace::class)->for($task) : null,
            // The plan's own test steps for a tester, when it has them.
            'testSteps' => filled($plan?->test_steps) ? $plan->test_steps : null,
            'testStepsPlanId' => $plan?->id,
        ];
    }
}
