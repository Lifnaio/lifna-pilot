<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Demo\DemoMode;
use App\Services\Demo\DemoWorld;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

/**
 * Sets every demonstration account's password to PILOT_DEMO_PASSWORD, for when the secret changed after the accounts
 * were seeded (decision A56). Only ever run by hand, with the same refusals as a reset, and it never prints the password.
 */
#[Signature('lifna:demo:passwords {--force : Skip the confirmation}')]
#[Description('Set every demonstration account\'s password to PILOT_DEMO_PASSWORD')]
class DemoPasswordsCommand extends Command
{
    public function handle(): int
    {
        if ($refusals = DemoMode::refusals()) {
            foreach ($refusals as $refusal) {
                $this->error($refusal);
            }

            return self::FAILURE;
        }

        $password = (string) config('pilot.demo.password');
        if (mb_strlen($password) < 12) {
            $this->error('Set PILOT_DEMO_PASSWORD (at least 12 characters) first.');

            return self::FAILURE;
        }

        $emails = collect(array_keys(DemoWorld::people()))->map(fn (string $key) => DemoWorld::email($key));
        $users = User::query()->whereIn('email', $emails)->get();

        if (! $this->option('force') && ! $this->confirm("Set the password of {$users->count()} demonstration accounts to PILOT_DEMO_PASSWORD?")) {
            $this->line('Nothing was changed.');

            return self::SUCCESS;
        }

        $hash = Hash::make($password);
        foreach ($users as $user) {
            $user->forceFill(['password' => $hash])->save();
        }

        $this->info("{$users->count()} demonstration accounts now use the password in PILOT_DEMO_PASSWORD.");

        return self::SUCCESS;
    }
}
