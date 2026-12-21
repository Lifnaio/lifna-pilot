<?php

namespace App\Console\Commands;

use App\Services\Demo\DemoMode;
use App\Services\Demo\DemoSeeder;
use App\Services\Demo\DemoWorld;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Fills a demonstration environment with its test data (decision A56), or brings data seeded by an
 * earlier version up to date. Laravel Cloud runs it on every deployment with --if-enabled: it does
 * nothing anywhere demo mode is off, seeds an empty preview, and on later deployments adds only the
 * accounts, teams, repositories and scenarios that are missing, keeping everything testers changed.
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

        $password = (string) config('pilot.demo.password');

        // A configured secret only: a generated password would have to be printed in the deployment log to be any use.
        if (mb_strlen($password) < 12) {
            $this->error('Set PILOT_DEMO_PASSWORD (at least 12 characters) in the environment\'s secrets. Every demonstration account signs in with it.');

            return self::FAILURE;
        }

        $started = microtime(true);
        $result = $seeder->run($password, fn (string $step) => $this->line("  {$step}"));

        $this->newLine();
        $this->line($result['from'] === null
            ? 'Seeded demonstration dataset version '.$result['to'].'.'
            : 'Demonstration dataset: version '.$result['from'].' to '.$result['to'].'. Anything already here was kept as it is.');

        if ($result['added'] === []) {
            $this->line('Nothing was missing.');
        } else {
            $groups = collect($result['added'])->groupBy(fn (string $key) => Str::before($key, ':'))->map(fn ($keys) => $keys->map(fn ($key) => Str::after($key, ':'))->implode(', '));
            foreach ($groups as $kind => $keys) {
                $this->line("Added {$kind}: {$keys}");
            }
        }

        foreach ($result['warnings'] as $warning) {
            $this->warn("Not built in full: {$warning}");
        }

        $this->newLine();
        $this->table(['Account', 'Email', 'Role'], collect(DemoWorld::people())->map(fn (array $person, string $key) => [
            $person['name'], DemoWorld::email($key), ($person['super_admin'] ?? false) ? 'super admin' : ($person['role'] ?? 'own team only'),
        ])->values()->all());

        $this->line('New accounts use the password in PILOT_DEMO_PASSWORD. Accounts that were already here keep theirs; lifna:demo:passwords sets them all to it.');
        $this->info(sprintf('Done in %.0f seconds. Sign in and open /demo for the guide.', microtime(true) - $started));

        return self::SUCCESS;
    }
}
