<?php

namespace App\Models;

use App\Models\Concerns\WorksAcrossRepositories;
use App\Models\Scopes\RepositoryAccessScope;
use App\Services\Tasks\MergeReadiness;
use Database\Factories\TaskFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

#[Fillable(['project_id', 'project_repository_id', 'workflow_version_id', 'created_by', 'plan_reviewer_id', 'tester_id', 'title', 'description', 'source', 'mode', 'chat_model', 'live_site', 'external_id', 'external_url', 'ticket_status', 'ticket_in_uat', 'ticket_assignee', 'ticket_assignee_user_id', 'ticket_checked_at', 'planned_ahead_at', 'picked_up_at', 'needs_design', 'ticket_files', 'ticket_files_checked_at', 'status', 'branch', 'pull_request_number', 'pull_request_url', 'pull_request_draft', 'pull_request_reviews', 'pull_request_author', 'pull_request_followed_at', 'open_pull_requests', 'checks_state', 'checks_sha', 'checks_failing', 'checks_ignored', 'merged_at', 'testing_passed_at', 'merged_before_testing_at', 'archived_at', 'attention_key', 'attention_since', 'attention_emailed_key', 'jira_comments_since', 'jira_comment_message_id', 'jira_comment_author', 'jira_comment_user_id', 'jira_comments_read_at', 'jira_unreadable'])]
class Task extends Model
{
    /** @use HasFactory<TaskFactory> */
    use HasFactory, SoftDeletes, WorksAcrossRepositories;

    protected static function booted(): void
    {
        static::addGlobalScope(new RepositoryAccessScope);

        // A deleted task is closed for good, so its screenshots and designs go with it.
        static::deleted(function (Task $task) {
            $task->images()->get()->each->delete();
            $task->files()->get()->each->delete();
            $task->designs()->get()->each->delete();
        });

        // The main repository is always on the task's list of repositories, however the task was made.
        static::saved(function (Task $task) {
            if ($task->project_repository_id !== null && ($task->wasRecentlyCreated || $task->wasChanged('project_repository_id'))) {
                TaskRepository::query()->where('task_id', $task->id)->update(['primary' => false]);
                TaskRepository::query()->updateOrCreate(
                    ['task_id' => $task->id, 'project_repository_id' => $task->project_repository_id],
                    ['primary' => true],
                );
            }
        });

        // However the task moved on, an unanswered offer to give its ticket to whoever picked it up goes.
        static::saved(function (Task $task) {
            if ($task->source === self::SOURCE_JIRA && (($task->wasChanged('pull_request_url') && $task->pull_request_url !== null)
                || ($task->wasChanged(['tester_id', 'status', 'merged_at', 'archived_at']) && $task->pickupIsOver()))) {
                $task->withdrawPickupAssignment();
            }
        });
    }

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_GITHUB_ISSUE = 'github_issue';

    public const SOURCE_JIRA = 'jira';

    public const SOURCE_GITLAB_ISSUE = 'gitlab_issue';

    /** Started from a vulnerable dependency GitHub reported (A48). */
    public const SOURCE_SECURITY = 'security';

    public const MODE_CHANGE = 'change';

    /** Support tickets: the agent investigates and drafts a Jira comment instead of planning a code change. */
    public const MODE_TRIAGE = 'triage';

    public const STATUS_PLANNING = 'open';

    public const STATUS_PLAN_READY = 'plan_ready';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_IMPLEMENTING = 'implementing';

    public const STATUS_PR_OPEN = 'pr_open';

    public const STATUS_MERGED = 'merged';

    public const STATUS_PR_CLOSED = 'pr_closed';

    public const STATUS_COMMENT_READY = 'comment_ready';

    public const STATUS_COMMENT_POSTED = 'comment_posted';

    /** An investigation-only workflow ends here: the approved plan is the outcome and no code was written (A47). */
    public const STATUS_INVESTIGATED = 'investigated';

    /** The plan was rejected because nothing needs to change, and no comment was posted (A65). */
    public const STATUS_NOT_NEEDED = 'not_needed';

    /** Finished with nothing to merge. */
    public const DONE_WITHOUT_CHANGE = [self::STATUS_COMMENT_POSTED, self::STATUS_INVESTIGATED, self::STATUS_NOT_NEEDED];

    /** Finished tasks drop out of the sidebar but stay on the project page and in reports. */
    public const FINISHED = [self::STATUS_MERGED, self::STATUS_PR_CLOSED];

