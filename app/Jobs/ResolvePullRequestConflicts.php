<?php

namespace App\Jobs;

use App\Models\Task;
use App\Models\TaskMessage;
use App\Services\Tasks\ConflictResolver;
use App\Services\Tasks\PullRequestFeedback;
use App\Services\Tasks\TaskService;
use Illuminate\Foundation\Bus\Dispatchable;

class ResolvePullRequestConflicts
{
    use Dispatchable;

    public function __construct(public readonly Task $task, public readonly TaskMessage $progress) {}

    public function handle(ConflictResolver $resolver, PullRequestFeedback $feedback, TaskService $tasks): void
    {
        // Several GitHub calls and a long Claude reply; the response has already been sent.
        set_time_limit(600);

        if ($this->progress->fresh()?->status !== TaskMessage::STATUS_PENDING) {
            return;
        }

        $resolver->run($this->task, $this->progress);
        $tasks->releaseWaiting($this->task);
        $feedback->answerWaiting($this->task);
    }
}
