<?php

namespace App\Notifications;

use App\Models\Task;
use App\Services\Notifications\EmailLinks;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class TaskNeedsYouNotification extends Notification
{
    public function __construct(public readonly Task $task, public readonly string $reason) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function url(): string
    {
        return EmailLinks::route('projects.tasks.show', [$this->task->project_id, $this->task]);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("{$this->reason}: {$this->task->title}")
            ->line("**{$this->reason}** on \"{$this->task->title}\" in {$this->task->project->name}.")
            ->line('Pilot is waiting for you before it carries on.')
            ->action('Open the task', $this->url())
            ->line('You get these emails for tasks you picked up or were added to. You can choose which emails you get in your [settings]('.EmailLinks::route('settings.account').').');
    }
}
