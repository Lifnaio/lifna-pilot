<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['task_id', 'user_id', 'role', 'body', 'status', 'batch_id', 'error', 'model', 'input_tokens', 'output_tokens', 'cache_read_tokens', 'cache_write_tokens'])]
class TaskMessage extends Model
{
    public const ROLE_USER = 'user';

    public const ROLE_ASSISTANT = 'assistant';

    public const STATUS_PENDING = 'pending';

    public const STATUS_COMPLETE = 'complete';

    public const STATUS_FAILED = 'failed';

    /** Waiting on the Message Batches API ("Plan overnight"), billed at half price. */
    public const STATUS_QUEUED = 'queued';

    public const BATCH_DISCOUNT = 0.5;

    /** @return BelongsTo<Task, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isQueued(): bool
    {
        return $this->status === self::STATUS_QUEUED;
    }

    public function wasBatched(): bool
    {
        return $this->batch_id !== null;
    }

    public function estimatedCost(): float
    {
        $price = config("pilot.ai.prices.{$this->model}");

        if (! $price) {
            return 0.0;
        }

        $cost = ($this->input_tokens * $price['input']
            + $this->output_tokens * $price['output']
            + $this->cache_read_tokens * $price['cache_read']
            + $this->cache_write_tokens * $price['cache_write']) / 1_000_000;

        return $this->wasBatched() ? $cost * self::BATCH_DISCOUNT : $cost;
    }
}
