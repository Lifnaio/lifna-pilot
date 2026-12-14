<?php

namespace App\Console\Commands;

use App\Services\Tasks\PlanAhead;
use Illuminate\Console\Command;

class PlanTicketsAhead extends Command
{
    protected $signature = 'pilot:plan-ahead';

    protected $description = 'Plan Jira tickets in To Do overnight, in projects that plan ahead, ready for whoever picks them up';

    public function handle(PlanAhead $planAhead): int
    {
        $this->info($planAhead->run().' Jira tickets sent for planning.');

        return self::SUCCESS;
    }
}
