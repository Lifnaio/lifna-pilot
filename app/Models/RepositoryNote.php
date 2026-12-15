<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One version of what Pilot has learned about a repository. The newest version is the current notes. */
#[Fillable(['organisation_id', 'project_repository_id', 'body', 'reason', 'task_id', 'user_id', 'restored_from_id', 'model', 'input_tokens', 'output_tokens', 'cache_read_tokens', 'cache_write_tokens'])]
class RepositoryNote extends Model
{
    public const REASON_BUILT = 'built';

    public const REASON_LEARNED = 'learned';

    public const REASON_EDITED = 'edited';

    public const REASON_RESTORED = 'restored';

    public const REASON_CLEARED = 'cleared';

    protected function casts(): array
    {
        return [
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'cache_read_tokens' => 'integer',
            'cache_write_tokens' => 'integer',
        ];
    }

    public function isEmpty(): bool
    {
        return trim((string) $this->body) === '';
    }

    public function estimatedCost(): float
    {
        return TaskMessage::costOf($this->model, $this->getAttributes());
    }

    /** What made this version, in words, for the history list. */
    public function reasonLabel(): string
    {
        $who = $this->user?->name ?? 'A former member';

        return match ($this->reason) {
            self::REASON_BUILT => $this->user ? "Built from the code by Pilot, asked by {$who}" : 'Built from the code by Pilot',
            self::REASON_LEARNED => 'Learned from '.($this->task ? "\"{$this->task->title}\"" : 'a merged task'),
            self::REASON_EDITED => "Edited by {$who}",
            self::REASON_RESTORED => "Earlier version restored by {$who}",
            self::REASON_CLEARED => "Cleared by {$who}",
            default => 'Changed',
        };
    }

    /** @return BelongsTo<Organisation, $this> */
    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    /** @return BelongsTo<ProjectRepository, $this> */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(ProjectRepository::class, 'project_repository_id');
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
}
