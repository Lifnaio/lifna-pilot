<?php

namespace App\Console\Commands;

use App\Services\Demo\DemoMode;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Wipes a demonstration environment and seeds it again (decision A56). Only ever run by hand. It
 * refuses with demo mode off, with APP_ENV=production, on a forbidden host, and whenever the
 * database holds an account that isn't a test account, so a real database can't be emptied by it.
 */
#[Signature('lifna:demo:reset {--force : Skip the confirmation}')]
#[Description('Delete everything in a demonstration environment and seed it again')]
class DemoResetCommand extends Command
{
    public function handle(): int
    {
        if ($refusals = DemoMode::refusals()) {
            foreach ($refusals as $refusal) {
                $this->error($refusal);
            }

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm('This deletes every task, account and setting in this demonstration environment and seeds it again. Continue?')) {
            $this->line('Nothing was changed.');

            return self::SUCCESS;
        }

        $this->call('migrate:fresh', ['--force' => true]);

        return $this->call('lifna:demo:seed');
    }
}
