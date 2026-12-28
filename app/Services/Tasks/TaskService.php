<?php

namespace App\Services\Tasks;

use App\Jobs\GenerateAgentReply;
use App\Jobs\ImplementApprovedPlan;
use App\Jobs\NameTask;
use App\Jobs\SubmitOvernightReply;
use App\Models\JiraProjectLink;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskDesign;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\User;
use App\Models\Workflow;
use App\Services\AuditLogger;
use App\Services\Billing\Billing;
use App\Services\Jira\JiraFollowThrough;
use App\Services\Reports\BudgetGuard;
use App\Services\Repositories\RepositoryAccess;
use App\Services\Workflows\WorkflowService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class TaskService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly BudgetGuard $budget,
        private readonly Billing $billing,
        private readonly WorkflowService $workflows,
        private readonly JiraFollowThrough $followThrough,
        private readonly ChatImages $images,
        private readonly TaskRepositories $repositories,
        private readonly WaitingMessages $waiting,
    ) {}

    /**
     * @param  iterable<ProjectRepository>  $also  other repositories of the same team the task works on (see TaskRepositories)
     */
    public function create(Project $project, User $actor, ?string $title, string $description, ?ProjectRepository $repository, bool $overnight = false, iterable $also = [], ?Workflow $workflow = null, ?TaskMessage $fromJira = null): Task
    {
        if ($repository && $repository->project_id !== $project->id) {
            throw new InvalidArgumentException('That repository is not part of this project.');
        }

        $also = collect($also)->reject(fn (ProjectRepository $other) => $repository?->is($other))->unique('id')->values();

        if ($also->isNotEmpty()) {
            if (! $repository) {
                throw new InvalidArgumentException('Choose the main repository before adding others.');
            }

            $this->repositories->assertSameTeam($project, $also);
        }

        $needsName = blank($title);

        return $this->start($project, $actor, [
            'project_repository_id' => $repository?->id,
            'title' => $needsName ? Str::limit(Str::squish($description), 80) : trim($title),
            'description' => $description,
            'source' => Task::SOURCE_MANUAL,
        ], $needsName, $overnight, also: $also->all(), workflow: $workflow, fromJira: $fromJira);
    }

    /**
     * Starts a task from an issue or ticket elsewhere. Importing the same item again returns the
     * task that already exists, so the conversation and approvals stay in one place.
     *
     * @param  iterable<ProjectRepository>  $also  other repositories of the same team the task works on, as in create()
     */
    public function import(Project $project, User $actor, ProjectRepository $repository, string $source, string $externalId, string $externalUrl, string $title, string $description, bool $overnight = false, string $mode = Task::MODE_CHANGE, array $extra = [], bool $plannedAhead = false, iterable $also = [], ?Workflow $workflow = null): Task
    {
        if ($repository->project_id !== $project->id) {
            throw new InvalidArgumentException('That repository is not part of this project.');
        }

        // The link is shown to the team, so only accept a web address.
        if (! str_starts_with($externalUrl, 'https://')) {
            throw new InvalidArgumentException('The source link must be an https:// address.');
        }

        $existing = fn () => $project->tasks()->withTrashed()->where('source', $source)->where('external_id', $externalId)->first();

        // Someone else already has this ticket as a task on a repository this person can't read. Saying so names
        // nothing from it, and refusing keeps the ticket to one task instead of a second, unrelated one.
        if (! $existing() && self::ticketTaskHiddenFrom($project, $source, $externalId)) {
            throw new InvalidArgumentException(self::HIDDEN_TICKET_TASK);
        }

        if ($task = $existing()) {
            if ($task->trashed()) {
                $task->restore();
            }

            return $task;
        }

        $also = collect($also)->reject(fn (ProjectRepository $other) => $repository->is($other))->unique('id')->values();
        $this->repositories->assertSameTeam($project, $also);

        try {
            return $this->start($project, $actor, [
                'project_repository_id' => $repository->id,
                'title' => Str::limit(Str::squish($title), 200, ''),
                'description' => $description,
                'source' => $source,
                'external_id' => $externalId,
                'external_url' => $externalUrl,
                'mode' => $mode,
                ...$extra,
            ], overnight: $overnight, plannedAhead: $plannedAhead, also: $also->all(), workflow: $workflow);
        } catch (UniqueConstraintViolationException) {
            // Two people imported the same issue at once; both end up on the one task.
            return $existing() ?? throw new InvalidArgumentException(self::HIDDEN_TICKET_TASK);
        }
    }

    /** How long a reply or build may say nothing before it is taken as stopped. */
    public const STALLED_AFTER_MINUTES = 10;

    public const HIDDEN_TICKET_TASK = 'This ticket is already a task in Pilot, on a repository you can\'t open. Ask the task\'s owner, or a repository administrator, for access.';

    /** Whether the ticket is already a task that repository access hides from the signed-in person. */
    public static function ticketTaskHiddenFrom(Project $project, string $source, string $externalId): bool
    {
        return RepositoryAccess::unrestricted(fn () => $project->tasks()->withTrashed()->where('source', $source)->where('external_id', $externalId)->exists());
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<ProjectRepository>  $also
     */
    private function start(Project $project, User $actor, array $attributes, bool $needsName = false, bool $overnight = false, bool $plannedAhead = false, array $also = [], ?Workflow $workflow = null, ?TaskMessage $fromJira = null): Task
    {
        // A plan-ahead task counts towards the plan's limit when someone picks it up, not when it's planned.
        if (! $plannedAhead) {
            $this->billing->assertCanStartTask($project->organisation);
        }

        // Worked out before anything is saved, so a workflow the task may not follow stops it starting at all.
        $versionId = $this->workflowVersionId($project, $attributes['project_repository_id'] ?? null, $also, $workflow);

        $task = DB::transaction(function () use ($project, $actor, $attributes, $plannedAhead, $also, $versionId, $fromJira): Task {
            $task = $project->tasks()->create([
                ...$attributes,
                'workflow_version_id' => $versionId,
                'created_by' => $actor->id,
                'planned_ahead_at' => $plannedAhead ? now() : null,
            ]);

            $this->audit->record($project->organisation, $actor, $plannedAhead ? 'task.planned_ahead' : 'task.created', $task, array_filter([
                'source' => $task->source,
                'external_id' => $task->external_id,
            ]));

            // Before the agent is asked, so its first reply already knows every repository.
            foreach ($also as $repository) {
                $this->repositories->add($task, $repository, $actor);
            }

            app(TaskDesigns::class)->note($task, (string) $task->description, $actor, $task->source === Task::SOURCE_MANUAL ? TaskDesign::SOURCE_LINK : TaskDesign::SOURCE_TICKET);

            // Ticket comments the task is about come in as they do on any task: Jira's words, not the team's.
            if ($fromJira) {
                $task->messages()->create(['role' => TaskMessage::ROLE_USER, 'source' => TaskMessage::SOURCE_JIRA, 'external_id' => $fromJira->external_id, 'body' => $fromJira->body]);
            }

            return $task;
        });

        if ($needsName) {
            NameTask::dispatchAfterResponse($task);
        }

        $this->askAgent($task, $overnight);

        return $task;
    }

    /**
     * Makes a plan-ahead task this person's. From then on it is an ordinary task: it counts towards the plan's limit,
     * and Jira updates run as them (A16). Returns false when someone else got there first.
     */
    public function pickUp(Task $task, User $actor): bool
    {
        if (! $task->isWaitingForPickup()) {
            return false;
        }

        $this->billing->assertCanStartTask($task->project->organisation);

        $claimed = DB::transaction(function () use ($task, $actor): bool {
            $claimed = Task::whereKey($task->id)->whereNotNull('planned_ahead_at')->whereNull('picked_up_at')
                // Planned ahead overnight, but it follows the workflow as it is when someone picks it up.
                ->update(['created_by' => $actor->id, 'picked_up_at' => now(), 'workflow_version_id' => $this->workflowVersionId($task->project, $task->project_repository_id)]) === 1;

            if ($claimed) {
                $this->audit->record($task->project->organisation, $actor, 'task.picked_up', $task, array_filter(['external_id' => $task->external_id]));
                // Opened as the person whose task it now is, not whoever turned planning ahead on.
                $task->designs()->where('status', TaskDesign::STATUS_UNREAD)->update(['user_id' => $actor->id]);
            }

            return $claimed;
        });

        if ($claimed) {
            $task->refresh();
            $this->followThrough->reached($task, JiraProjectLink::STAGE_PICKED_UP);
        }

        return $claimed;
    }

    /** @param  list<ProjectRepository>  $also */
    private function workflowVersionId(Project $project, ?int $repositoryId, array $also = [], ?Workflow $workflow = null): ?int
    {
        $repository = $repositoryId ? $project->repositories()->find($repositoryId) : null;

        return $repository ? $this->workflows->versionForTask($repository, $also, $workflow)->id : null;
    }

    /**
     * Sends a message to the agent. While it is replying or writing a change, the message waits and goes once it has finished.
     *
     * @param  bool  $fixAndPush  the sender asks for the change straight away: the plan that answers this message
     *                            counts as approved by them and is pushed to the open pull request (decision A35)
     * @param  list<UploadedFile>  $images  screenshots to attach
     * @param  list<UploadedFile>  $files  text files to attach, such as a log
     * @param  list<int>  $designs  Figma designs from the sender's message box
     * @param  int|null  $repositoryId  the repository a Fix and push is about, on a task with several; one that isn't the task's is ignored
     */
    public function sendMessage(Task $task, User $actor, string $body, bool $fixAndPush = false, array $images = [], ?int $repositoryId = null, array $files = [], array $designs = []): TaskMessage
    {
        if ($task->isWaitingForPickup()) {
            throw new InvalidArgumentException('Pick up this ticket first.');
        }

        if ($fixAndPush && $this->hasPlanToDecide($task)) {
            throw new InvalidArgumentException('Plan v'.$task->latestPlan()->version.' is waiting for approval. Approve it or ask for changes first.');
        }

        if ($fixAndPush && $task->partBuiltPlan() !== null) {
            throw new InvalidArgumentException('Part of the plan is still to build. Build the rest or review it as it is first, or send this as a message for a plan that covers both.');
        }

        if ($fixAndPush && ! $this->canFixAndPush($task, $actor)) {
            throw new InvalidArgumentException('Fix and push is for plan approvers on a task with an open pull request.');
        }

        $typed = trim($body) !== '' || $images !== [] || $files !== [] || $designs !== [];

        // Pressing Fix and push with nothing typed is a go-ahead in itself, so it mustn't be refused as an empty message.
        if ($fixAndPush && ! $typed) {
            $leg = $repositoryId !== null ? $task->legIn($repositoryId) : null;
            $body = match (true) {
                $leg?->hasFailingChecks() => CheckFix::request($leg->repository->full_name),
                $task->hasFailingChecks() => CheckFix::request(),
                default => 'Make the change we have discussed and push it to the pull request.',
            };
        }

        if ($task->messages()->where('status', TaskMessage::STATUS_QUEUED)->exists()) {
            throw new InvalidArgumentException('The agent is planning this overnight. Choose Reply now if you don\'t want to wait.');
        }

        if (trim($body) === '' && $images === [] && $files === [] && $designs === []) {
            throw new InvalidArgumentException('Write a message or attach a screenshot.');
        }

        $prepared = $this->images->prepare($images);
        $preparedFiles = app(ChatFiles::class)->prepare($files);

        $message = DB::transaction(function () use ($task, $actor, $body, $fixAndPush, $prepared, $preparedFiles, $designs, $typed): TaskMessage {
            // The lock decides between "still replying" and "just finished", so a message never waits for a reply that has ended.
            Task::query()->whereKey($task->id)->lockForUpdate()->first();
            $wait = $task->messages()->where('status', TaskMessage::STATUS_PENDING)->exists();

            // Fix and push approves the plan it leads to, so it is never saved up for work the person hasn't seen yet.
            if ($wait && $fixAndPush) {
                throw new InvalidArgumentException('Fix and push can\'t wait in line. Press it once Pilot has finished, or press Send and your message goes then.');
            }

            // Anything still waiting was written first, and gets the same reply.
            if (! $wait) {
                $this->waiting->join($task);
            }

            $message = $task->messages()->create([
                'user_id' => $actor->id,
                'role' => TaskMessage::ROLE_USER,
                'body' => $body,
                'fix_and_push' => $fixAndPush,
                'status' => $wait ? TaskMessage::STATUS_WAITING : TaskMessage::STATUS_COMPLETE,
            ]);
            $this->images->store($message, $actor, $prepared);
            app(ChatFiles::class)->store($message, $actor, $preparedFiles);
            app(TaskDesigns::class)->attach($message, $actor, $designs);
            // Links written in the text count too, once the message has gone.
            if (! $wait) {
                app(TaskDesigns::class)->note($task, $body, $actor, message: $message);
            }

            // Writing here answers a ticket comment that was waiting for someone. A press of Fix and push alone doesn't.
            if ($typed) {
                $task->jiraCommentRead();
            }

            if ($fixAndPush) {
                $this->audit->record($task->project->organisation, $actor, 'task.fix_and_push_requested', $task, ['pull_request' => $task->pull_request_number]);
            }

            if (! $wait) {
                $this->askAgent($task);
            }

            return $message;
        });

        $task->touch();

        return $message;
    }

    /**
     * Sends the person's answers to the agent's open questions as one message.
     *
     * @param  array<int, array{choice?: ?string, other?: ?string}>  $answers  keyed by question index
     */
    public function answerQuestions(Task $task, TaskMessage $questions, User $actor, array $answers, ?string $note): TaskMessage
    {
        if ($questions->task_id !== $task->id || ! $questions->hasOpenQuestions()) {
            throw new InvalidArgumentException('These questions have already been answered.');
        }

        // Answering the agent's questions about a Fix and push message keeps that go-ahead, for its own sender only.
        $asked = $task->messages()->where('id', '<', $questions->id)->where('role', TaskMessage::ROLE_USER)->reorder('id', 'desc')->first();
        $fixAndPush = $asked && $asked->fix_and_push && $asked->user_id === $actor->id && $this->canFixAndPush($task, $actor);

        return $this->sendMessage($task, $actor, AgentQuestions::answerBody($questions->questions, $answers, $note), $fixAndPush);
    }

    /**
     * The model the agent uses for this task from now on. It changes what the task costs, so it stays
     * with people who may start tasks; anyone else's choice is ignored rather than refused, because
     * the field rides along with an ordinary message.
     */
    public function chooseModel(Task $task, User $actor, ?string $model): void
    {
        $model = filled($model) ? $model : null;

        if ($model === $task->chat_model || ! $actor->can('createTask', $task->project)) {
            return;
        }

        $from = $task->chat_model;
        $task->update(['chat_model' => $model]);
        $this->audit->record($task->project->organisation, $actor, 'task.model_changed', $task, ['from' => $from, 'to' => $model]);
    }

    /** Not while part of a plan is still to build: the fix's plan would replace that one, and what it leaves out would be forgotten. */
    public function canFixAndPush(Task $task, User $actor): bool
    {
        return $this->mayFixAndPush($task, $actor) && ! $this->hasPlanToDecide($task) && $task->partBuiltPlan() === null;
    }

    /** Whether Pilot is on the failed checks now: in this repository, or in any of the task's when none is named. */
    public function isFixingChecks(Task $task, ?int $repositoryId = null): bool
    {
        $fixes = app(CheckFix::class);

        if (($asked = $fixes->underWay($task)) === null) {
            return false;
        }

        $leg = $repositoryId !== null ? $task->legIn($repositoryId) : null;

        return $leg === null || $fixes->covers($asked, (string) $leg->repository?->full_name, $leg->checks_sha);
    }

    /** Whether this person's click can stand as an approval on this task, checked again when the plan it asked for arrives. */
    public function mayFixAndPush(Task $task, User $actor): bool
    {
        return ! $task->isTriage() && $task->hasOpenPullRequest() && $actor->can('approvePlan', $task->project)
            && app(WorkflowService::class)->settingsFor($task)->build;
    }

    /** A plan waiting for approval is decided first: Fix and push would replace it with one that approves itself. */
    private function hasPlanToDecide(Task $task): bool
    {
        return $task->latestPlan()?->status === TaskPlan::STATUS_PROPOSED;
    }

    public function retry(Task $task): void
    {
        if ($task->isWaitingForPickup()) {
            throw new InvalidArgumentException('Pick up this ticket first.');
        }

        $last = $task->messages()->reorder('id', 'desc')->first();

        if (! $last || $last->role !== TaskMessage::ROLE_ASSISTANT || $last->status !== TaskMessage::STATUS_FAILED) {
            throw new InvalidArgumentException('There is nothing to retry.');
        }

        $plan = $task->latestPlan();

        // A failed pull request attempt is retried as that, not as a new chat reply.
        if ($task->status === Task::STATUS_APPROVED && $plan?->status === TaskPlan::STATUS_APPROVED) {
            $last->delete();
            $task->update(['status' => Task::STATUS_IMPLEMENTING]);
            $progress = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_PENDING]);
            ImplementApprovedPlan::dispatchAfterResponse($plan, $progress);

            return;
        }

        DB::transaction(function () use ($task, $last): void {
            Task::query()->whereKey($task->id)->lockForUpdate()->first();
            $last->delete();
            $this->waiting->join($task);
            $this->askAgent($task);
        });
    }

    /**
     * Sends what people wrote while Pilot was busy, now that it has finished. Called at the end of every run; messages
     * held for a person's decision stay where they are.
     */
    public function releaseWaiting(Task $task): void
    {
        DB::transaction(function () use ($task): void {
            $fresh = Task::query()->whereKey($task->id)->lockForUpdate()->first();

            if ($fresh && ! $this->isBusy($fresh) && $this->waiting->heldBy($fresh) === null && $this->waiting->join($fresh)) {
                $this->askAgent($fresh);
            }
        });
    }

    /** Someone pressed Send now on messages held back after a change was stopped or failed. */
    public function sendWaiting(Task $task): void
    {
        DB::transaction(function () use ($task): void {
            $fresh = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();

            if ($this->isBusy($fresh)) {
                throw new InvalidArgumentException('Pilot is busy again. The waiting messages go once it has finished.');
            }

            if (! $this->waiting->join($fresh)) {
                throw new InvalidArgumentException('There are no waiting messages to send.');
            }

            $this->askAgent($fresh);
        });

        $task->touch();
    }

    private function isBusy(Task $task): bool
    {
        return $task->status === Task::STATUS_IMPLEMENTING
            || $task->messages()->whereIn('status', [TaskMessage::STATUS_PENDING, TaskMessage::STATUS_QUEUED])->exists();
    }

    /**
     * Agent work runs after the response in the web process. If the host stops that process early
     * (a request time limit, a deploy), nothing is left to finish it, so fail it visibly and let
     * the person try again instead of showing it as running forever.
     */
    public function recoverStalled(Task $task): void
    {
        // updated_at, not created_at: a long reply or build updates its message as it goes.
        $task->messages()->where('status', TaskMessage::STATUS_PENDING)->where('updated_at', '<', now()->subMinutes(self::STALLED_AFTER_MINUTES))
            ->update(['status' => TaskMessage::STATUS_FAILED, 'error' => $task->status === Task::STATUS_IMPLEMENTING
                ? 'Pilot stopped before the change was finished. Try again.'
                : 'The agent stopped before replying. Try again.',
                // While it ran this said what Pilot was doing. On a failed message it would read as the agent's explanation.
                'body' => null]);

        if ($task->status === Task::STATUS_IMPLEMENTING && ! $task->messages()->where('status', TaskMessage::STATUS_PENDING)->exists()) {
            // Resolving conflicts isn't a plan, so there is nothing to retry: the pull request is just open again.
            $resolvingConflicts = str_starts_with((string) $task->messages()->reorder('id', 'desc')->value('external_id'), ConflictResolver::PROGRESS_MARKER);
            // Only if it still says so: a build that finished since this page read the task has already moved it on.
            Task::whereKey($task->id)->where('status', Task::STATUS_IMPLEMENTING)
                ->update(['status' => $resolvingConflicts ? Task::STATUS_PR_OPEN : Task::STATUS_APPROVED]);
            $task->refresh();
        }

        // The process can also stop between the reply and sending what waited for it. The minute leaves a run that has only
        // just finished to send them itself.
        if ($task->waitingMessages()->exists() && $task->messages()->where('updated_at', '>', now()->subMinute())->doesntExist()) {
            $this->releaseWaiting($task);
        }
    }

    public function askAgent(Task $task, bool $overnight = false): void
    {
        if ($reason = $this->budget->blockReason($task->project->organisation)) {
            $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_FAILED, 'error' => $reason]);

            return;
        }

        $limit = $task->project->organisation->taskTokenLimit();

        if ($limit > 0 && $task->tokensUsed() >= $limit) {
            $task->messages()->create([
                'role' => TaskMessage::ROLE_ASSISTANT,
                'status' => TaskMessage::STATUS_FAILED,
                'error' => 'This task has reached its token limit of '.number_format($limit).'. An owner or admin can raise the limit under AI providers, then try again. Or start a new task.',
            ]);

            return;
        }

        $reply = $task->messages()->create([
            'role' => TaskMessage::ROLE_ASSISTANT,
            'status' => $overnight ? TaskMessage::STATUS_QUEUED : TaskMessage::STATUS_PENDING,
        ]);

        // Runs after the page is sent, so no queue worker is needed and the browser isn't kept waiting.
        $overnight ? SubmitOvernightReply::dispatchAfterResponse($reply) : GenerateAgentReply::dispatchAfterResponse($reply);
    }
}
