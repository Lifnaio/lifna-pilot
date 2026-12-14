<?php

namespace App\Providers;

use App\Models\Organisation;
use App\Models\Project;
use App\Models\Task;
use App\Services\CurrentOrganisation;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Cashier\Cashier;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // routes/web.php adds the webhook only when billing is on, and always checks Stripe's signature.
        Cashier::ignoreRoutes();
    }

    public function boot(): void
    {
        // Teams pay, not people. Stripe retries a failed payment for a while, so the team keeps its plan meanwhile.
        Cashier::useCustomerModel(Organisation::class);
        Cashier::calculateTaxes();
        Cashier::keepPastDueSubscriptionsActive();

        Password::defaults(fn () => Password::min(12)->max(255));

        ResetPassword::toMailUsing(fn (object $user, string $token) => (new MailMessage)
            ->subject('Reset your Pilot password')
            ->line('Someone asked to reset the password for your Pilot account. If it was you, choose a new password below.')
            ->action('Choose a new password', url(route('password.reset', ['token' => $token, 'email' => $user->getEmailForPasswordReset()], false)))
            ->line('This link expires in '.config('auth.passwords.'.config('auth.defaults.passwords').'.expire').' minutes. If you didn\'t ask for this, you can ignore this email and your password stays the same.'));

        View::composer('components.layouts.app', function ($view) {
            $user = auth()->user();
            $current = app(CurrentOrganisation::class);
            $organisation = $user ? $current->for($user) : null;

            $view->with([
                'currentOrganisation' => $organisation,
                'organisations' => $user ? $current->available($user) : collect(),
                'sidebarProjects' => $organisation?->projects()->orderBy('name')->get(['id', 'organisation_id', 'name']) ?? collect(),
                'currentProject' => $currentProject = request()->route('project'),
                'sidebarTasks' => $currentProject instanceof Project
                    ? $currentProject->tasks()->pickedUp()->whereNotIn('status', Task::FINISHED)->latest('updated_at')->limit(8)->get(['id', 'project_id', 'title', 'status', 'mode', 'branch', 'pull_request_number', 'checks_state'])
                    : collect(),
            ]);
        });
    }
}
