<?php

namespace App\Models;

use Database\Factories\TaskFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['project_id', 'project_repository_id', 'created_by', 'title', 'description', 'source', 'external_id', 'external_url', 'status', 'branch', 'pull_request_number', 'pull_request_url', 'merged_at'])]
class Task extends Model
{
    /** @use HasFactory<TaskFactory> */
    use HasFactory, SoftDeletes;

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_GITHUB_ISSUE = 'github_issue';

    public const SOURCE_JIRA = 'jira';

    public const STATUS_PLANNING = 'open';

    public const STATUS_PLAN_READY = 'plan_ready';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_IMPLEMENTING = 'implementing';

    public const STATUS_PR_OPEN = 'pr_open';

    public const STATUS_MERGED = 'merged';

    public const STATUS_PR_CLOSED = 'pr_closed';

    /** Finished tasks drop out of the sidebar but stay on the project page and in reports. */
    public const FINISHED = [self::STATUS_MERGED, self::STATUS_PR_CLOSED];

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_PLAN_READY => 'Plan ready for review',
            // Approval moves straight to implementing, so resting here means the last attempt failed.
            self::STATUS_APPROVED => 'Needs a retry',
            self::STATUS_IMPLEMENTING => 'Writing the change',
            self::STATUS_PR_OPEN => 'Pull request open',
            self::STATUS_MERGED => 'Merged',
            self::STATUS_PR_CLOSED => 'Closed without merging',
            default => 'Planning',
        };
    }

    protected function casts(): array
    {
        return ['merged_at' => 'datetime'];
    }

    public function sourceLabel(): string
    {
        return match ($this->source) {
            self::SOURCE_GITHUB_ISSUE => 'GitHub issue '.$this->external_id,
            self::SOURCE_JIRA => 'Jira '.$this->external_id,
            default => 'Created in Pilot',
        };
    }

    public function isImported(): bool
    {
        return $this->source !== self::SOURCE_MANUAL;
    }

    public function statusTone(): string
    {
        return match ($this->status) {
            self::STATUS_PR_OPEN => 'success',
            self::STATUS_MERGED => 'neutral',
            self::STATUS_PR_CLOSED => 'neutral',
            self::STATUS_PLAN_READY => 'warning',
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

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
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
}
