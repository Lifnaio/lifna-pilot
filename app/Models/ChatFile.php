<?php

namespace App\Models;

use App\Services\Tasks\ChatImages;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A text file, such as a log, someone attached to a message in the task chat. The text lives on the private chat images disk. */
#[Fillable(['task_id', 'task_message_id', 'user_id', 'filename', 'size', 'path'])]
class ChatFile extends Model
{
    protected static function booted(): void
    {
        static::deleted(fn (ChatFile $file) => ChatImages::disk()?->delete($file->path));
    }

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

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function contents(): ?string
    {
        return ChatImages::disk()?->get($this->path);
    }
}
