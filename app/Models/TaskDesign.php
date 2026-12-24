<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** A Figma frame on a task. Pilot keeps a copy of it as it was each time it changed (TaskDesignSnapshot). */
#[Fillable(['task_id', 'user_id', 'task_message_id', 'file_key', 'node_id', 'name', 'file_name', 'source', 'status', 'file_version', 'attached_at', 'removed_at', 'checked_at', 'read_at'])]
class TaskDesign extends Model
{
    public const SOURCE_LINK = 'link';

    /** Found in the ticket or issue the task came from. */
    public const SOURCE_TICKET = 'ticket';

    /** A link nobody with a Figma account has opened for Pilot yet. */
    public const STATUS_UNREAD = 'unread';

    public const STATUS_OK = 'ok';

    public const STATUS_NO_ACCESS = 'no_access';

    protected static function booted(): void
    {
        // One by one, so each saved picture goes with its row.
        static::deleting(fn (TaskDesign $design) => $design->snapshots()->get()->each->delete());
    }

    protected function casts(): array
    {
        return ['attached_at' => 'datetime', 'removed_at' => 'datetime', 'checked_at' => 'datetime', 'read_at' => 'datetime'];
    }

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

    /** @return BelongsTo<TaskMessage, $this> */
    public function message(): BelongsTo
    {
        return $this->belongsTo(TaskMessage::class, 'task_message_id');
    }

    /** @return HasMany<TaskDesignSnapshot, $this> */
    public function snapshots(): HasMany
    {
        return $this->hasMany(TaskDesignSnapshot::class)->orderBy('id');
    }

    /** @return HasOne<TaskDesignSnapshot, $this> */
    public function latestSnapshot(): HasOne
    {
        return $this->hasOne(TaskDesignSnapshot::class)->latestOfMany();
    }

    /** @param  Builder<self>  $query */
    public function scopeOnTask(Builder $query): void
    {
        $query->whereNotNull('attached_at')->whereNull('removed_at');
    }

    public function label(): string
    {
        return $this->name ?? 'Figma design';
    }

    public function url(): string
    {
        return "https://www.figma.com/design/{$this->file_key}?node-id=".rawurlencode(str_replace(':', '-', $this->node_id));
    }
}
