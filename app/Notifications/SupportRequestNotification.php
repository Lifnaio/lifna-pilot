<?php

namespace App\Notifications;

use App\Models\SupportRequest;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class SupportRequestNotification extends Notification
{
    public function __construct(public readonly SupportRequest $request) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $request = $this->request;
        $sender = $request->user;

        $mail = (new MailMessage)
            ->subject("[Pilot support #{$request->id}] {$request->subject}")
            ->line("From {$sender?->name} ({$sender?->email}) in {$request->organisation->name}.")
            ->line('Topic: '.$request->topicLabel());

        // Mail lines collapse single line breaks, so keep the sender's paragraphs apart.
        foreach (preg_split('/\R\s*\R/', trim($request->body)) as $paragraph) {
            $mail->line($paragraph);
        }

        if ($request->page_url) {
            $mail->line('Sent from '.$request->page_url);
        }

        // Replying from the support inbox goes straight back to the person who asked.
        return $sender ? $mail->replyTo($sender->email, $sender->name) : $mail;
    }
}
