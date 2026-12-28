<?php

namespace App\Models;

use App\Services\Reports\AiCurrency;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['task_id', 'user_id', 'role', 'source', 'external_id', 'body', 'fix_and_push', 'questions', 'suggested_replies', 'status', 'batch_id', 'error', 'error_detail', 'model', 'input_tokens', 'output_tokens', 'cache_read_tokens', 'cache_write_tokens', 'cache_write_1h_tokens', 'stage', 'designs', 'removed_images'])]
class TaskMessage extends Model
{
    public const ROLE_USER = 'user';

    public const ROLE_ASSISTANT = 'assistant';

    /** Pull request activity from GitHub. Written by people outside Pilot's approval rules, so always untrusted. */
    public const SOURCE_GITHUB = 'github';

    /** Comments on the task's Jira ticket, written by anyone who can comment there. Always untrusted. */
    public const SOURCE_JIRA = 'jira';

    public const STATUS_PENDING = 'pending';

    public const STATUS_COMPLETE = 'complete';

    public const STATUS_FAILED = 'failed';

    /** Waiting on the Message Batches API ("Plan overnight"), billed at half price. */
    public const STATUS_QUEUED = 'queued';

    /**
     * Written while Pilot was busy, and not part of the conversation yet: Task::messages() leaves it out, and
     * WaitingMessages sends it once Pilot is free.
     */
    public const STATUS_WAITING = 'waiting';

    public const BATCH_DISCOUNT = 0.5;

    /** A reply in the task chat, live or overnight. */
    public const STAGE_REPLY = 'reply';

    /** Carrying out an approved plan: finding the files and writing the change. */
    public const STAGE_BUILD = 'build';

    /** Merging the base branch into an open pull request whose files conflict. */
    public const STAGE_CONFLICTS = 'conflicts';

    /** Opens the note left when someone presses Stop: the reply ends there, but nothing went wrong. */
    public const STOPPED_BY = 'Stopped by ';

    public function wasStoppedByPerson(): bool
    {
        return $this->status === self::STATUS_FAILED && str_starts_with((string) $this->error, self::STOPPED_BY);
    }

    /** @return HasMany<ChatFile, $this> */
    public function files(): HasMany
    {
        return $this->hasMany(ChatFile::class)->orderBy('id');
    }

    /**
     * Figma designs sent with this message. The `designs` column is something else: which saved copies the agent was given
     * for a reply (DesignContext).
     *
     * @return HasMany<TaskDesign, $this>
     */
    public function attachedDesigns(): HasMany
    {
        return $this->hasMany(TaskDesign::class)->whereNull('removed_at')->orderBy('id');
    }

    /** @return HasMany<ChatImage, $this> */
    public function images(): HasMany
    {
        return $this->hasMany(ChatImage::class)->orderBy('id');
    }

    /** @return BelongsTo<Task, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** @return HasMany<TaskHelperRun, $this> */
    public function helperRuns(): HasMany
    {
        return $this->hasMany(TaskHelperRun::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @var array<string, mixed> */
    protected $attributes = ['removed_images' => 0];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['questions' => 'array', 'suggested_replies' => 'array', 'designs' => 'array', 'fix_and_push' => 'boolean', 'removed_images' => 'integer'];
    }

    /**
     * Whether these are the agent's open questions: nobody has written since. Pass the task's messages
     * when they are already loaded, to save a query per message.
     *
     * @param  iterable<TaskMessage>|null  $messages
     */
    public function hasOpenQuestions(?iterable $messages = null): bool
    {
        if (! $this->questions || $this->status !== self::STATUS_COMPLETE) {
            return false;
        }

        if ($messages !== null) {
            return collect($messages)->max('id') === $this->id;
        }

        return ! self::where('task_id', $this->task_id)->where('id', '>', $this->id)->where('status', '!=', self::STATUS_WAITING)->exists();
    }

    public function isFromGitHub(): bool
    {
        return $this->source === self::SOURCE_GITHUB;
    }

    public function isFromJira(): bool
    {
        return $this->source === self::SOURCE_JIRA;
    }

    /** Activity from outside Pilot (GitHub or Jira), as opposed to a team member's own message. */
    public function isExternal(): bool
    {
        return $this->isFromGitHub() || $this->isFromJira();
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isQueued(): bool
    {
        return $this->status === self::STATUS_QUEUED;
    }

    public function isWaiting(): bool
    {
        return $this->status === self::STATUS_WAITING;
    }

    public function wasBatched(): bool
    {
        return $this->batch_id !== null;
    }

    public function estimatedCost(): float
    {
        return self::costOf($this->model, $this->getAttributes(), $this->wasBatched());
    }

    /**
     * Estimated cost of a set of token counts in Pilot's AI currency, from the US dollar prices in config/pilot.php.
     *
     * @param  array<string, mixed>|object  $tokens  input_tokens, output_tokens, cache_read_tokens, cache_write_tokens and cache_write_1h_tokens
     */
    public static function costOf(?string $model, array|object $tokens, bool $batched = false): float
    {
        $price = config("pilot.ai.prices.{$model}");

        if (! $price) {
            return 0.0;
        }

        $tokens = (array) $tokens;
        $hour = (int) ($tokens['cache_write_1h_tokens'] ?? 0);

        $cost = ((int) ($tokens['input_tokens'] ?? 0) * $price['input']
            + (int) ($tokens['output_tokens'] ?? 0) * $price['output']
            + (int) ($tokens['cache_read_tokens'] ?? 0) * $price['cache_read']
            // cache_write_tokens includes the hour-long writes, which cost more.
            + ((int) ($tokens['cache_write_tokens'] ?? 0) - $hour) * $price['cache_write']
            + $hour * ($price['cache_write_1h'] ?? $price['cache_write'] * 1.6)) / 1_000_000 * AiCurrency::rate();

        return $batched ? $cost * self::BATCH_DISCOUNT : $cost;
    }
}
