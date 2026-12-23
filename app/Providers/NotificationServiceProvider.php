<?php

namespace App\Providers;

use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskRepository;
use App\Models\User;
use App\Services\Notifications\PushDevices;
use App\Services\Notifications\PushSender;
use App\Services\Notifications\TaskPushes;
use GuzzleHttp\Client;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Events\PasswordUpdatedViaController;
use Psr\Http\Client\ClientInterface;

/** Connects push notifications to the changes and sign-ins they follow. The rules are in app/Services/Notifications. */
class NotificationServiceProvider extends ServiceProvider
{
    /** Saving only these changes nothing about who a task needs. */
    private const IGNORED = ['attention_key', 'attention_since', 'attention_emailed_key', 'ticket_checked_at', 'ticket_files', 'ticket_files_checked_at', 'jira_comments_since', 'jira_comments_read_at', 'jira_comment_author', 'jira_comment_user_id', 'jira_unreadable', 'updated_at'];

    public function register(): void
    {
        // One per request, command or job, because it collects what changed until the end.
        $this->app->scoped(TaskPushes::class);

        $this->app->when(PushSender::class)->needs(ClientInterface::class)
            ->give(fn () => new Client(['timeout' => 8, 'connect_timeout' => 3, 'allow_redirects' => false]));
    }

    public function boot(): void
    {
        Task::saved(function (Task $task) {
            if ($task->wasRecentlyCreated || array_diff(array_keys($task->getChanges()), self::IGNORED) !== []) {
                $this->app->make(TaskPushes::class)->noticed($task->id);
            }
        });
        TaskMessage::saved(fn (TaskMessage $message) => $this->app->make(TaskPushes::class)->noticed($message->task_id));
        TaskRepository::saved(fn (TaskRepository $repository) => $this->app->make(TaskPushes::class)->noticed($repository->task_id));
        // A queue worker never finishes, so each job does.
        Event::listen(fn (JobProcessed $event) => $this->app->make(TaskPushes::class)->flush());

        Event::listen(function (Login $event) {
            if ($event->user instanceof User) {
                $this->app->make(PushDevices::class)->signedIn(request(), $event->user);
            }
        });
        Event::listen(function (Logout $event) {
            if ($event->user instanceof User) {
                $this->app->make(PushDevices::class)->signedOut(request(), $event->user);
            }
        });

        // A changed password signs every other browser out, so it ends their notifications too.
        Event::listen(function (PasswordUpdatedViaController $event) {
            $devices = $this->app->make(PushDevices::class);
            $devices->removeOthers($event->user, $devices->current(request(), $event->user));
        });
        Event::listen(function (PasswordReset $event) {
            if ($event->user instanceof User) {
                $this->app->make(PushDevices::class)->removeOthers($event->user);
            }
        });
        User::updated(function (User $user) {
            if ($user->wasChanged('blocked_at') && $user->isBlocked()) {
                $this->app->make(PushDevices::class)->removeOthers($user);
            }
        });
    }
}
