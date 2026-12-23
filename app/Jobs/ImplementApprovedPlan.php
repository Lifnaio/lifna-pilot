<?php

namespace App\Jobs;

use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Services\Tasks\PlanImplementer;
use App\Services\Tasks\TaskService;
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

        // Checked where the work happens, not only where it is asked for: nothing is written for a plan that isn't
        // approved, or that a newer one has replaced since.
        $latest = $task->latestPlan();
        if ($latest?->id !== $this->plan->id || $latest->status !== TaskPlan::STATUS_APPROVED) {
            $this->progress->update(['status' => TaskMessage::STATUS_FAILED, 'error' => 'This plan isn\'t approved, so Pilot didn\'t change anything.']);
            $task->update(['status' => $latest?->status === TaskPlan::STATUS_PROPOSED ? Task::STATUS_PLAN_READY : Task::STATUS_PLANNING]);

            return;
        }

        $implementer->run($this->plan, $this->progress);
        app(TaskService::class)->releaseWaiting($task);
    }
}
