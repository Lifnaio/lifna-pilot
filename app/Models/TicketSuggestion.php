<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Arr;

/**
 * An update Pilot would make to a task's ticket: a status move, comments, or both. Nothing reaches
 * the ticket until a person accepts it. Reached only through its task, which carries the team boundary.
 */
#[Fillable(['task_id', 'stage', 'target', 'target_name', 'sent_target', 'comments', 'assign', 'status', 'decided_by', 'decided_at'])]
class TicketSuggestion extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_DECLINED = 'declined';

    /** A later suggestion for the same ticket replaced it before anyone answered. */
    public const STATUS_REPLACED = 'replaced';

    protected function casts(): array
    {
        return ['comments' => 'boolean', 'assign' => 'boolean', 'decided_at' => 'datetime'];
    }

    /** @return BelongsTo<Task, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    /** What accepting it does, in words. */
    public function summary(): string
    {
        $key = $this->task->external_id;
        $move = $this->target !== null ? "move {$key} to ".($this->target_name ?: 'the status chosen for "'.lcfirst(JiraProjectLink::STAGES[$this->stage] ?? $this->stage).'"') : null;
        $comment = $this->comments ? match ($this->stage) {
            JiraProjectLink::STAGE_PLAN_APPROVED => 'post the approved plan as a comment',
            JiraProjectLink::STAGE_PR_OPENED => 'comment with the pull request link',
            JiraProjectLink::STAGE_UAT => 'comment with the test steps',
            default => 'add a comment',
        } : null;

        $assign = $this->assign ? 'assign it to '.($this->task->creator?->name ?? 'whoever picked it up') : null;

        return ucfirst(Arr::join(array_values(array_filter([$move, $assign, $comment])), ', ', ' and '));
    }
}
