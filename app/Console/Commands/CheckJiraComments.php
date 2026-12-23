<?php

namespace App\Console\Commands;

use App\Services\Tasks\JiraTicketFeedback;
use Illuminate\Console\Command;

class CheckJiraComments extends Command
{
    protected $signature = 'pilot:check-jira-comments';

    protected $description = 'Bring new comments on Jira tickets into tasks whose pull request is open or recently merged';

    public function handle(JiraTicketFeedback $feedback): int
    {
        $this->info($feedback->checkOpen().' tickets checked.');

        return self::SUCCESS;
    }
}
