<?php

namespace App\Notifications;

use App\Models\Task;
use App\Models\User;
use App\Services\Notifications\EmailLinks;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class TestingRequestedNotification extends Notification
{
    public function __construct(public readonly Task $task, public readonly User $askedBy) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("{$this->askedBy->name} asked you to test \"{$this->task->title}\"")
            ->line("{$this->askedBy->name} asked you to test \"{$this->task->title}\".")
            ->line('The task says where to test it. Record a pass or a fail in Pilot. A fail needs a short note, and goes back to Pilot to fix. It is also under Needs you in Pilot.')
            ->action('Open the test', EmailLinks::route('projects.tasks.show', [$this->task->project_id, $this->task]).'#testing');
    }
}
