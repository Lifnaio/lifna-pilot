<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Demo\DemoMode;
use App\Services\Demo\DemoSeeder;
use App\Services\Demo\DemoWorld;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Fills a demonstration environment with its test data (decision A56). Laravel Cloud runs it as an
 * initial deploy command with --if-enabled, so it seeds on the first deployment of a preview and
 * does nothing anywhere demo mode is off. Later deployments find the data already there and keep it.
 */
#[Signature('lifna:demo:seed {--if-enabled : Do nothing, successfully, unless PILOT_DEMO is on}')]
#[Description('Seed a demonstration environment with test accounts, simulated integrations and tasks')]
class DemoSeedCommand extends Command
{
    public function handle(DemoSeeder $seeder): int
    {
        if ($this->option('if-enabled') && ! config('pilot.demo.enabled')) {
            $this->line('Demo mode is off (PILOT_DEMO is not set), so there is nothing to seed.');

            return self::SUCCESS;
        }

        // Checked before migrating, which would otherwise create a throwaway SQLite file on a preview with no database.
        if ($database = DemoMode::databaseRefusal()) {
            $this->error($database);

            return self::FAILURE;
        }

        // Before checking the accounts: on a preview's first deployment the tables don't exist yet.
        $this->call('migrate', ['--force' => true]);

        if ($refusals = DemoMode::refusals()) {
            foreach ($refusals as $refusal) {
                $this->error($refusal);
            }

            return self::FAILURE;
        }

        if (User::query()->exists()) {
            $this->info('Demonstration data is already here, so it was kept. Use lifna:demo:reset to start again.');

            return self::SUCCESS;
        }

        $password = (string) config('pilot.demo.password');
        $generated = $password === '';

        if ($generated) {
            $password = Str::password(20, symbols: false);
        } elseif (mb_strlen($password) < 12) {
            $this->error('PILOT_DEMO_PASSWORD must be at least 12 characters.');

            return self::FAILURE;
        }

        $started = microtime(true);
        $warnings = $seeder->run($password, fn (string $step) => $this->line("  {$step}"));

        foreach ($warnings as $warning) {
            $this->warn("Not built in full: {$warning}");
        }

        $this->newLine();
        $this->table(['Account', 'Email', 'Role'], collect(DemoWorld::people())->map(fn (array $person, string $key) => [
            $person['name'], DemoWorld::email($key), ($person['super_admin'] ?? false) ? 'super admin' : ($person['role'] ?? 'own team only'),
        ])->values()->all());

        // Printed once, to the deployment log only, and never stored anywhere readable.
        $this->line($generated
            ? "Every account's password: {$password} (generated because PILOT_DEMO_PASSWORD is not set)"
            : 'Every account uses the password in PILOT_DEMO_PASSWORD.');
        $this->info(sprintf('Demonstration data seeded in %.0f seconds. Sign in and open /demo for the guide.', microtime(true) - $started));

        return self::SUCCESS;
    }
}
