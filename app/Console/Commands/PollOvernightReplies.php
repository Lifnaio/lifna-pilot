<?php

namespace App\Console\Commands;

use App\Services\Tasks\OvernightPlanner;
use Illuminate\Console\Command;

class PollOvernightReplies extends Command
{
    protected $signature = 'pilot:poll-overnight';

    protected $description = 'Collect finished "Plan overnight" replies from the Message Batches API';

    public function handle(OvernightPlanner $planner): int
    {
        $this->info($planner->poll().' overnight replies collected.');

        return self::SUCCESS;
    }
}
