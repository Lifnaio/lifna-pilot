<?php

namespace App\Notifications;

use App\Models\Task;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class TaskSharedNotification extends Notification
{
    public function __construct(public readonly Task $task, public readonly User $sharedBy) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("{$this->sharedBy->name} added you to \"{$this->task->title}\"")
            ->line("{$this->sharedBy->name} added you to \"{$this->task->title}\" in {$this->task->project->name}, so you can chat with the agent and answer its questions on it.")
            ->action('Open the task', route('projects.tasks.show', [$this->task->project_id, $this->task]))
            ->line('You can take yourself off the task from its page at any time.');
    }
}
