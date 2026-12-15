<?php

namespace App\Services\Support;

use App\Models\Organisation;
use App\Models\SupportRequest;
use App\Models\User;
use App\Notifications\SupportRequestNotification;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

class SupportRequestService
{
    public function __construct(private readonly AuditLogger $audit) {}

    public static function isAvailable(): bool
    {
        return filled(config('pilot.support.email'));
    }

    /** Who answers support, such as "Lifna" on Lifna-managed Pilot. Null on a self-hosted install that hasn't named its operator. */
    public static function operator(): ?string
    {
        return config('pilot.privacy.operator') ?: null;
    }

    /** @param  array{topic: string, subject: string, body: string, page_url?: ?string}  $data */
    public function send(Organisation $organisation, User $user, array $data): SupportRequest
    {
        $request = SupportRequest::create([
            'organisation_id' => $organisation->id,
            'user_id' => $user->id,
            'topic' => $data['topic'],
            'subject' => $data['subject'],
            'body' => $data['body'],
            'page_url' => $data['page_url'] ?? null,
        ]);

        $this->audit->record($organisation, $user, 'support.requested', $request, ['topic' => $request->topic]);

        try {
            Notification::route('mail', config('pilot.support.email'))->notify(new SupportRequestNotification($request));
            $request->update(['emailed_at' => now()]);
        } catch (Throwable $e) {
            // The message is saved either way, so nothing the person wrote is lost while mail is broken.
            Log::error('Support request email could not be sent', [
                'support_request_id' => $request->id,
                'mailer' => config('mail.default'),
                'error' => $e::class.': '.$e->getMessage(),
            ]);
        }

        return $request;
    }
}
