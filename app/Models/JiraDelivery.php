<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One comment Pilot sends to a task's ticket, and how far it got. Reached only through its task, which carries the team boundary. */
#[Fillable(['status', 'attempts', 'claimed_at', 'jira_comment_id'])]
class JiraDelivery extends Model
{
    /** Someone is posting it now, or was when their process died. */
    public const STATUS_SENDING = 'sending';

    public const STATUS_SENT = 'sent';

    /** Jira definitely didn't take it, so it can be posted again at once. */
    public const STATUS_FAILED = 'failed';

    /** Jira never answered, so the comment may be there. The ticket is checked before it is posted again. */
    public const STATUS_UNCONFIRMED = 'unconfirmed';

    protected function casts(): array
    {
        return ['claimed_at' => 'datetime', 'attempts' => 'integer'];
    }

    /** @return BelongsTo<Task, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }
}
