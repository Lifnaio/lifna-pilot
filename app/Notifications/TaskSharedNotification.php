<?php

namespace App\Notifications;

use App\Models\Task;
use App\Models\User;
use App\Services\Notifications\EmailLinks;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class TaskSharedNotification extends Notification
{
    public function __construct(
        public readonly Task $task,
        public readonly User $sharedBy,
        public readonly ?string $note = null,
        public readonly bool $added = true,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $by = $this->sharedBy->name;
        $title = $this->task->title;
        $mail = (new MailMessage)->subject($this->added ? "{$by} added you to \"{$title}\"" : "{$by} mentioned you on \"{$title}\"");

        $mail->line($this->added
            ? "{$by} added you to \"{$title}\" in {$this->task->project->name}, so you can chat with the agent and answer its questions on it."
            : "{$by} mentioned you on \"{$title}\" in {$this->task->project->name}.");

        if ($this->note !== null && $this->note !== '') {
            $mail->line("**{$by} wrote:**")->line('> '.str_replace("\n", "\n> ", e($this->note)));
        }

        return $mail
            ->line("Where it's at: {$this->task->statusLabel()}.")
            ->action('Open the task', EmailLinks::route('projects.tasks.show', [$this->task->project_id, $this->task]))
            ->line($this->added ? 'You can take yourself off the task from its page at any time.' : 'You\'re getting this because you were mentioned in a note on the task.');
    }
}
