<?php

namespace App\Console\Commands;

use App\Jobs\WatchSite;
use App\Services\Hosting\SiteWatch\SiteWatcher;
use Illuminate\Console\Command;

class WatchSites extends Command
{
    protected $signature = 'pilot:watch-sites';

    protected $description = 'Check the live sites of repositories that have site watching on';

    public function handle(SiteWatcher $watcher): int
    {
        $count = 0;
        foreach ($watcher->watched()->cursor() as $repository) {
            WatchSite::dispatch($repository);
            $count++;
        }

        $this->info("{$count} sites queued for a check.");

        return self::SUCCESS;
    }
}
