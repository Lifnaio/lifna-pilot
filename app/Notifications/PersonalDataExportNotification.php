<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PersonalDataExportNotification extends Notification
{
    /** @param array<string, mixed> $data */
    public function __construct(private readonly array $data) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your Pilot data')
            ->line('You asked for a copy of the personal data Pilot holds about you. It is attached as a JSON file.')
            ->line('It includes your account details, the teams you belong to, the tasks you started, your chat messages and notes, your support messages and a record of what you did in Pilot. Passwords and access tokens are never included.')
            ->line('If you didn\'t ask for this, please contact support.')
            ->attachData(
                json_encode($this->data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'pilot-data-'.now()->format('Y-m-d').'.json',
                ['mime' => 'application/json'],
            );
    }
}
