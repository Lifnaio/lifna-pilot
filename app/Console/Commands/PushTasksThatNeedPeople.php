<?php

namespace App\Console\Commands;

use App\Services\Notifications\PushDevices;
use App\Services\Notifications\TaskPushes;
use Illuminate\Console\Command;

class PushTasksThatNeedPeople extends Command
{
    protected $signature = 'pilot:push-needs-you';

    protected $description = 'Send push notifications that were missed or failed, and forget devices nobody uses any more';

    public function handle(TaskPushes $pushes, PushDevices $devices): int
    {
        $this->info($pushes->run().' push notifications sent.');
        $devices->prune();

        return self::SUCCESS;
    }
}
