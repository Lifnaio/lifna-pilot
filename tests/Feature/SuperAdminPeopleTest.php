<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

function peopleAdmin(): User
{
    $admin = User::factory()->create(['name' => 'Chris']);
    $admin->forceFill(['super_admin_at' => now(), 'two_factor_secret' => 'set', 'two_factor_confirmed_at' => now()])->save();

    return $admin;
}

function peoplePerson(array $attributes = []): User
{
    $person = User::factory()->create(['name' => 'Sam Patel', 'email' => 'sam@example.com', ...$attributes]);
    Organisation::factory()->create(['name' => 'Acme Agency'])->members()->attach($person->id, ['role' => OrganisationRole::Developer]);

    return $person;
}

function asPeopleAdmin($test, ?User $admin = null)
{
    return $test->actingAs($admin ?? peopleAdmin())->withSession(['auth.password_confirmed_at' => time()]);
}

test('only super admins reach a person\'s page or its actions, and others get a 404', function () {
    $person = peoplePerson();
    $other = peoplePerson(['email' => 'other@example.com']);

    $this->actingAs($other)->get(route('admin.users.show', $person))->assertNotFound();
    $this->actingAs($other)->post(route('admin.users.block', $person))->assertNotFound();
    $this->actingAs($other)->post(route('admin.users.password-reset', $person))->assertNotFound();

    expect($person->fresh()->isBlocked())->toBeFalse();
});

test('a person\'s actions need the password confirmed', function () {
    $person = peoplePerson();

    $this->actingAs(peopleAdmin())->post(route('admin.users.block', $person))->assertRedirect(route('password.confirm'));

    expect($person->fresh()->isBlocked())->toBeFalse();
});

test('the People list links to each person and marks blocked accounts', function () {
    $person = peoplePerson();
    $person->forceFill(['blocked_at' => now()])->save();

    asPeopleAdmin($this)->get(route('admin.users'))
        ->assertOk()
        ->assertSee(route('admin.users.show', $person))
        ->assertSee('Blocked');
});

test('a person\'s page shows their teams and roles', function () {
    $person = peoplePerson();

    asPeopleAdmin($this)->get(route('admin.users.show', $person))
        ->assertOk()
        ->assertSee('Sam Patel')
        ->assertSee('Acme Agency')
        ->assertSee('Developer')
        ->assertSee('Send reset link');
});

test('a super admin can email a password reset link, and it is audited', function () {
    Notification::fake();
    $person = peoplePerson();
    $admin = peopleAdmin();

    asPeopleAdmin($this, $admin)->post(route('admin.users.password-reset', $person))
        ->assertRedirect(route('admin.users.show', $person))
        ->assertSessionHas('status', 'Sent a password reset link to sam@example.com.');

    Notification::assertSentTo($person, ResetPassword::class);
    $event = AuditEvent::where('action', 'platform.password_reset_sent')->sole();
    expect($event->organisation_id)->toBeNull()
        ->and($event->actor_id)->toBe($admin->id)
        ->and($event->subject->is($person))->toBeTrue();
});

test('a second reset link straight away is refused and not audited again', function () {
    Notification::fake();
    $person = peoplePerson();
    $admin = peopleAdmin();

    asPeopleAdmin($this, $admin)->post(route('admin.users.password-reset', $person));
    asPeopleAdmin($this, $admin)->post(route('admin.users.password-reset', $person))->assertSessionHasErrors('person');

    expect(AuditEvent::where('action', 'platform.password_reset_sent')->count())->toBe(1);
});

test('a super admin can unlink someone\'s GitHub account, and it is audited as the admin', function () {
    $person = peoplePerson();
    $person->forceFill(['github_user_id' => 777, 'github_username' => 'sam-gh', 'github_linked_at' => now()])->save();
    $admin = peopleAdmin();

    asPeopleAdmin($this, $admin)->get(route('admin.users.show', $person))->assertSee('Linked to sam-gh');
    asPeopleAdmin($this, $admin)->delete(route('admin.users.github.destroy', $person))->assertRedirect(route('admin.users.show', $person));

    expect($person->fresh()->hasLinkedGitHub())->toBeFalse();
    $event = AuditEvent::where('action', 'platform.github_unlinked')->sole();
    expect($event->actor_id)->toBe($admin->id)
        ->and($event->metadata)->toBe(['github_login' => 'sam-gh'])
        ->and(AuditEvent::where('action', 'account.github_unlinked')->count())->toBe(0);
});

