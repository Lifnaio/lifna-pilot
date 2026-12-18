<?php

namespace App\Services\Admin;

use App\Models\User;
use App\Notifications\PersonalDataExportNotification;
use App\Services\Accounts\AccountEraser;
use App\Services\Accounts\PersonalDataExport;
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
        private readonly AuditLogger $audit,
        private readonly PersonalDataExport $export,
        private readonly AccountEraser $eraser,
    ) {}

    /** The file goes to the person's own inbox: it holds their task chats, which super admins never see (A18). */
    public function sendDataExport(User $admin, User $person): void
    {
        $this->assertNotErased($person);

        $person->notify(new PersonalDataExportNotification($this->export->build($person)));
        $this->audit->recordPlatform($admin, 'platform.data_export_sent', $person);
    }

    public function erase(User $admin, User $person, string $confirmation): void
    {
        $this->assertNotErased($person);

        if ($person->is($admin) || $person->isSuperAdmin()) {
            throw ValidationException::withMessages(['person' => $person->is($admin) ? 'You can\'t erase your own account here.' : 'Super admins can\'t be erased. Revoke super admin first.']);
        }

        // Erasing can't be undone, so the admin types the address rather than clicking through a dialog.
        if (! hash_equals(mb_strtolower($person->email), mb_strtolower(trim($confirmation)))) {
            throw ValidationException::withMessages(['confirm_email' => 'Type their email address exactly to confirm.']);
        }

        $this->eraser->erase($admin, $person);
    }

    private function assertNotErased(User $person): void
    {
        if ($person->isErased()) {
            throw ValidationException::withMessages(['person' => 'This account has already been erased.']);
        }
    }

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

    /**
     * For someone who lost both their phone and their recovery codes. They sign in with their password alone and
     * set it up again; a team that requires it sends them straight to Your account.
     */
    public function resetTwoFactor(User $admin, User $person): void
    {
        if ($person->two_factor_secret === null && $person->two_factor_confirmed_at === null) {
            return;
        }

        $person->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();
        $this->audit->recordPlatform($admin, 'platform.two_factor_reset', $person);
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
