<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

#[Fillable(['task_id', 'tester_id', 'requested_by', 'commits', 'status', 'note', 'steps', 'recorded_at'])]
class TaskTestRun extends Model
{
    public const STATUS_REQUESTED = 'requested';

    public const STATUS_PASSED = 'passed';

    public const STATUS_FAILED = 'failed';

    /** Overtaken by a newer commit before anyone recorded a result. */
    public const STATUS_OUTDATED = 'outdated';

    protected function casts(): array
    {
        return ['commits' => 'array', 'steps' => 'array', 'recorded_at' => 'datetime'];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function tester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'tester_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function hasResult(): bool
    {
        return in_array($this->status, [self::STATUS_PASSED, self::STATUS_FAILED], true);
    }

    /** @return array<int, string> the steps the tester ticked, by their number in the plan's list */
    public function stepsDone(): array
    {
        return collect($this->steps ?? [])->mapWithKeys(fn (array $step, int $at) => [$at + 1 => $step])
            ->filter(fn (array $step) => $step['done'])->map(fn (array $step) => $step['text'])->all();
    }

    /** The commits tested, shortened, such as "abc1234" or "shop abc1234, payments def5678". */
    public function commitLabel(): string
    {
        $commits = array_filter($this->commits ?? []);

        if (count($commits) <= 1) {
            return substr((string) (array_values($commits)[0] ?? ''), 0, 7) ?: 'the latest commit';
        }

        return collect($commits)->map(fn (string $sha, string $repository) => Str::afterLast($repository, '/').' '.substr($sha, 0, 7))->join(', ');
    }
}
