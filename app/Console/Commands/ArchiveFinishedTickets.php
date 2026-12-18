<?php

namespace App\Console\Commands;

use App\Services\Tasks\FinishedTicketSweep;
use Illuminate\Console\Command;

class ArchiveFinishedTickets extends Command
{
    protected $signature = 'pilot:archive-finished-tickets';

    protected $description = 'Archive tasks whose Jira ticket was marked done, or whose GitHub or GitLab issue was closed';

    public function handle(FinishedTicketSweep $sweep): int
    {
        $this->info($sweep->run().' tasks archived.');

        return self::SUCCESS;
    }
}
