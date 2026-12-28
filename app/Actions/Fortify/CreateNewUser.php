<?php

namespace App\Actions\Fortify;

use App\Models\User;
use App\Services\Demo\DemoMode;
use App\Services\Legal\Terms;
use App\Services\OrganisationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules;

    public function __construct(
        private readonly OrganisationService $organisations,
        private readonly Terms $terms,
    ) {}

    /**
     * People who join through an invitation get no workspace of their own: they came to work in that team (A5).
     * Everyone else chooses a personal workspace or a team they will own.
     *
     * @param  array<string, string>  $input
     */
    public function create(array $input, bool $withWorkspace = true): User
    {
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class), ...DemoMode::emailRules()],
            'password' => $this->passwordRules(),
            'account_type' => ['sometimes', Rule::in(['personal', 'team'])],
            'terms_version' => ['nullable', 'string', 'max:20'],
            'team_name' => ['exclude_unless:account_type,team', 'required', 'string', 'max:100'],
        ], [
            'name.required' => 'Enter your name.',
            'email.required' => 'Enter your email address.',
            'email.ends_with' => DemoMode::emailMessage(),
            'password.required' => 'Choose a password.',
            'team_name.required' => "Enter your team's name.",
        ])->validate();

        return DB::transaction(function () use ($data, $withWorkspace): User {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => $data['password'],
            ]);

            if ($withWorkspace && ($data['account_type'] ?? 'personal') === 'team') {
                $this->organisations->create($user, trim($data['team_name']));
            } elseif ($withWorkspace) {
                $this->organisations->create($user, $user->name, personal: true);
            }

            // Someone joining through an invitation has no team to audit it in yet, so InvitationService records theirs.
            if ($withWorkspace) {
                $this->terms->accept($user, $data['terms_version'] ?? null, 'sign_up');
            }

            return $user;
        });
    }
}
