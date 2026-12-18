<?php

namespace App\Console\Commands;

use App\Actions\Fortify\CreateNewUser;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

#[Signature('pilot:create-user {email} {--name= : Display name, defaults to the part of the email before @}')]
#[Description('Create a user and their personal organisation, for instances with public sign-up turned off')]
class CreateUserCommand extends Command
{
    public function handle(CreateNewUser $creator): int
    {
        $email = (string) $this->argument('email');
        $password = (string) $this->secret('Password (at least 12 characters)');

        try {
            $user = $creator->create([
                'name' => $this->option('name') ?: strstr($email, '@', true) ?: $email,
                'email' => $email,
                'password' => $password,
                'password_confirmation' => (string) $this->secret('Confirm password'),
            ]);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $messages) {
                foreach ($messages as $message) {
                    $this->error($message);
                }
            }

            return self::FAILURE;
        }

        // Someone with shell access vouched for this address.
        $user->forceFill(['email_verified_at' => now()])->save();

        $this->info("Created {$user->email}.");

        return self::SUCCESS;
    }
}
