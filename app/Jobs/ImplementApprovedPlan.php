<?php

namespace App\Jobs;

use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Services\Tasks\PlanImplementer;
use App\Services\Workflows\WorkflowService;
use Illuminate\Foundation\Bus\Dispatchable;

class ImplementApprovedPlan
{
    use Dispatchable;

    public function __construct(public readonly TaskPlan $plan, public readonly TaskMessage $progress) {}

    public function handle(PlanImplementer $implementer): void
    {
        // Writing several files can take minutes; the response has already been sent.
        set_time_limit(600);

        if ($this->progress->fresh()?->status !== TaskMessage::STATUS_PENDING) {
            return;
        }

        // An investigation-only workflow never writes code, whatever path asked for a build (A47).
        $task = $this->plan->task;
        if (! app(WorkflowService::class)->settingsFor($task)->build) {
            $this->progress->update(['status' => TaskMessage::STATUS_FAILED, 'error' => 'This task follows an investigation-only workflow, so Pilot doesn\'t change files, create branches or open pull requests.']);
            $task->update(['status' => $this->plan->fresh()->status === TaskPlan::STATUS_APPROVED ? Task::STATUS_INVESTIGATED : Task::STATUS_PLAN_READY]);

            return;
        }

        $implementer->run($this->plan, $this->progress);
    }
}
