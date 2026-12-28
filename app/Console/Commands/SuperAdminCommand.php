<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('pilot:super-admin {email} {--revoke : Take super admin away instead of granting it}')]
#[Description('Grant or revoke super admin, which can see every team on this installation')]
class SuperAdminCommand extends Command
{
    public function handle(AuditLogger $audit): int
    {
        $user = User::where('email', (string) $this->argument('email'))->first();

        if (! $user) {
            $this->error('No user has that email address.');

            return self::FAILURE;
        }

        $revoke = (bool) $this->option('revoke');

        if ($revoke === ! $user->isSuperAdmin()) {
            $this->info($revoke ? "{$user->email} is not a super admin." : "{$user->email} is already a super admin.");

            return self::SUCCESS;
        }

        $user->forceFill(['super_admin_at' => $revoke ? null : now()])->save();
        $audit->recordPlatform(null, $revoke ? 'platform.super_admin_revoked' : 'platform.super_admin_granted', $user, ['via' => 'console']);

        $this->info($revoke ? "{$user->email} is no longer a super admin." : "{$user->email} is now a super admin.");

        if (! $revoke && ! $user->hasEnabledTwoFactorAuthentication()) {
            $this->line('They need to turn on two-factor authentication under Sign-in and security before the super admin area opens.');
        }

        return self::SUCCESS;
    }
}
