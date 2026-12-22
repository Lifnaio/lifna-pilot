<?php

namespace App\Notifications;

use App\Models\ProjectRepository;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells someone who can already see a repository that a teammate asked for access to it. It names
 * the repository and the person only: nothing about the task they were invited to.
 */
class TaskAccessRequestedNotification extends Notification
{
    public function __construct(
        public readonly User $person,
        public readonly ProjectRepository $repository,
        public readonly bool $administers,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $host = $this->repository->providerName();
        $who = $this->person->name.(! $this->repository->isGitLab() && $this->person->github_username ? " ({$this->person->github_username} on GitHub)" : '');

        return (new MailMessage)
            ->subject("{$this->person->name} asked for access to {$this->repository->full_name}")
            ->line("{$who} was invited to review a task in Lifna Pilot that works on **{$this->repository->full_name}**, but {$host} says they can't read that repository, so Pilot shows them nothing about the task.")
            ->line($this->administers
                ? "You administer the repository on {$host}. If they should see it, give them access there. Pilot follows {$host} and can't grant access itself."
                : "You invited them. A repository administrator on {$host} has to give them access; Pilot follows {$host} and can't grant it.")
            ->action('Open the repository', $this->repository->isGitLab() ? $this->repository->webUrl().'/-/project_members' : $this->repository->webUrl().'/settings/access')
            ->line("Pilot picks up the change within a few minutes of it being made on {$host}.");
    }
}
