<?php

namespace App\Providers;

use App\Models\Organisation;
use App\Models\Task;
use App\Models\User;
use App\Services\Billing\Billing;
use App\Services\CurrentOrganisation;
use App\Services\Jira\JiraFollowThrough;
use App\Services\Notifications\EmailLinks;
use App\Services\Search\RecentTasks;
use App\Services\Tasks\TaskWorkspace;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Events\Terminating;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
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

        // Scoped, so whether this request or command is finishing never carries over to the next one.
        $this->app->scoped(JiraFollowThrough::class);
    }

    public function boot(): void
    {
        Event::listen(Terminating::class, fn () => $this->app->make(JiraFollowThrough::class)->finishing());

        // Teams pay, not people. Stripe retries a failed payment for a while, so the team keeps its plan meanwhile.
        Cashier::useCustomerModel(Organisation::class);
        Cashier::calculateTaxes();
        Cashier::keepPastDueSubscriptionsActive();

        Password::defaults(fn () => Password::min(12)->max(255));

        ResetPassword::toMailUsing(fn (object $user, string $token) => (new MailMessage)
            ->subject('Reset your Pilot password')
            ->line('Someone asked to reset the password for your Pilot account. If it was you, choose a new password below.')
            ->action('Choose a new password', EmailLinks::route('password.reset', ['token' => $token, 'email' => $user->getEmailForPasswordReset()]))
            ->line('This link expires in '.config('auth.passwords.'.config('auth.defaults.passwords').'.expire').' minutes. If you didn\'t ask for this, you can ignore this email and your password stays the same.'));

        VerifyEmail::createUrlUsing(fn (User $user) => EmailLinks::build(fn () => URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes((int) config('auth.verification.expire', 60)),
            ['id' => $user->getKey(), 'hash' => sha1($user->getEmailForVerification())],
        )));

        VerifyEmail::toMailUsing(fn (object $user, string $url) => (new MailMessage)
            ->subject('Confirm your email for Pilot')
            ->line('Confirm this is your email address to finish setting up your Pilot account. Until you do, you can look around but not connect GitHub, Jira, GitLab, an AI key, hosting or logs.')
            ->action('Confirm my email', $url)
            ->line('This link expires in '.config('auth.verification.expire', 60).' minutes. If you didn\'t create a Pilot account, you can ignore this email.'));

        View::composer('components.layouts.app', function ($view) {
            $user = auth()->user();
            $current = app(CurrentOrganisation::class);
            $organisation = $user ? $current->for($user) : null;
            $workspace = app(TaskWorkspace::class);
            $scope = $workspace->scope(request());
            $repositories = $user && $organisation ? $workspace->repositories($organisation) : collect();
            $repository = $workspace->repository(request(), $repositories);

            $view->with([
                'currentOrganisation' => $organisation,
                // Only owners can choose, so nobody else is asked to.
                'choosePlan' => $organisation && $user->can('manageBilling', $organisation) && app(Billing::class)->needsPlanChoice($organisation),
                'startTrial' => $organisation && $user->can('manageBilling', $organisation) && app(Billing::class)->canStartTrial($organisation),
                'onTrial' => $organisation && app(Billing::class)->onTrial($organisation),
                'organisations' => $user ? $current->available($user) : collect(),
                'taskScope' => $scope,
                'sidebarRepositories' => $repositories,
                'sidebarRepository' => $repository,
                // Every ticket the team can pick up is listed from its first project, as the repository defaults are.
                'ticketsProject' => $repositories->isNotEmpty() && $organisation->roleOf($user)?->canCreateTasks() ? $organisation->projects()->orderBy('id')->first() : null,
                // The task list is the sidebar: what this person is working on, whatever repository it is in.
                'sidebar' => $user && $organisation ? $workspace->sidebar($user, $organisation, $scope, $repository?->id) : ['groups' => [], 'more' => 0, 'needsYou' => 0, 'waiting' => collect()],
                'recentTasks' => $user && $organisation ? app(RecentTasks::class)->for(request(), $user, $organisation) : collect(),
                'needsYouElsewhere' => $user ? $workspace->waitingElsewhere($user, $organisation) : collect(),
            ]);
        });
    }
}
