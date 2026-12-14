<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One helper the agent sent to explore the repository, kept apart from the reply it served
 * because it runs on a different, cheaper model and must be priced as that model.
 */
#[Fillable(['task_id', 'task_message_id', 'stage', 'question', 'model', 'rounds', 'files_read', 'input_tokens', 'output_tokens', 'cache_read_tokens', 'cache_write_tokens', 'cache_write_1h_tokens'])]
class TaskHelperRun extends Model
{
    /** Exploring the repository for the planning or support chat. */
    public const STAGE_EXPLORE = 'explore';

    /** @return BelongsTo<Task, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** @return BelongsTo<TaskMessage, $this> */
    public function message(): BelongsTo
    {
        return $this->belongsTo(TaskMessage::class, 'task_message_id');
    }

    public function tokens(): int
    {
        return $this->input_tokens + $this->output_tokens + $this->cache_read_tokens + $this->cache_write_tokens;
    }

    public function estimatedCost(): float
    {
        return TaskMessage::costOf($this->model, $this->getAttributes());
    }
}
