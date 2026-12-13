<?php

namespace App\Console\Commands;

use App\Services\Tasks\PullRequestSync;
use Illuminate\Console\Command;

class CheckPullRequests extends Command
{
    protected $signature = 'pilot:check-pull-requests';

    protected $description = 'Check Pilot\'s open pull requests for merges and merge conflicts';

    public function handle(PullRequestSync $pullRequests): int
    {
        $this->info($pullRequests->refreshOpen().' open pull requests checked.');

        return self::SUCCESS;
    }
}
