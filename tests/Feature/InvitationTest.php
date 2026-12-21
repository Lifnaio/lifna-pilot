<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\User;
use App\Notifications\OrganisationInvitationNotification;
use App\Services\InvitationService;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

function inviteLink(string $email): string
{
    $url = null;
    Notification::assertSentTo(new AnonymousNotifiable, OrganisationInvitationNotification::class,
        function (OrganisationInvitationNotification $n, array $channels, AnonymousNotifiable $to) use ($email, &$url) {
            if ($to->routes['mail'] !== $email) {
                return false;
            }
            $url = $n->url();

            return true;
        });

    return parse_url($url, PHP_URL_PATH);
}

function teamOwnedBy(?User $owner = null, OrganisationRole $role = OrganisationRole::Owner): array
{
    $owner ??= User::factory()->create();
    $team = Organisation::factory()->create();
    $team->members()->attach($owner->id, ['role' => $role]);

    return [$team, $owner];
}

beforeEach(fn () => Notification::fake());

test('an admin can invite someone by email; the token is stored only as a hash', function () {
    [$team, $admin] = teamOwnedBy(role: OrganisationRole::Admin);

    $this->actingAs($admin)->post('/settings/invitations', ['email' => 'New.Person@Example.com', 'role' => 'developer'])
        ->assertRedirect()
        ->assertSessionHas('status');

    $invitation = OrganisationInvitation::sole();
    $link = inviteLink('new.person@example.com');
    $token = basename($link);

    expect($invitation->email)->toBe('new.person@example.com')
        ->and($invitation->role)->toBe(OrganisationRole::Developer)
        ->and($invitation->token_hash)->toBe(hash('sha256', $token))
        ->and($invitation->token_hash)->not->toContain($token)
        ->and($invitation->expires_at->isFuture())->toBeTrue()
        ->and($team->auditEvents()->where('action', 'member.invited')->exists())->toBeTrue();

    $this->get('/settings/members')->assertSee('new.person@example.com');
});

test('only owners and admins can invite, and only owners can invite owners', function () {
    [$team, $owner] = teamOwnedBy();
    $admin = User::factory()->create();
    $dev = User::factory()->create();
    $team->members()->attach($admin->id, ['role' => OrganisationRole::Admin]);
    $team->members()->attach($dev->id, ['role' => OrganisationRole::Developer]);

    $this->actingAs($dev)->post('/settings/invitations', ['email' => 'a@example.com', 'role' => 'viewer'])->assertForbidden();
    $this->actingAs($admin)->post('/settings/invitations', ['email' => 'b@example.com', 'role' => 'owner'])->assertForbidden();
    $this->actingAs($owner)->post('/settings/invitations', ['email' => 'c@example.com', 'role' => 'owner'])->assertRedirect();

    expect(OrganisationInvitation::pluck('email')->all())->toBe(['c@example.com']);
});

test('existing members and personal workspaces cannot be invited into', function () {
    [$team, $owner] = teamOwnedBy();

    $this->actingAs($owner)->post('/settings/invitations', ['email' => strtoupper($owner->email), 'role' => 'viewer'])
        ->assertSessionHasErrors(['email' => 'That person is already a member.']);

    $personal = Organisation::factory()->create(['personal' => true]);
    $personal->members()->attach($owner->id, ['role' => OrganisationRole::Owner]);

    expect(fn () => app(InvitationService::class)->invite($personal, $owner, 'x@example.com', OrganisationRole::Viewer))
        ->toThrow(InvalidArgumentException::class, 'Personal workspaces');
});

test('inviting the same address again replaces the old link', function () {
    [$team, $owner] = teamOwnedBy();
    $service = app(InvitationService::class);

    $service->invite($team, $owner, 'p@example.com', OrganisationRole::Admin);
    $service->invite($team, $owner, 'p@example.com', OrganisationRole::Viewer);

    expect(OrganisationInvitation::sole()->role)->toBe(OrganisationRole::Viewer);
});

