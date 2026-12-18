<?php

namespace App\Providers;

use App\Models\Organisation;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Services\CurrentOrganisation;
use App\Services\Jira\JiraFollowThrough;
use App\Services\Tasks\TaskAttention;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Events\Terminating;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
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
            ->action('Choose a new password', url(route('password.reset', ['token' => $token, 'email' => $user->getEmailForPasswordReset()], false)))
            ->line('This link expires in '.config('auth.passwords.'.config('auth.defaults.passwords').'.expire').' minutes. If you didn\'t ask for this, you can ignore this email and your password stays the same.'));

        VerifyEmail::toMailUsing(fn (object $user, string $url) => (new MailMessage)
            ->subject('Confirm your email for Pilot')
            ->line('Confirm this is your email address to finish setting up your Pilot account. Until you do, you can look around but not connect GitHub, Jira, GitLab, an AI key, hosting or logs.')
            ->action('Confirm my email', $url)
            ->line('This link expires in '.config('auth.verification.expire', 60).' minutes. If you didn\'t create a Pilot account, you can ignore this email.'));

        View::composer('components.layouts.app', function ($view) {
            $user = auth()->user();
            $current = app(CurrentOrganisation::class);
            $organisation = $user ? $current->for($user) : null;

            $view->with([
                'currentOrganisation' => $organisation,
                'organisations' => $user ? $current->available($user) : collect(),
                'sidebarProjects' => $sidebarProjects = $organisation?->projects()->orderBy('name')->get(['id', 'organisation_id', 'name']) ?? collect(),
                'currentProject' => $currentProject = request()->route('project'),
                ...$this->sidebarTasks($user, $sidebarProjects, $currentProject),
            ]);
        });
    }

    /**
     * The open tasks of the project being viewed, those that need this person first, and how many
     * need them in each project, so nothing waiting on them hides below the fold.
     *
     * @param  Collection<int, Project>  $projects
     * @return array{sidebarTasks: Collection<int, array<string, mixed>>, sidebarHeldTasks: Collection<int, array<string, mixed>>, sidebarMoreTasks: int, sidebarNeedsYou: array<int, int>}
     */
    private function sidebarTasks(?User $user, Collection $projects, mixed $currentProject): array
    {
        if (! $user || $projects->isEmpty()) {
            return ['sidebarTasks' => collect(), 'sidebarHeldTasks' => collect(), 'sidebarMoreTasks' => 0, 'sidebarNeedsYou' => []];
        }

        $tasks = Task::query()->pickedUp()->notArchived()
            ->whereIn('project_id', $projects->pluck('id'))
            ->whereNotIn('status', [...Task::FINISHED, Task::STATUS_COMMENT_POSTED])
            ->with('latestMessage:id,task_id,role,status')
            ->withSharedCount()
            ->latest('updated_at')
            ->limit(500)
            ->get(['id', 'project_id', 'title', 'source', 'external_id', 'status', 'mode', 'branch', 'pull_request_number', 'pull_request_reviews', 'checks_state', 'ticket_in_uat', 'ticket_assignee', 'ticket_assignee_user_id', 'updated_at'])
            ->each(fn (Task $task) => $task->setRelation('project', $projects->firstWhere('id', $task->project_id)));

        $items = app(TaskAttention::class)->forUser($user, $tasks);
        $current = $currentProject instanceof Project ? $items->filter(fn ($item) => $item['task']->project_id === $currentProject->id)->values() : collect();
        // Tickets someone else has in Jira fold into their own group, so they don't take the visible slots.
        [$held, $current] = $current->partition(fn ($item) => $item['state']['reason'] === 'someone_else');
        $current = $current->values();
        // Everything that needs this person stays visible, however many there are.
        $shown = max(8, $current->where('mine', true)->count());

        return [
            'sidebarTasks' => $current->take($shown),
            'sidebarHeldTasks' => $held->values(),
            'sidebarMoreTasks' => max(0, $current->count() - $shown),
            'sidebarNeedsYou' => $items->where('mine', true)->countBy(fn ($item) => $item['task']->project_id)->all(),
        ];
    }
}
