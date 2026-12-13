<?php

namespace App\Actions\Fortify;

use App\Models\User;
use App\Services\Accounts\AccountAudit;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\UpdatesUserPasswords;

class UpdateUserPassword implements UpdatesUserPasswords
{
    use PasswordValidationRules;

    public function __construct(private readonly AccountAudit $audit) {}

    /** @param array<string, string> $input */
    public function update(User $user, array $input): void
    {
        Validator::make($input, [
            'current_password' => ['required', 'string', 'current_password:web'],
            'password' => $this->passwordRules(),
        ], [
            'current_password.current_password' => 'That password is not right.',
        ])->validateWithBag('updatePassword');

        $user->forceFill(['password' => $input['password']])->save();

        $this->audit->record($user, 'account.password_changed');
    }
}
