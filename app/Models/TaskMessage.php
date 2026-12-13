<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['task_id', 'user_id', 'role', 'body', 'status', 'error', 'model', 'input_tokens', 'output_tokens', 'cache_read_tokens', 'cache_write_tokens'])]
class TaskMessage extends Model
{
    public const ROLE_USER = 'user';

    public const ROLE_ASSISTANT = 'assistant';

    public const STATUS_PENDING = 'pending';

    public const STATUS_COMPLETE = 'complete';

    public const STATUS_FAILED = 'failed';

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

    public function estimatedCost(): float
    {
        $price = config("pilot.ai.prices.{$this->model}");

        if (! $price) {
            return 0.0;
        }

        return ($this->input_tokens * $price['input']
            + $this->output_tokens * $price['output']
            + $this->cache_read_tokens * $price['cache_read']
            + $this->cache_write_tokens * $price['cache_write']) / 1_000_000;
    }
}