test('blocking signs the person out everywhere, and unblocking lets them back', function () {
    config()->set('session.driver', 'database');
    $person = peoplePerson();
    $person->forceFill(['remember_token' => 'old-token'])->save();
    DB::table('sessions')->insert(['id' => 'their-session', 'user_id' => $person->id, 'payload' => '', 'last_activity' => time()]);
    $admin = peopleAdmin();

    asPeopleAdmin($this, $admin)->post(route('admin.users.block', $person))
        ->assertRedirect(route('admin.users.show', $person))
        ->assertSessionHas('status');

    $person->refresh();
    expect($person->isBlocked())->toBeTrue()
        ->and($person->remember_token)->not->toBe('old-token')
        ->and(DB::table('sessions')->where('user_id', $person->id)->exists())->toBeFalse()
        ->and(AuditEvent::where('action', 'platform.user_blocked')->where('actor_id', $admin->id)->count())->toBe(1);

    asPeopleAdmin($this, $admin)->delete(route('admin.users.unblock', $person))->assertRedirect(route('admin.users.show', $person));

    expect($person->fresh()->isBlocked())->toBeFalse()
        ->and(AuditEvent::where('action', 'platform.user_unblocked')->count())->toBe(1);
});

test('a super admin can\'t block themselves or another super admin', function () {
    $admin = peopleAdmin();
    $otherAdmin = peopleAdmin();

    asPeopleAdmin($this, $admin)->post(route('admin.users.block', $admin))->assertSessionHasErrors('person');
    asPeopleAdmin($this, $admin)->post(route('admin.users.block', $otherAdmin))->assertSessionHasErrors('person');

    expect($admin->fresh()->isBlocked())->toBeFalse()
        ->and($otherAdmin->fresh()->isBlocked())->toBeFalse()
        ->and(AuditEvent::where('action', 'platform.user_blocked')->count())->toBe(0);
});

test('a blocked person can\'t sign in with the right password, and a wrong password says nothing about the block', function () {
    $person = peoplePerson(['password' => 'correct-horse']);
    $person->forceFill(['blocked_at' => now()])->save();

    $this->post('/login', ['email' => 'sam@example.com', 'password' => 'correct-horse'])
        ->assertSessionHasErrors(['email' => 'This account has been blocked. Please contact support if you think this is a mistake.']);
    $this->assertGuest();

    $this->post('/login', ['email' => 'sam@example.com', 'password' => 'wrong'])->assertSessionHasErrors('email');
    expect(session('errors')->first('email'))->not->toContain('blocked');
});

test('a person who is not blocked still signs in with a password', function () {
    peoplePerson(['password' => 'correct-horse']);

    $this->post('/login', ['email' => 'sam@example.com', 'password' => 'correct-horse'])->assertRedirect('/dashboard');
    $this->assertAuthenticated();
});

test('a blocked person still signed in is signed out on their next request', function () {
    $person = peoplePerson();
    $this->actingAs($person)->get(route('dashboard'))->assertOk();

    $person->forceFill(['blocked_at' => now()])->save();

    $this->get(route('dashboard'))->assertRedirect(route('login'))->assertSessionHasErrors('email');
    $this->assertGuest();
});

test('a blocked person can\'t sign in with GitHub', function () {
    config()->set('services.github', [
        'app_id' => '12345', 'app_slug' => 'lifna-pilot-test', 'client_id' => 'Iv1.test', 'client_secret' => 'shh',
        'private_key' => 'not-used-here', 'api_url' => 'https://api.github.com', 'web_url' => 'https://github.com',
    ]);
    config()->set('pilot.github_sign_in', true);
    Http::preventStrayRequests();
    Http::fake([
        'github.com/login/oauth/access_token' => Http::response(['access_token' => 'ghu_secret_token', 'token_type' => 'bearer']),
        'api.github.com/user' => Http::response(['id' => 777, 'login' => 'sam-gh']),
    ]);
    $person = peoplePerson();
    $person->forceFill(['github_user_id' => 777, 'github_username' => 'sam-gh', 'github_linked_at' => now(), 'blocked_at' => now()])->save();

    $this->post(route('login.github'));
    $this->get(route('login.github.callback', ['code' => 'abc', 'state' => session('github_sign_in.state')]))
        ->assertRedirect(route('login'))->assertSessionHasErrors('github');

    $this->assertGuest();
    expect(AuditEvent::where('action', 'account.signed_in_with_github')->count())->toBe(0);
});

test('blocked_at cannot be set through mass assignment', function () {
    $person = peoplePerson();
    $person->update(['name' => 'Sam', 'blocked_at' => now()]);

    expect($person->fresh()->isBlocked())->toBeFalse();
});

test('a team\'s members link to their own pages', function () {
    $person = peoplePerson();

    asPeopleAdmin($this)->get(route('admin.teams.show', $person->organisations()->sole()))
        ->assertOk()
        ->assertSee(route('admin.users.show', $person));
});

test('turning off someone\'s two-factor asks first', function () {
    $person = peoplePerson();
    $person->forceFill(['two_factor_secret' => 'set', 'two_factor_confirmed_at' => now()])->save();

    asPeopleAdmin($this)->get(route('admin.users.show', $person))
        ->assertOk()
        ->assertSee('data-confirm="Turn off two-factor for Sam Patel?', false);
});
