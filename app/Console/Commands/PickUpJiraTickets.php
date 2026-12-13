<?php

namespace App\Console\Commands;

use App\Services\Tasks\JiraPickup;
use Illuminate\Console\Command;

class PickUpJiraTickets extends Command
{
    protected $signature = 'pilot:pickup-jira';

    protected $description = 'Start tasks for Jira tickets labelled for Pilot, in projects that pick them up';

    public function handle(JiraPickup $pickup): int
    {
        $this->info($pickup->run().' Jira tickets picked up.');

        return self::SUCCESS;
    }
}
