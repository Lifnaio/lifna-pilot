<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/** A screenshot someone attached to a message in the task chat. The file lives on the private chat images disk. */
#[Fillable(['task_id', 'task_message_id', 'user_id', 'filename', 'mime_type', 'size', 'width', 'height', 'path'])]
class ChatImage extends Model
{
    protected static function booted(): void
    {
        static::deleted(fn (ChatImage $image) => Storage::disk(config('pilot.chat_images.disk'))->delete($image->path));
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
        return Storage::disk(config('pilot.chat_images.disk'))->get($this->path);
    }
}
