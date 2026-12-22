<?php

namespace App\Console\Commands;

use App\Services\Security\SecurityUpdates;
use Illuminate\Console\Command;

class ScanVulnerabilities extends Command
{
    protected $signature = 'pilot:scan-vulnerabilities';

    protected $description = 'Read Dependabot alerts for repositories whose workflow schedules a security scan, and start tasks for new ones';

    public function handle(SecurityUpdates $security): int
    {
        $this->info($security->runScheduled().' security tasks started.');

        return self::SUCCESS;
    }
}
