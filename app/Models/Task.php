<?php

namespace App\Models;

use Database\Factories\TaskFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['project_id', 'project_repository_id', 'workflow_version_id', 'created_by', 'title', 'description', 'source', 'mode', 'external_id', 'external_url', 'planned_ahead_at', 'picked_up_at', 'needs_design', 'ticket_files', 'ticket_files_checked_at', 'status', 'branch', 'pull_request_number', 'pull_request_url', 'merged_at'])]
class Task extends Model
{
    /** @use HasFactory<TaskFactory> */
    use HasFactory, SoftDeletes;

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_GITHUB_ISSUE = 'github_issue';

    public const SOURCE_JIRA = 'jira';

    public const SOURCE_GITLAB_ISSUE = 'gitlab_issue';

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

    /** Finished tasks drop out of the sidebar but stay on the project page and in reports. */
    public const FINISHED = [self::STATUS_MERGED, self::STATUS_PR_CLOSED];

    /**
     * Pilot opened a pull request for this task and nobody has merged or closed it yet. Follow-up
     * plans go on to the same branch while this is true, whatever the task's status.
     */
    public function hasOpenPullRequest(): bool
    {
        return $this->pull_request_number !== null && $this->branch !== null && ! in_array($this->status, self::FINISHED, true);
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

    public function statusLabel(): string
    {
        if ($this->isWaitingForPickup()) {
            return $this->needs_design !== null ? 'Needs design' : 'Planned ahead';
        }

        $followUp = $this->hasOpenPullRequest() ? match ($this->status) {
            self::STATUS_PLAN_READY => 'Follow-up plan ready',
            self::STATUS_IMPLEMENTING => 'Updating the pull request',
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
            self::STATUS_PR_OPEN => 'Pull request open',
            self::STATUS_MERGED => 'Merged',
            self::STATUS_PR_CLOSED => 'Closed without merging',
            self::STATUS_COMMENT_READY => 'Comment ready',
            self::STATUS_COMMENT_POSTED => 'Comment posted',
            default => $this->isTriage() ? 'Triaging' : 'Planning',
        };
    }

    protected function casts(): array
    {
        return ['merged_at' => 'datetime', 'planned_ahead_at' => 'datetime', 'picked_up_at' => 'datetime', 'ticket_files' => 'array', 'ticket_files_checked_at' => 'datetime'];
    }

    public function sourceLabel(): string
    {
        return match ($this->source) {
            self::SOURCE_GITHUB_ISSUE => 'GitHub issue '.$this->external_id,
            self::SOURCE_GITLAB_ISSUE => 'GitLab issue '.$this->external_id,
            self::SOURCE_JIRA => 'Jira '.$this->external_id,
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

    /** @return HasMany<JiraComment, $this> */
    public function jiraComments(): HasMany
    {
        return $this->hasMany(JiraComment::class);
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

        return match ($this->status) {
            self::STATUS_PR_OPEN => 'success',
            self::STATUS_MERGED => 'neutral',
            self::STATUS_PR_CLOSED => 'neutral',
            self::STATUS_PLAN_READY, self::STATUS_COMMENT_READY => 'warning',
            self::STATUS_COMMENT_POSTED => 'success',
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

    /** The owner (who started or picked it up) or a collaborator who is still in the team. */
    public function involves(User $user): bool
    {
        if ($this->project->organisation->roleOf($user) === null) {
            return false;
        }

        return $this->created_by === $user->id || $this->collaborators()->whereKey($user->id)->exists();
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

    /** @return HasMany<TaskMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(TaskMessage::class)->orderBy('id');
    }

    public function tokensUsed(): int
    {
        return (int) $this->messages()->toBase()
            ->selectRaw('coalesce(sum(input_tokens + output_tokens + cache_read_tokens + cache_write_tokens), 0) as total')
            ->value('total');
    }

    public function estimatedCost(): float
    {
        return $this->messages()->where('role', TaskMessage::ROLE_ASSISTANT)->get()->sum(fn (TaskMessage $m) => $m->estimatedCost());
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
            TaskMessage::STAGE_BUILD => 'Building the change',
            TaskMessage::STAGE_CONFLICTS => 'Resolving conflicts',
            '' => 'Earlier, not split',
        ];

        $stages = $calls->groupBy(fn (TaskMessage $m) => $m->stage ?? '')
            ->sortBy(fn ($group, $stage) => array_search($stage, array_keys($labels), true))
            ->map(fn ($group, $stage) => [
                'label' => $labels[$stage] ?? ucfirst($stage),
                'calls' => $group->count(),
                'tokens' => (int) $group->sum(fn (TaskMessage $m) => $m->input_tokens + $m->output_tokens + $m->cache_read_tokens + $m->cache_write_tokens),
                'cost' => $group->sum(fn (TaskMessage $m) => $m->estimatedCost()),
            ])
            ->values()
            ->all();

        $prompt = $calls->sum(fn (TaskMessage $m) => $m->input_tokens + $m->cache_read_tokens + $m->cache_write_tokens);

        return ['stages' => $stages, 'cache_rate' => $prompt > 0 ? $calls->sum('cache_read_tokens') / $prompt : 0.0];
    }
}
