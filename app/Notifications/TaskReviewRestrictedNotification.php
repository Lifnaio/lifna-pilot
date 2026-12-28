<?php

namespace App\Notifications;

use App\Models\Task;
use App\Models\User;
use App\Services\Notifications\EmailLinks;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent in place of the usual "added you to a task" email when the person can't see every
 * repository the task works on. It says who invited them and nothing else about the task (A49).
 */
class TaskReviewRestrictedNotification extends Notification
{
    public function __construct(public readonly Task $task, public readonly User $invitedBy) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("{$this->invitedBy->name} invited you to a task you can't open yet")
            ->line("{$this->invitedBy->name} invited you to a task in Lifna Pilot. It works on a repository GitHub says you can't read, so Pilot can't show you the task yet.")
            ->action('Request access', EmailLinks::route('projects.tasks.show', [$this->task->project_id, $this->task]))
            ->line('Pilot follows GitHub\'s and GitLab\'s permissions. Once a repository administrator gives you access there, the task opens as usual.');
    }
}