test('an existing user with the invited email can accept and is switched into the team', function () {
    [$team, $owner] = teamOwnedBy();
    $invitee = User::factory()->create(['email' => 'sam@example.com']);
    app(InvitationService::class)->invite($team, $owner, 'sam@example.com', OrganisationRole::Reviewer);
    $link = inviteLink('sam@example.com');

    $this->actingAs($invitee)->get($link)->assertOk()->assertSee('Accept and join');
    $this->post($link.'/accept')->assertRedirect(route('dashboard'));

    expect($team->roleOf($invitee))->toBe(OrganisationRole::Reviewer)
        ->and(OrganisationInvitation::sole()->accepted_at)->not->toBeNull()
        ->and(AuditEvent::where('action', 'member.joined')->where('actor_id', $invitee->id)->exists())->toBeTrue();

    $this->get('/settings/members')->assertSee($team->name);
});

test('a signed-out user with an account is sent to sign in and brought back', function () {
    [$team, $owner] = teamOwnedBy();
    User::factory()->create(['email' => 'sam@example.com']);
    app(InvitationService::class)->invite($team, $owner, 'sam@example.com', OrganisationRole::Developer);
    $link = inviteLink('sam@example.com');

    $this->get($link)->assertOk()->assertSee('Sign in to accept')->assertDontSee('Create account and join');

    expect(session('url.intended'))->toEndWith($link);
});

test('an invitation cannot be accepted by someone signed in with another email', function () {
    [$team, $owner] = teamOwnedBy();
    $other = User::factory()->create(['email' => 'other@example.com']);
    app(InvitationService::class)->invite($team, $owner, 'sam@example.com', OrganisationRole::Admin);
    $link = inviteLink('sam@example.com');

    $this->actingAs($other)->get($link)->assertOk()->assertSee('This invitation is for someone else')->assertSee('It was sent to sam@example.com');
    $this->post($link.'/accept')->assertForbidden();

    expect($team->roleOf($other))->toBeNull();
});

// The register route is gated by Fortify's features at boot; this route doesn't depend on it.
test('a new person can create an account from the invitation, with the invited email', function () {
    [$team, $owner] = teamOwnedBy();
    app(InvitationService::class)->invite($team, $owner, 'new@example.com', OrganisationRole::Developer);
    $link = inviteLink('new@example.com');

    $this->get($link)->assertOk()->assertSee('Create account and join');

    $this->post($link.'/register', [
        'name' => 'New Person',
        'email' => 'attacker@example.com',
        'password' => 'a-long-enough-password',
        'password_confirmation' => 'a-long-enough-password',
    ])->assertRedirect(route('dashboard'));

    $user = User::where('email', 'new@example.com')->sole();
    expect(User::where('email', 'attacker@example.com')->exists())->toBeFalse()
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($team->roleOf($user))->toBe(OrganisationRole::Developer)
        ->and($user->organisations()->sole()->is($team))->toBeTrue();
    $this->assertAuthenticatedAs($user);
});

test('someone who joined through an invitation gets no personal workspace and lands in the team next time they sign in', function () {
    [$team, $owner] = teamOwnedBy();
    $team->update(['name' => 'Vintage Saga']);
    app(InvitationService::class)->invite($team, $owner, 'new@example.com', OrganisationRole::Developer);

    $this->post(inviteLink('new@example.com').'/register', [
        'name' => 'New Person',
        'password' => 'a-long-enough-password',
        'password_confirmation' => 'a-long-enough-password',
    ]);
    $user = User::where('email', 'new@example.com')->sole();

    expect(Organisation::where('personal', true)->whereHas('members', fn ($q) => $q->whereKey($user->id))->exists())->toBeFalse();

    $this->post('/logout');
    $this->flushSession();

    $this->actingAs($user)->get('/dashboard')
        ->assertOk()
        ->assertSee('Vintage Saga');
});

test('registering through an invitation is refused when the address already has an account', function () {
    [$team, $owner] = teamOwnedBy();
    User::factory()->create(['email' => 'sam@example.com']);
    app(InvitationService::class)->invite($team, $owner, 'sam@example.com', OrganisationRole::Admin);
    $link = inviteLink('sam@example.com');

    $this->post($link.'/register', ['name' => 'X', 'password' => 'a-long-enough-password', 'password_confirmation' => 'a-long-enough-password'])
        ->assertNotFound();
});

