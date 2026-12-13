<?php

namespace App\Models;

use Database\Factories\TaskFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['project_id', 'project_repository_id', 'created_by', 'title', 'description', 'source', 'mode', 'external_id', 'external_url', 'ticket_files', 'ticket_files_checked_at', 'status', 'branch', 'pull_request_number', 'pull_request_url', 'merged_at'])]
class Task extends Model
{
    /** @use HasFactory<TaskFactory> */
    use HasFactory, SoftDeletes;

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_GITHUB_ISSUE = 'github_issue';

    public const SOURCE_JIRA = 'jira';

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

    public function statusLabel(): string
    {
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
        return ['merged_at' => 'datetime', 'ticket_files' => 'array', 'ticket_files_checked_at' => 'datetime'];
    }

    public function sourceLabel(): string
    {
        return match ($this->source) {
            self::SOURCE_GITHUB_ISSUE => 'GitHub issue '.$this->external_id,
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
