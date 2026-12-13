<?php

namespace App\Jobs;

use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Services\Tasks\PlanImplementer;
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

        $implementer->run($this->plan, $this->progress);
    }
}
