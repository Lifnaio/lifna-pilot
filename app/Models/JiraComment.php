<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['task_message_id', 'body', 'status', 'posted_by', 'posted_body', 'jira_comment_id', 'posted_at'])]
class JiraComment extends Model
{
    public const STATUS_PROPOSED = 'proposed';

    public const STATUS_SUPERSEDED = 'superseded';

    public const STATUS_POSTED = 'posted';

    protected function casts(): array
    {
        return ['posted_at' => 'datetime'];
    }

    /** @return BelongsTo<Task, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** @return BelongsTo<User, $this> */
    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }
}
