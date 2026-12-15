<?php

namespace App\Console\Commands;

use App\Services\Tasks\AttentionEmails;
use Illuminate\Console\Command;

class EmailTasksThatNeedPeople extends Command
{
    protected $signature = 'pilot:email-needs-you';

    protected $description = 'Email people when a task they picked up has been waiting on them for a few minutes';

    public function handle(AttentionEmails $emails): int
    {
        $this->info($emails->run().' emails sent.');

        return self::SUCCESS;
    }
}