test('expired, revoked, used and made-up links do not work', function () {
    [$team, $owner] = teamOwnedBy();
    $service = app(InvitationService::class);
    $invitee = User::factory()->create(['email' => 'sam@example.com']);

    $service->invite($team, $owner, 'sam@example.com', OrganisationRole::Developer);
    $link = inviteLink('sam@example.com');

    $this->travel(InvitationService::EXPIRES_IN_DAYS + 1)->days();
    $this->actingAs($invitee)->get($link)->assertNotFound();
    $this->travelBack();

    $this->actingAs($invitee)->post($link.'/accept')->assertRedirect();
    $this->post($link.'/accept')->assertNotFound();

    // A made-up link gets the same page as an expired one, so nobody can probe for real invitations.
    $this->get('/invitations/'.str_repeat('a', 64))->assertNotFound()->assertSee("This invitation link doesn't work")->assertSee('data-invitation-invalid', false);

    Notification::fake();
    $invitation = $service->invite($team, $owner, 'riley@example.com', OrganisationRole::Viewer);
    $revokedLink = inviteLink('riley@example.com');
    $service->revoke($invitation, $owner);
    $this->get($revokedLink)->assertNotFound();
});

test('resending sends a new link and the old one stops working', function () {
    [$team, $owner] = teamOwnedBy();
    $invitation = app(InvitationService::class)->invite($team, $owner, 'sam@example.com', OrganisationRole::Developer);
    $oldLink = inviteLink('sam@example.com');

    Notification::fake();
    $this->actingAs($owner)->post(route('member-invitations.resend', $invitation))->assertRedirect();
    $newLink = inviteLink('sam@example.com');

    expect($newLink)->not->toBe($oldLink);
    auth()->logout();
    $this->get($oldLink)->assertNotFound();
    $this->get($newLink)->assertOk();
});

test('a team cannot resend or revoke another team\'s invitations', function () {
    [$team, $owner] = teamOwnedBy();
    [$otherTeam, $otherOwner] = teamOwnedBy();
    $invitation = app(InvitationService::class)->invite($otherTeam, $otherOwner, 'sam@example.com', OrganisationRole::Developer);

    $this->actingAs($owner)->post(route('member-invitations.resend', $invitation))->assertNotFound();
    $this->actingAs($owner)->delete(route('member-invitations.destroy', $invitation))->assertNotFound();

    expect(OrganisationInvitation::whereKey($invitation->id)->exists())->toBeTrue();
});

test('the members page never shows another team\'s pending invitations', function () {
    [$team, $owner] = teamOwnedBy();
    [$otherTeam, $otherOwner] = teamOwnedBy();
    app(InvitationService::class)->invite($otherTeam, $otherOwner, 'secret@example.com', OrganisationRole::Developer);

    $this->actingAs($owner)->get('/settings/members')->assertDontSee('secret@example.com');
});

test('the invitation email names the team and the role', function () {
    [$team, $owner] = teamOwnedBy();
    $invitation = app(InvitationService::class)->invite($team, $owner, 'sam@example.com', OrganisationRole::Reviewer);

    $mail = (new OrganisationInvitationNotification($invitation, 'token'))->toMail(new AnonymousNotifiable);

    expect($mail->subject)->toBe("Join {$team->name} on Pilot")
        ->and(implode(' ', $mail->introLines))->toContain('as reviewer')
        ->and($mail->actionUrl)->toEndWith('/invitations/token');
});

test('a mail failure keeps the invitation and shows a clear error instead of a server error', function () {
    [$team, $owner] = teamOwnedBy();
    $invitation = app(InvitationService::class)->invite($team, $owner, 'sam@example.com', OrganisationRole::Developer);
    $this->mock(Dispatcher::class)->shouldReceive('send')->andThrow(new RuntimeException('Request to Resend API failed'));
    Log::spy();

    $this->actingAs($owner)->from(route('members.index'))->post(route('member-invitations.resend', $invitation))
        ->assertRedirect(route('members.index'))
        ->assertSessionHas('error', fn ($m) => str_contains($m, 'email could not be sent'));

    $this->actingAs($owner)->from(route('members.index'))->post(route('member-invitations.store'), ['email' => 'kim@example.com', 'role' => 'developer'])
        ->assertRedirect(route('members.index'))
        ->assertSessionHas('error');

    expect(OrganisationInvitation::where('email', 'kim@example.com')->exists())->toBeTrue();
    Log::shouldHaveReceived('error')->withArgs(fn ($msg, $ctx) => $ctx['invitation_id'] === $invitation->id && ! array_key_exists('token', $ctx));
    $this->actingAs($owner)->withSession(['error' => 'The email could not be sent.'])->get(route('members.index'))->assertSee('The email could not be sent.');
});
