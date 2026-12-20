<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['organisation_id', 'provider', 'api_key', 'key_hint', 'chat_model', 'verified_at', 'created_by'])]
#[Hidden(['api_key'])]
class AiCredential extends Model
{
    public const ANTHROPIC = 'anthropic';

    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
            'verified_at' => 'datetime',
        ];
    }

    /** The model one task asked for; set by forTask() and never saved. */
    private ?string $taskModel = null;

    public function chatModel(): string
    {
        $models = config('pilot.ai.chat_models');

        if ($this->taskModel !== null && array_key_exists($this->taskModel, $models)) {
            return $this->taskModel;
        }

        return array_key_exists((string) $this->chat_model, $models) ? $this->chat_model : array_key_first($models);
    }

    /**
     * The team's key, answering for one task: a task may name its own model, and everything the
     * agent does for that task then uses it. A model that is no longer offered falls back to the team's.
     */
    public function forTask(Task $task): static
    {
        $this->taskModel = $task->chat_model;

        return $this;
    }

    /** @return BelongsTo<Organisation, $this> */
    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }
}
