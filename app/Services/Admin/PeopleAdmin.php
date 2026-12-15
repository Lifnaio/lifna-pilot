<?php

namespace App\Services\Admin;

use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * What a super admin may do to someone else's account. Each change is a platform audit event,
 * since an account belongs to no single team.
 */
class PeopleAdmin
{
    public function __construct(
        private readonly AuditLogger $audit) {}

    /** The admin never sees or sets the password: the person gets the usual reset email. */
    public function sendPasswordReset(User $admin, User $person): void
    {
        $status = Password::broker()->sendResetLink(['email' => $person->email]);

        if ($status !== Password::RESET_LINK_SENT) {
            throw ValidationException::withMessages(['person' => $status === Password::RESET_THROTTLED
                ? 'A reset link was sent moments ago. Please wait a minute before sending another.'
                : 'The reset link could not be sent.']);
        }

        $this->audit->recordPlatform($admin, 'platform.password_reset_sent', $person);
    }

    public function unlinkGitHub(User $admin, User $person): void
    {
        if (! $person->hasLinkedGitHub()) {
            return;
        }

        $login = $person->github_username;

        // Not GitHubAccountLinks::unlink(), which records the person as the one who unlinked it.
        $person->forceFill(['github_user_id' => null, 'github_username' => null, 'github_linked_at' => null])->save();
        $this->audit->recordPlatform($admin, 'platform.github_unlinked', $person, ['github_login' => $login]);
    }

    public function block(User $admin, User $person): void
    {
        if ($person->is($admin)) {
            throw ValidationException::withMessages(['person' => 'You can\'t block yourself.']);
        }

        // Another super admin's access is taken away on the server with pilot:super-admin first, so one admin can't lock out the rest.
        if ($person->isSuperAdmin()) {
            throw ValidationException::withMessages(['person' => 'Super admins can\'t be blocked. Revoke super admin first.']);
        }

        if ($person->isBlocked()) {
            return;
        }

        // A new remember token stops "keep me signed in" cookies; the middleware ends sessions on any other driver.
        $person->forceFill(['blocked_at' => now(), 'remember_token' => Str::random(60)])->save();

        if (config('session.driver') === 'database') {
            DB::table(config('session.table'))->where('user_id', $person->id)->delete();
        }

        $this->audit->recordPlatform($admin, 'platform.user_blocked', $person);
    }

    public function unblock(User $admin, User $person): void
    {
        if (! $person->isBlocked()) {
            return;
        }

        $person->forceFill(['blocked_at' => null])->save();
        $this->audit->recordPlatform($admin, 'platform.user_unblocked', $person);
    }
}