    public const REVIEW_APPROVED = 'approved';

    public const REVIEW_CHANGES_REQUESTED = 'changes_requested';

    /** checks_state: the latest commit of the open pull request has checks that failed. */
    public const CHECKS_FAILING = 'failing';

    public const CHECKS_PENDING = 'pending';

    public const CHECKS_PASSING = 'passing';

    /** Checks failed on the latest commit, and a plan approver chose to go on without them (A96). */
    public const CHECKS_IGNORED = 'ignored';

    /** The GitHub App can't read checks, so Pilot can't tell whether they pass. */
    public const CHECKS_UNREADABLE = 'unreadable';

    /**
     * Pilot opened a pull request for this task and nobody has merged or closed it yet. Follow-up
     * plans go on to the same branch while this is true, whatever the task's status.
     */
    public function hasOpenPullRequest(): bool
    {
        if (in_array($this->status, self::FINISHED, true)) {
            return false;
        }

        // With several repositories, any one of them having an open pull request counts for the task as a whole.
        return ($this->pull_request_number !== null && $this->branch !== null) || ($this->leg === null && $this->open_pull_requests > 0);
    }

    /** Planned overnight by the plan-ahead automation and not yet picked up by anyone. */
    public function isWaitingForPickup(): bool
    {
        return $this->planned_ahead_at !== null && $this->picked_up_at === null;
    }

