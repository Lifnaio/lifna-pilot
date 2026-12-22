<?php

namespace App\Actions\Fortify;

use App\Models\User;
use App\Services\Accounts\AccountAudit;
use App\Services\Demo\DemoMode;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Laravel\Fortify\Contracts\UpdatesUserProfileInformation;

class UpdateUserProfileInformation implements UpdatesUserProfileInformation
{
    public function __construct(private readonly AccountAudit $audit) {}

    /** @param array<string, mixed> $input */
    public function update(User $user, array $input): void
    {
        $input['email'] = Str::lower(trim((string) ($input['email'] ?? '')));
        $emailChanged = $input['email'] !== Str::lower($user->email);

        Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class)->ignore($user->id), ...DemoMode::emailRules()],
            // Anyone who can change the email can then reset the password, so a borrowed session must not be enough.
            'current_password' => $emailChanged ? ['required', 'string', 'current_password:web'] : ['nullable'],
        ], [
            'email.ends_with' => DemoMode::emailMessage(),
            'current_password.required' => 'Enter your current password to change your email address.',
            'current_password.current_password' => 'That password is not right.',
        ])->validateWithBag('updateProfileInformation');

        $user->fill(['name' => $input['name'], 'email' => $input['email']]);
        $changed = array_keys($user->getDirty());

        if ($changed === []) {
            return;
        }

        // A new address has to be confirmed again before it can be used to connect anything.
        if ($emailChanged) {
            $user->email_verified_at = null;
        }

        $user->save();

        if ($emailChanged && ! $user->hasVerifiedEmail()) {
            $user->sendEmailVerificationNotification();
        }

        $this->audit->record($user, 'account.profile_updated', ['fields' => $changed]);
    }
}
