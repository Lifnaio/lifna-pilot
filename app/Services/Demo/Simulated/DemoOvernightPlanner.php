<?php

namespace App\Services\Demo\Simulated;

use App\Models\TaskMessage;
use App\Services\Tasks\AgentReplier;
use App\Services\Tasks\OvernightPlanner;

/**
 * "Plan overnight" in a demonstration environment (decision A55). There is no batch API and no
 * scheduler to collect from one, so the reply is written straight away, as if the night had passed.
 */
class DemoOvernightPlanner extends OvernightPlanner
{
    public function submit(TaskMessage $reply): void
    {
        $reply = $reply->fresh();

        if (! $reply?->isQueued()) {
            return;
        }

        $reply->update(['status' => TaskMessage::STATUS_PENDING]);
        app(AgentReplier::class)->reply($reply);
    }
}