    /**
     * Tasks someone is working on: waiting plan-ahead tasks stay out of the sidebar, the dashboard and the
     * approval queue until a person picks them up.
     *
     * @param  Builder<Task>  $query
     */
    public function scopePickedUp(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query->whereNull('planned_ahead_at')->orWhereNotNull('picked_up_at'));
    }

    /**
     * Work that isn't over: not finished, or merged under a workflow that tests after merging and not yet passed.
     * The second half keeps those tasks in the open lists until their tester records a pass. A merged task with a new
     * comment on its ticket is open too, until someone deals with it.
     *
     * @param  Builder<Task>  $query
     */
    public function scopeOpenWork(Builder $query): void
    {
        $versions = self::afterMergeTestingVersionIds();
        $query->where(fn (Builder $open) => $open->whereNotIn('status', [...self::FINISHED, ...self::DONE_WITHOUT_CHANGE])
            ->when($versions !== [], fn (Builder $q) => $q->orWhere(fn (Builder $waiting) => $waiting->where('status', self::STATUS_MERGED)
                ->whereNull('testing_passed_at')->whereIn('workflow_version_id', $versions)))
            ->orWhere(fn (Builder $bypassed) => $bypassed->where('status', self::STATUS_MERGED)->whereNull('testing_passed_at')->whereNotNull('merged_before_testing_at'))
            ->orWhere(fn (Builder $commented) => $commented->where('status', self::STATUS_MERGED)->whereNotNull('jira_comment_message_id')));
    }

    /** @param  Builder<Task>  $query */
    public function scopeFinishedWork(Builder $query): void
    {
        $versions = self::afterMergeTestingVersionIds();
        $query->whereIn('status', [...self::FINISHED, ...self::DONE_WITHOUT_CHANGE])
            ->when($versions !== [], fn (Builder $q) => $q->whereNot(fn (Builder $waiting) => $waiting->where('status', self::STATUS_MERGED)
                ->whereNull('testing_passed_at')->whereIn('workflow_version_id', $versions)))
            ->whereNot(fn (Builder $bypassed) => $bypassed->where('status', self::STATUS_MERGED)->whereNull('testing_passed_at')->whereNotNull('merged_before_testing_at'))
            ->whereNot(fn (Builder $commented) => $commented->where('status', self::STATUS_MERGED)->whereNotNull('jira_comment_message_id'));
    }

    /**
     * Workflow versions that test after merging. Settings live in JSON, so they are read and filtered here
     * rather than queried, which keeps the scopes the same on SQLite and MySQL.
     *
     * @return list<int>
     */
    public static function afterMergeTestingVersionIds(): array
    {
        return WorkflowVersion::query()->get(['id', 'settings'])
            ->filter(fn (WorkflowVersion $version) => ($settings = $version->settings())->uat && ! $settings->uatBeforeMerge && $settings->build)
            ->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /** Archived tasks are tidied out of lists, the sidebar and reminder emails, and can be restored. */
    public function scopeNotArchived(Builder $query): void
    {
        $query->whereNull('archived_at');
    }

    /**
     * Tasks this person may open: in a team they belong to. Every list of tasks goes through here,
     * so the rule lives in one place.
     *
     * @param  Builder<Task>  $query
     */
    public function scopeAccessibleTo(Builder $query, User $user): void
    {
        $query->whereIn('project_id', Project::query()->visibleTo($user)->select('id'));
    }

    /** @param  Builder<Task>  $query */
    public function scopeOnRepository(Builder $query, int $repositoryId): void
    {
        $query->whereHas('repositories', fn (Builder $repositories) => $repositories->whereKey($repositoryId));
    }

    /**
     * Every repository the task works on, the main one first.
     *
     * @return BelongsToMany<ProjectRepository, $this>
     */
    public function repositories(): BelongsToMany
    {
        return $this->belongsToMany(ProjectRepository::class, 'task_repositories')
            ->using(TaskRepository::class)
            ->withPivot('id', 'primary', 'merge_order', 'added_by', 'status', 'branch', 'pull_request_number', 'pull_request_url', 'pull_request_draft', 'checks_state', 'checks_failing', 'merged_at')
            ->withTimestamps()
            ->orderByDesc('task_repositories.primary')
            ->orderBy('project_repositories.full_name');
    }

    public function spansRepositories(): bool
    {
        return $this->repositories()->count() > 1;
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /**
     * Who the ticket is assigned to in Jira, when that is someone other than this person, so they can tell a task
     * that is open but not theirs to act on. Null when it is theirs, unassigned, or not a Jira ticket. Also null once
     * Pilot has a tester for the task: who is testing is recorded here, and Jira's assignee may lag or differ. A tester
     * who has recorded a pass is finished with it too, though the ticket often stays in their name.
     */
    public function ticketHolder(User $user): ?string
    {
        if ($this->tester_id !== null || $this->ticket_assignee === null || $this->ticket_assignee_user_id === $user->id) {
            return null;
        }

        $tested = $this->testing_passed_at !== null && $this->ticket_assignee_user_id !== null
            && $this->testResult()?->tester_id === $this->ticket_assignee_user_id;

        return $tested ? null : $this->ticket_assignee;
    }

    /**
     * The ticket's short reference for tight spaces: the Jira key, "#12" for an issue, or "Security alert" for a
     * Dependabot task, whose stored id ("6:GHSA-...:drupal/core") is Pilot's own dedupe key and means nothing to people.
     */
    public function ticketRef(): ?string
    {
        return match ($this->source) {
            self::SOURCE_JIRA => $this->external_id,
            self::SOURCE_SECURITY => 'Security alert',
            self::SOURCE_GITHUB_ISSUE, self::SOURCE_GITLAB_ISSUE => str_contains((string) $this->external_id, '#') ? '#'.substr(strrchr($this->external_id, '#'), 1) : null,
            default => null,
        };
    }

    public function hasFailingChecks(): bool
    {
        // With several repositories, a failure in any of their open pull requests is the task's.
        if ($this->leg === null && $this->open_pull_requests > 0) {
            return $this->openLegs()->contains(fn (Task $leg) => $leg->checks_state === self::CHECKS_FAILING);
        }

        return $this->hasOpenPullRequest() && $this->checks_state === self::CHECKS_FAILING;
    }

    /**
     * The failing checks as `checks_failing` keeps them.
     *
     * @param  list<string>  $names
     */
    public static function failingLabel(array $names): ?string
    {
        return $names === [] ? null : Str::limit(implode(', ', $names), 490);
    }

    /**
     * Whether a person chose to ignore all of these checks: on this commit, or with none given on any earlier one.
     *
     * @param  list<string>  $names
     */
    public function hasIgnored(array $names, ?string $sha = null): bool
    {
        $ignored = $this->checks_ignored;

        return $ignored !== null && $names !== [] && ($sha === null || $ignored['sha'] === $sha) && array_diff($names, $ignored['names']) === [];
    }

    /** Looked up rather than stored with the reason, so erasing an account takes the name with it. */
    public function checksIgnoredBy(): string
    {
        return User::find($this->checks_ignored['by'] ?? 0)?->name ?? 'A former member';
    }

    /**
     * Whether a repository's failing checks were all ignored on an earlier commit. Pilot doesn't fix those on its own, so
     * what happens next is up to people, whatever the workflow says.
     */
    public function hasChecksLeftToPeople(): bool
    {
        return $this->openLegs()->contains(function (Task $leg): bool {
            $failing = (string) $leg->checks_failing;
            $ignored = array_values(array_filter($leg->checks_ignored['names'] ?? [], fn (string $name) => str_contains($failing, $name)));

            return $leg->checks_state === self::CHECKS_FAILING && $ignored !== [] && $failing === self::failingLabel($ignored);
        });
    }

    public function statusLabel(): string
    {
        if ($this->isWaitingForPickup()) {
            return $this->needs_design !== null ? 'Needs design' : 'Planned ahead';
        }

        $followUp = $this->hasOpenPullRequest() ? match (true) {
            $this->status === self::STATUS_PLAN_READY => 'Follow-up plan ready',
            $this->status === self::STATUS_IMPLEMENTING => 'Updating the pull request',
            $this->status === self::STATUS_PR_OPEN && $this->hasFailingChecks() && $this->partBuiltPlan() === null => 'Checks failing',
            default => null,
        } : null;

        if ($followUp !== null) {
            return $followUp;
        }

        return match ($this->status) {
            self::STATUS_PLAN_READY => 'Plan ready for review',
            // Approval moves straight to implementing, so resting here means the last attempt failed.
            self::STATUS_APPROVED => 'Needs a retry',
            self::STATUS_IMPLEMENTING => 'Writing the change',
            self::STATUS_PR_OPEN => match (app(MergeReadiness::class)->of($this)) {
                MergeReadiness::UNBUILT => 'Part of the plan to build',
                MergeReadiness::READY => 'Approved, ready to merge',
                MergeReadiness::CONFLICTS => 'Merge conflicts',
                MergeReadiness::CHANGES => 'Changes requested',
                MergeReadiness::TESTING => 'Being tested',
                MergeReadiness::NEEDS_TESTING => $this->reviewState() === self::REVIEW_APPROVED ? 'Approved, test before merging' : 'Pull request open',
                default => 'Pull request open',
            },
            self::STATUS_MERGED => $this->awaitsTestingAfterMerge() ? 'Merged, ready for testing' : 'Merged',
            self::STATUS_PR_CLOSED => 'Closed without merging',
            self::STATUS_COMMENT_READY => 'Comment ready',
            self::STATUS_COMMENT_POSTED => 'Comment posted',
            self::STATUS_INVESTIGATED => 'Investigation complete',
            self::STATUS_NOT_NEEDED => 'No change needed',
            default => $this->isTriage() ? 'Triaging' : 'Planning',
        };
    }

    /**
     * Fields Pilot refreshes while someone reads a task, or keeps for its own bookkeeping. Saving only these isn't
     * activity: the task keeps its last updated time, and so its place in the lists.
     */
    private const BOOKKEEPING = [
        'ticket_status', 'ticket_in_uat', 'ticket_assignee', 'ticket_assignee_user_id', 'ticket_checked_at', 'ticket_files', 'ticket_files_checked_at',
        'pull_request_draft', 'open_pull_requests', 'jira_comments_since', 'attention_key', 'attention_since', 'attention_emailed_key',
        'jira_comment_message_id', 'jira_comment_author', 'jira_comment_user_id', 'jira_comments_read_at', 'jira_unreadable',
    ];

    protected function performUpdate(Builder $query)
    {
        if (array_diff(array_keys($this->getDirty()), self::BOOKKEEPING) !== []) {
            return parent::performUpdate($query);
        }

        $timestamps = $this->timestamps;
        $this->timestamps = false;

        try {
            return parent::performUpdate($query);
        } finally {
            $this->timestamps = $timestamps;
        }
    }

    protected function casts(): array
    {
        return [
            'merged_at' => 'datetime', 'testing_passed_at' => 'datetime', 'merged_before_testing_at' => 'datetime', 'archived_at' => 'datetime', 'planned_ahead_at' => 'datetime', 'picked_up_at' => 'datetime', 'ticket_files' => 'array', 'ticket_files_checked_at' => 'datetime',
            'pull_request_reviews' => 'array', 'checks_ignored' => 'array', 'pull_request_followed_at' => 'datetime', 'attention_since' => 'datetime', 'jira_comments_since' => 'datetime', 'jira_comments_read_at' => 'datetime', 'jira_comment_message_id' => 'integer', 'jira_comment_user_id' => 'integer',
            'ticket_in_uat' => 'boolean', 'ticket_checked_at' => 'datetime',
            'live_site' => 'boolean', 'pull_request_draft' => 'boolean',
        ];
    }

    public function sourceLabel(): string
    {
        return match ($this->source) {
            self::SOURCE_GITHUB_ISSUE => 'GitHub issue '.$this->external_id,
            self::SOURCE_GITLAB_ISSUE => 'GitLab issue '.$this->external_id,
            self::SOURCE_JIRA => 'Jira '.$this->external_id,
            self::SOURCE_SECURITY => 'Security alert',
            default => 'Created in Pilot',
        };
    }

    /** @return list<array{id: string, filename: string, mime_type: string, size: int, created: ?string}> */
    public function attachments(): array
    {
        return array_values($this->ticket_files['attachments'] ?? []);
    }

    public function attachment(string $id): ?array
    {
        return collect($this->attachments())->firstWhere('id', $id);
    }

    public function isTriage(): bool
    {
        return $this->mode === self::MODE_TRIAGE;
    }

    /** @return HasMany<JiraDelivery, $this> */
    public function jiraDeliveries(): HasMany
    {
        return $this->hasMany(JiraDelivery::class);
    }

    /** @return HasMany<JiraComment, $this> */
    public function jiraComments(): HasMany
    {
        return $this->hasMany(JiraComment::class);
    }

    /**
     * The task's row, locked until the transaction ends. Anything that decides a plan, replaces or drops a drafted
     * comment, or records one as posted takes this first and only then reads what it decides on, so two people
     * acting at once are put in order (A65). Never held while Jira is called.
     */
    public static function lockRow(int $id): self
    {
        return static::withoutGlobalScope(RepositoryAccessScope::class)->whereKey($id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Somebody dealt with the ticket comment that was waiting, so a merged task that came back for it is tidied away again.
     *
     * @param  int|null  $before  only one that came before this message, for a decision about what Pilot said then
     */
    public function jiraCommentRead(?int $before = null): void
    {
        DB::transaction(function () use ($before): void {
            $task = self::lockRow($this->id);

            if ($task->jira_comment_message_id === null || ($before !== null && $task->jira_comment_message_id > $before)) {
                return;
            }

            $task->update([
                'jira_comment_message_id' => null, 'jira_comment_author' => null, 'jira_comment_user_id' => null,
                ...($task->status === self::STATUS_MERGED && ! $task->awaitsTestingAfterMerge() ? ['archived_at' => $task->archived_at ?? now()] : []),
            ]);
        });
    }

    /** The team decided the latest plan isn't needed, so Pilot may draft a comment for the ticket in its place (A65). */
    public function takesCommentInsteadOfPlan(): bool
    {
        return $this->source === self::SOURCE_JIRA && ! $this->hasOpenPullRequest() && $this->latestPlan()?->status === TaskPlan::STATUS_REJECTED;
    }

    public function isImported(): bool
    {
        return $this->source !== self::SOURCE_MANUAL;
    }

    public function statusTone(): string
    {
        if ($this->isWaitingForPickup()) {
            return $this->needs_design !== null ? 'warning' : 'purple';
        }

        // Failing checks come first: an approved pull request still can't merge while they fail.
        if ($this->status === self::STATUS_PR_OPEN && $this->hasFailingChecks()) {
            return 'danger';
        }

        if ($this->status === self::STATUS_PR_OPEN && $this->reviewState() === self::REVIEW_APPROVED) {
            return 'warning';
        }

        return match ($this->status) {
            self::STATUS_PR_OPEN => 'success',
            self::STATUS_MERGED => 'neutral',
            self::STATUS_PR_CLOSED, self::STATUS_NOT_NEEDED => 'neutral',
            self::STATUS_PLAN_READY, self::STATUS_COMMENT_READY => 'warning',
            self::STATUS_COMMENT_POSTED, self::STATUS_INVESTIGATED => 'success',
            self::STATUS_APPROVED => 'danger',
            default => 'purple',
        };
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<ProjectRepository, $this> */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(ProjectRepository::class, 'project_repository_id');
    }

    /**
     * The workflow version current when the task started, so later edits never change the rules mid-task.
     *
     * @return BelongsTo<WorkflowVersion, $this>
     */
    public function workflowVersion(): BelongsTo
    {
        return $this->belongsTo(WorkflowVersion::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> The teammate asked to review the plan waiting for approval, if anyone. */
    public function planReviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'plan_reviewer_id');
    }

    /** Whoever is asked to test the task now, until they record a result. */
    public function tester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'tester_id');
    }

    public function testRuns(): HasMany
    {
        return $this->hasMany(TaskTestRun::class)->latest('id');
    }

    /**
     * A workflow that tests after merging keeps the task open until testing passes. Tasks without a pinned
     * workflow version started before workflows and test before merge, as the default does.
     */
    public function testsAfterMerge(): bool
    {
        if ($this->workflow_version_id === null || ! ($version = $this->workflowVersion)) {
            return false;
        }
        $settings = $version->settings();

        return $settings->uat && ! $settings->uatBeforeMerge && $settings->build;
    }

    /** @return array<string, ?string> each repository's latest commit, by its full name */
    public function latestCommits(): array
    {
        return $this->fresh()->legs()->mapWithKeys(fn (Task $leg) => [(string) ($leg->repository?->full_name ?? $leg->project_repository_id) => $leg->checks_sha])->all();
    }

    /** Whether a test run was for the commits now on the task: a later push means its result no longer describes the preview. */
    public function isTestedOnLatest(TaskTestRun $run): bool
    {
        $tested = array_filter($run->commits ?? []);
        $latest = array_filter($this->latestCommits());
        // MySQL doesn't keep the order of JSON keys.
        ksort($tested);
        ksort($latest);

        // GitLab runs from before Pilot kept its commits name none, so they stand as they did when they were recorded.
        return $tested === $latest || ($tested === [] && ($this->repository?->isGitLab() ?? false));
    }

    /** The latest test, when it has a result for the commits now on the task. Null once testing is asked for again or a newer commit arrives. */
    public function testResult(): ?TaskTestRun
    {
        $run = $this->testRuns()->first();

        return $run !== null && $run->hasResult() && $this->isTestedOnLatest($run) ? $run : null;
    }

    /** Merged, but its workflow still wants testing to pass before the task is done, including a merge made before required testing passed. */
    public function awaitsTestingAfterMerge(): bool
    {
        return $this->status === self::STATUS_MERGED && $this->testing_passed_at === null && ($this->testsAfterMerge() || $this->merged_before_testing_at !== null);
    }

    /**
     * Teammates the owner shared the task with. Rows stay when someone leaves the team, so read
     * them through `involves()` or `TaskCollaborators::current()`, which check membership.
     *
     * @return BelongsToMany<User, $this>
     */
    public function collaborators(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'task_collaborators')->withPivot('added_by')->withTimestamps();
    }

    /**
     * Adds `shared_with_count`: collaborators still in the task's team, so lists can mark shared tasks.
     *
     * @param  Builder<Task>  $query
     */
    public function scopeWithSharedCount(Builder $query): void
    {
        $query->withCount(['collaborators as shared_with_count' => fn ($collaborators) => $collaborators->whereExists(
            fn ($membership) => $membership->from('organisation_user')
                ->join('projects', 'projects.organisation_id', '=', 'organisation_user.organisation_id')
                ->whereColumn('organisation_user.user_id', 'users.id')
                ->whereColumn('projects.id', 'tasks.project_id')
        )]);
    }

    /** @return HasMany<TaskNote, $this> */
    public function notes(): HasMany
    {
        return $this->hasMany(TaskNote::class)->orderBy('id');
    }

    /** The owner (who started or picked it up) or a collaborator who is still in the team. */
    public function involves(User $user): bool
    {
        if ($this->project->organisation->roleOf($user) === null) {
            return false;
        }

        return $this->created_by === $user->id || $this->collaborators()->whereKey($user->id)->exists();
    }

    /** Whether the task is past the point where its ticket belongs with whoever picked it up: handed to a tester, finished, archived or deleted. */
    public function pickupIsOver(): bool
    {
        return $this->tester_id !== null || $this->isArchived() || $this->trashed() || $this->merged_at !== null
            || in_array($this->status, [...self::FINISHED, ...self::DONE_WITHOUT_CHANGE], true) || $this->testRuns()->exists();
    }

    /** Stops offering to give the ticket to whoever picked it up. A move or comment suggested with it still waits for an answer. */
    public function withdrawPickupAssignment(): void
    {
        $pending = fn () => $this->ticketSuggestions()->where('status', TicketSuggestion::STATUS_PENDING)->where('assign', true);
        $pending()->whereNull('target')->where('comments', false)->update(['status' => TicketSuggestion::STATUS_REPLACED]);
        $pending()->update(['assign' => false]);
    }

    /** @return HasMany<TicketSuggestion, $this> */
    public function ticketSuggestions(): HasMany
    {
        return $this->hasMany(TicketSuggestion::class);
    }

    /** @return HasMany<TaskPlan, $this> */
    public function plans(): HasMany
    {
        return $this->hasMany(TaskPlan::class)->orderBy('version');
    }

    public function latestPlan(): ?TaskPlan
    {
        return $this->plans()->reorder('version', 'desc')->first();
    }

    /**
     * The plan last built on the open pull request, when files it needs are still missing and nobody has chosen to
     * review it without them. A plan built since then replaces it, so what the older one left out no longer counts.
     */
    public function partBuiltPlan(): ?TaskPlan
    {
        if (! $this->hasOpenPullRequest()) {
            return null;
        }

        $plan = $this->plans()->whereNotNull('build')->reorder('version', 'desc')->first();

        return $plan === null || isset($plan->build['accepted_by']) || $this->unbuiltFiles($plan) === [] ? null : $plan;
    }

    /** @return array<string, list<string>> the files of this plan still to build, by repository name, where its pull request is open */
    public function unbuiltFiles(TaskPlan $plan): array
    {
        return $this->openLegs()->filter(fn (Task $leg) => $leg->repository !== null)
            ->mapWithKeys(fn (Task $leg) => [$leg->repository->full_name => $plan->buildIn($leg->project_repository_id)['unbuilt']])
            ->filter()->all();
    }

    /** @return HasOne<TaskMessage, $this> */
    public function latestMessage(): HasOne
    {
        return $this->hasOne(TaskMessage::class)->ofMany(['id' => 'max'], fn ($query) => $query->where('status', '!=', TaskMessage::STATUS_WAITING));
    }

    /**
     * Keeps each reviewer's latest approving or blocking review, as GitHub does. A plain comment
     * review doesn't change where someone stands.
     */
    public function recordReview(string $login, string $state, ?string $at = null): void
    {
        if (! in_array($state, [self::REVIEW_APPROVED, self::REVIEW_CHANGES_REQUESTED], true)) {
            return;
        }

        $reviews = $this->pull_request_reviews ?? [];
        $reviews[$login] = ['state' => $state, 'at' => $at ?? now()->toIso8601String()];
        $this->update(['pull_request_reviews' => $reviews]);
    }

    public function forgetReview(string $login): void
    {
        $reviews = $this->pull_request_reviews ?? [];
        unset($reviews[$login]);
        $this->update(['pull_request_reviews' => $reviews ?: null]);
    }

    /**
     * An approval belongs to the commit it was given on, so a new commit from Pilot sets it aside.
     * Requested changes stand until that reviewer looks again, as on GitHub.
     */
    public function setApprovalsAside(): void
    {
        $reviews = array_filter($this->pull_request_reviews ?? [], fn (array $review) => $review['state'] !== self::REVIEW_APPROVED);
        $this->update(['pull_request_reviews' => $reviews ?: null]);
    }

    /** Anyone asking for changes outweighs any number of approvals. */
    public function reviewState(): ?string
    {
        // Review is coordinated across repositories: the task is approved only when every open pull request is.
        if ($this->leg === null && $this->open_pull_requests > 0) {
            $states = $this->openLegs()->map(fn (Task $leg) => $leg->reviewState());

            return match (true) {
                $states->contains(self::REVIEW_CHANGES_REQUESTED) => self::REVIEW_CHANGES_REQUESTED,
                $states->isNotEmpty() && $states->every(fn (?string $state) => $state === self::REVIEW_APPROVED) => self::REVIEW_APPROVED,
                default => null,
            };
        }

        $states = array_column($this->pull_request_reviews ?? [], 'state');

        return match (true) {
            in_array(self::REVIEW_CHANGES_REQUESTED, $states, true) => self::REVIEW_CHANGES_REQUESTED,
            in_array(self::REVIEW_APPROVED, $states, true) => self::REVIEW_APPROVED,
            default => null,
        };
    }

    /** @return list<string> GitHub logins, sorted because MySQL doesn't keep a JSON object's key order */
    public function reviewers(string $state): array
    {
        if ($this->leg === null && $this->open_pull_requests > 0) {
            $logins = $this->openLegs()->flatMap(fn (Task $leg) => $leg->reviewers($state))->unique()->sort()->values()->all();

            return $logins;
        }

        $logins = array_keys(array_filter($this->pull_request_reviews ?? [], fn (array $review) => $review['state'] === $state));
        sort($logins);

        return $logins;
    }

    /**
     * The conversation. A message still waiting for Pilot to finish isn't in it yet (see waitingMessages).
     *
     * @return HasMany<TaskMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(TaskMessage::class)->where('task_messages.status', '!=', TaskMessage::STATUS_WAITING)->orderBy('id');
    }

    /** @return HasMany<TaskMessage, $this> */
    public function waitingMessages(): HasMany
    {
        return $this->hasMany(TaskMessage::class)->where('task_messages.status', TaskMessage::STATUS_WAITING)->orderBy('id');
    }

    /** @return HasMany<TaskHelperRun, $this> */
    public function helperRuns(): HasMany
    {
        return $this->hasMany(TaskHelperRun::class);
    }

    /** @return HasMany<ChatFile, $this> */
    public function files(): HasMany
    {
        return $this->hasMany(ChatFile::class)->orderBy('id');
    }

    /** @return HasMany<TaskDesign, $this> */
    public function designs(): HasMany
    {
        return $this->hasMany(TaskDesign::class)->orderBy('id');
    }

    /** @return HasMany<ChatImage, $this> */
    public function images(): HasMany
    {
        return $this->hasMany(ChatImage::class)->orderBy('id');
    }

    public function tokensUsed(): int
    {
        $sum = 'coalesce(sum(input_tokens + output_tokens + cache_read_tokens + cache_write_tokens), 0) as total';

        return (int) $this->messages()->toBase()->selectRaw($sum)->value('total')
            + (int) $this->helperRuns()->toBase()->selectRaw($sum)->value('total');
    }

    public function estimatedCost(): float
    {
        return $this->messages()->where('role', TaskMessage::ROLE_ASSISTANT)->get()->sum(fn (TaskMessage $m) => $m->estimatedCost())
            + $this->helperRuns()->get()->sum(fn (TaskHelperRun $run) => $run->estimatedCost());
    }

    /**
     * The task's AI spend split by what it was for, so a team can see whether the chat or the build
     * cost the most. Calls recorded before stages were tracked are grouped on their own.
     *
     * @return array{stages: list<array{label: string, calls: int, tokens: int, cost: float}>, cache_rate: float}
     */
    public function spendByStage(): array
    {
        $calls = $this->messages()->where('role', TaskMessage::ROLE_ASSISTANT)->whereNotNull('model')->get();
        $labels = [
            TaskMessage::STAGE_REPLY => $this->isTriage() ? 'Support chat' : 'Planning chat',
            TaskHelperRun::STAGE_EXPLORE => 'Exploring the code',
            TaskMessage::STAGE_BUILD => 'Building the change',
            TaskMessage::STAGE_CONFLICTS => 'Resolving conflicts',
            TaskHelperRun::STAGE_TICKET => 'Writing the ticket',
            '' => 'Earlier, not split',
        ];

        // Helpers are priced as their own model, so they join the calls as a stage of their own.
        $calls = $calls->toBase()->merge($this->helperRuns()->get());

        $stages = $calls->groupBy(fn (TaskMessage|TaskHelperRun $m) => $m->stage ?? '')
            ->sortBy(fn ($group, $stage) => array_search($stage, array_keys($labels), true))
            ->map(fn ($group, $stage) => [
                'label' => $labels[$stage] ?? ucfirst($stage),
                'calls' => $group->count(),
                'tokens' => (int) $group->sum(fn (TaskMessage|TaskHelperRun $m) => $m->input_tokens + $m->output_tokens + $m->cache_read_tokens + $m->cache_write_tokens),
                'cost' => $group->sum(fn (TaskMessage|TaskHelperRun $m) => $m->estimatedCost()),
            ])
            ->values()
            ->all();

        $prompt = $calls->sum(fn (TaskMessage|TaskHelperRun $m) => $m->input_tokens + $m->cache_read_tokens + $m->cache_write_tokens);

        return ['stages' => $stages, 'cache_rate' => $prompt > 0 ? $calls->sum('cache_read_tokens') / $prompt : 0.0];
    }
}
