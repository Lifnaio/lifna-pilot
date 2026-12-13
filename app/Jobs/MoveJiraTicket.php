<?php

namespace App\Jobs;

use App\Models\Task;
use App\Services\Jira\JiraFollowThrough;
use Illuminate\Foundation\Bus\Dispatchable;

/** Runs after the response, so a slow Jira never holds up approving a plan or a GitHub webhook. */
class MoveJiraTicket
{
    use Dispatchable;

    public function __construct(public readonly Task $task, public readonly string $stage) {}

    public function handle(JiraFollowThrough $followThrough): void
    {
        $followThrough->move($this->task, $this->stage);
    }
}
