<?php

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\User;
use App\Notifications\OrganisationInvitationNotification;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    // As on Laravel Cloud, where the framework trusts the proxy in front and so believes its forwarded headers.
    config(['trustedproxy.proxies' => '*']);
    Notification::fake();
});

const FORGED_HOST = ['X-Forwarded-Host' => 'evil.example'];

test('a forged host never reaches the link in a password reset email', function () {
    $user = User::factory()->create();

    $this->post('/forgot-password', ['email' => $user->email], FORGED_HOST);

    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user) {
        expect($notification->toMail($user)->actionUrl)->toStartWith(config('app.url').'/reset-password/');

        return true;
    });
});

test('a forged host never reaches the link in a confirmation email, and the real link still works', function () {
    $user = User::factory()->unverified()->create();
    $link = null;

    $this->actingAs($user)->post(route('verification.send'), [], FORGED_HOST);

    Notification::assertSentTo($user, VerifyEmail::class, function (VerifyEmail $notification) use ($user, &$link) {
        $link = $notification->toMail($user)->actionUrl;

        return true;
    });
    expect($link)->toStartWith(config('app.url').'/');

    $this->get($link)->assertRedirect(route('settings.account'));
    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
});

test('a forged host never reaches the link in an invitation', function () {
    $owner = User::factory()->create();
    Organisation::factory()->create()->members()->attach($owner->id, ['role' => OrganisationRole::Owner]);

    $this->actingAs($owner)->post('/settings/invitations', ['email' => 'new@example.com', 'role' => 'developer'], FORGED_HOST);

    Notification::assertSentOnDemand(OrganisationInvitationNotification::class,
        fn (OrganisationInvitationNotification $notification) => str_starts_with($notification->url(), config('app.url').'/invitations/'));
});
