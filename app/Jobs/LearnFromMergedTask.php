<?php

namespace App\Jobs;

use App\Models\Task;
use App\Services\Repositories\RepositoryNotes;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Runs after the response, so a webhook or page view never waits for Claude to update the notes. */
class LearnFromMergedTask
{
    use Dispatchable;

    public function __construct(public readonly Task $task) {}

    public function handle(RepositoryNotes $notes): void
    {
        try {
            $notes->learnFrom($this->task);
        } catch (Throwable $e) {
            Log::warning('Repository notes update failed', ['task_id' => $this->task->id, 'error' => $e->getMessage()]);
        }
    }
}
