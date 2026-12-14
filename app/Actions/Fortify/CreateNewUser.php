<?php

namespace App\Actions\Fortify;

use App\Models\User;
use App\Services\OrganisationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules;

    public function __construct(private readonly OrganisationService $organisations) {}

    /**
     * People who join through an invitation skip the personal workspace: they came to work in that team (A5).
     *
     * @param  array<string, string>  $input
     */
    public function create(array $input, bool $withPersonalWorkspace = true): User
    {
        Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class)],
            'password' => $this->passwordRules(),
        ])->validate();

        return DB::transaction(function () use ($input, $withPersonalWorkspace): User {
            $user = User::create([
                'name' => $input['name'],
                'email' => $input['email'],
                'password' => $input['password'],
            ]);

            if ($withPersonalWorkspace) {
                $this->organisations->create($user, $user->name, personal: true);
            }

            return $user;
        });
    }
}
