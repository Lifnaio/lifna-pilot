<?php

namespace App\Jobs;

use App\Models\Task;
use App\Models\TaskMessage;
use App\Services\Tasks\PlanAhead;
use Illuminate\Foundation\Bus\Dispatchable;

/** Runs after the response, so a slow Jira never holds up collecting overnight replies. */
class ShareAheadPlan
{
    use Dispatchable;

    public function __construct(public readonly Task $task, public readonly TaskMessage $reply) {}

    public function handle(PlanAhead $planAhead): void
    {
        $planAhead->share($this->task, $this->reply);
    }
}
