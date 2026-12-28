<?php

namespace App\Notifications;

use App\Models\OrganisationInvitation;
use App\Services\Notifications\EmailLinks;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class OrganisationInvitationNotification extends Notification
{
    public function __construct(
        public readonly OrganisationInvitation $invitation,
        #[\SensitiveParameter] private readonly string $token,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function url(): string
    {
        return EmailLinks::route('invitations.show', $this->token);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $organisation = $this->invitation->organisation;
        $inviter = $this->invitation->inviter?->name ?? 'Someone';

        return (new MailMessage)
            ->subject("Join {$organisation->name} on Pilot")
            ->line("{$inviter} invited you to join {$organisation->name} on Pilot as ".mb_strtolower($this->invitation->role->label()).'.')
            ->action('Accept invitation', $this->url())
            ->line('This link expires '.$this->invitation->expires_at->toFormattedDayDateString().'. If you weren\'t expecting it, you can ignore this email.');
    }
}
