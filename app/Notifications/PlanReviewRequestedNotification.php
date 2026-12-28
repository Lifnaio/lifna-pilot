<?php

namespace App\Notifications;

use App\Models\TaskPlan;
use App\Models\User;
use App\Services\Notifications\EmailLinks;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PlanReviewRequestedNotification extends Notification
{
    public function __construct(public readonly TaskPlan $plan, public readonly User $askedBy) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $task = $this->plan->task;

        return (new MailMessage)
            ->subject("{$this->askedBy->name} asked you to review a plan: \"{$task->title}\"")
            ->line("{$this->askedBy->name} asked you to review plan v{$this->plan->version} for \"{$task->title}\".")
            ->line('You can approve it or ask for changes. It is also under Needs you in Pilot.')
            ->action('Review the plan', EmailLinks::route('projects.tasks.show', [$task->project_id, $task]).'#plan-v'.$this->plan->version);
    }
}
