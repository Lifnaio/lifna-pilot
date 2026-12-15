<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A note from one person on a task to teammates they @mentioned. Never sent to the agent. */
#[Fillable(['task_id', 'user_id', 'body', 'mentioned_user_ids'])]
class TaskNote extends Model
{
    protected function casts(): array
    {
        return ['mentioned_user_ids' => 'array'];
    }

    /**
     * The note as escaped HTML with each mention picked out.
     *
     * @param  list<string>  $names  names of the people it mentions
     */
    public function bodyHtml(array $names): string
    {
        $html = e($this->body);

        foreach ($names as $name) {
            $html = preg_replace('/(?<![\w@])@'.preg_quote(e($name), '/').'(?![\w])/iu', '<span class="font-medium text-purple-700">@'.e($name).'</span>', $html);
        }

        return $html;
    }

    /** @return BelongsTo<Task, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
