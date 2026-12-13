<?php

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\User;
use App\Notifications\OrganisationInvitationNotification;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\AnonymousNotifiable;

function renderedMail(object $notification, object $notifiable): array
{
    $message = $notification->toMail($notifiable);

    return [(string) $message->render(), app(Markdown::class)->renderText($message->markdown, $message->data())->toHtml(), $message];
}

test('emails use the Pilot theme: logo, purple button, friendly greeting and footer', function () {
    $inviter = User::factory()->create(['name' => 'Chris']);
    $team = Organisation::factory()->create(['name' => 'Vintage Saga']);
    $team->members()->attach($inviter->id, ['role' => OrganisationRole::Owner]);
    $invitation = $team->invitations()->create([
        'email' => 'sam@example.com', 'role' => OrganisationRole::Admin, 'token_hash' => hash('sha256', 't'),
        'invited_by' => $inviter->id, 'expires_at' => now()->addDays(7),
    ]);

    [$html, $text] = renderedMail(new OrganisationInvitationNotification($invitation, 'secret-token'), new AnonymousNotifiable);

    expect($html)->toContain('images/pilot-icon-192.png')
        ->toContain('#6d28d9')
        ->toContain('Hi,')
        ->not->toContain('Hello!')
        ->toContain('Chris invited you to join Vintage Saga on Pilot as admin.')
        ->toContain('The Pilot team')
        ->toContain('part of the Lifna family')
        ->not->toContain('fonts.googleapis')
        ->and($text)->toContain('Hi,')->toContain('Accept invitation')->toContain('/invitations/secret-token')
        ->toContain('part of the Lifna family')->not->toContain('<table');
});

test('the password reset email is on brand and links to the reset form', function () {
    $user = User::factory()->create();

    [$html, , $message] = renderedMail(new ResetPassword('reset-token'), $user);

    expect($message->subject)->toBe('Reset your Pilot password')
        ->and($html)->toContain('Choose a new password')->toContain('reset-password/reset-token')->toContain('images/pilot-icon-192.png');
});
