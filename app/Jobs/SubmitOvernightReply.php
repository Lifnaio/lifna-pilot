<?php

namespace App\Jobs;

use App\Models\TaskMessage;
use App\Services\Tasks\OvernightPlanner;
use Illuminate\Foundation\Bus\Dispatchable;

class SubmitOvernightReply
{
    use Dispatchable;

    public function __construct(public readonly TaskMessage $reply) {}

    public function handle(OvernightPlanner $planner): void
    {
        $planner->submit($this->reply);
    }
}
