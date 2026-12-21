<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;

const TFA_PASSWORD = 'correct horse battery';

/** @return array{User, string} a user with two-factor authentication on, and its secret */
function twoFactorUser(array $attributes = []): array
{
    $user = User::factory()->create(['password' => TFA_PASSWORD, ...$attributes]);
    $secret = (new Google2FA)->generateSecretKey();
    $user->forceFill([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret),
        'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(['aaaaa-11111', 'bbbbb-22222'])),
        'two_factor_confirmed_at' => now(),
    ])->save();

    return [$user, $secret];
}

function currentCode(string $secret): string
{
    return (new Google2FA)->getCurrentOtp($secret);
}

/** @return array{User, Organisation} an owner of a team */
function teamOwner(bool $withTwoFactor = true): array
{
    $owner = $withTwoFactor ? twoFactorUser()[0] : User::factory()->create(['password' => TFA_PASSWORD]);
    $team = Organisation::factory()->create(['name' => 'Acme']);
    $team->members()->attach($owner->id, ['role' => OrganisationRole::Owner]);

    return [$owner, $team];
}

test('signing in with a password asks for the code when two-factor authentication is on', function () {
    [$user, $secret] = twoFactorUser();

    $this->post('/login', ['email' => $user->email, 'password' => TFA_PASSWORD])->assertRedirect(route('two-factor.login'));
    $this->assertGuest();

    // One plain `code` field that the bundled script splits into boxes, so it still posts without JavaScript.
    $this->get(route('two-factor.login'))->assertOk()->assertSee('Two-factor authentication')->assertSee('Authentication code')
        ->assertSee('Verify')->assertSee('Lost your phone? Use a recovery code')->assertSee('Use recovery code')->assertSee('Back to sign in')
        ->assertSee('data-code-input', false)->assertSee('name="code"', false)->assertSee('data-code-value', false)
        ->assertSee('autocomplete="one-time-code"', false);

    $this->post(route('two-factor.login.store'), ['code' => '000000'])->assertSessionHasErrors('code');
    $this->assertGuest();

    $this->post(route('two-factor.login.store'), ['code' => currentCode($secret)])->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($user);
});

test('a recovery code signs in once', function () {
    [$user] = twoFactorUser();

    $this->post('/login', ['email' => $user->email, 'password' => TFA_PASSWORD]);
    $this->post(route('two-factor.login.store'), ['recovery_code' => 'aaaaa-11111'])->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($user);

    expect($user->fresh()->recoveryCodes())->not->toContain('aaaaa-11111')->toHaveCount(2);
});

test('people without two-factor authentication sign in with their password alone', function () {
    $user = User::factory()->create(['password' => TFA_PASSWORD]);

    $this->post('/login', ['email' => $user->email, 'password' => TFA_PASSWORD])->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($user);
});

test('guessing codes is limited', function () {
    [$user, $secret] = twoFactorUser();
    $this->post('/login', ['email' => $user->email, 'password' => TFA_PASSWORD]);

    foreach (range(1, 5) as $i) {
        $this->post(route('two-factor.login.store'), ['code' => '000000']);
    }

    $this->post(route('two-factor.login.store'), ['code' => currentCode($secret)])->assertTooManyRequests();
    $this->assertGuest();
});

test('signing in with GitHub still asks for the code (A14)', function () {
    config()->set('services.github', [
        'app_id' => '12345', 'app_slug' => 'pilot-test', 'client_id' => 'Iv1.test', 'client_secret' => 'shh',
        'private_key' => 'unused', 'api_url' => 'https://api.github.com', 'web_url' => 'https://github.com',
    ]);
    config()->set('pilot.github_sign_in', true);
    Http::fake([
        'github.com/login/oauth/access_token' => Http::response(['access_token' => 'ghu_token', 'token_type' => 'bearer']),
        'api.github.com/user' => Http::response(['id' => 777, 'login' => 'sam-gh']),
    ]);
    [$user, $secret] = twoFactorUser(['github_user_id' => 777, 'github_username' => 'sam-gh']);
    Organisation::factory()->create()->members()->attach($user->id, ['role' => OrganisationRole::Developer]);

    $this->post(route('login.github'));
    $this->get(route('login.github.callback', ['code' => 'abc', 'state' => session('github_sign_in.state')]))
        ->assertRedirect(route('two-factor.login'));
    $this->assertGuest();
    expect(AuditEvent::where('action', 'account.signed_in_with_github')->sole()->metadata)->toMatchArray(['two_factor_pending' => true]);

    $this->post(route('two-factor.login.store'), ['code' => currentCode($secret)])->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($user);
});

test('setting it up asks for the password, then a scanned code, then shows recovery codes once on their own page', function () {
    $user = User::factory()->create(['password' => TFA_PASSWORD]);
    Organisation::factory()->create()->members()->attach($user->id, ['role' => OrganisationRole::Developer]);

    $this->actingAs($user)->get(route('settings.security'))->assertOk()->assertSee('Off')->assertSee('Set up two-factor')
        ->assertSee(route('settings.two-factor.setup'), false);
    $this->get(route('settings.two-factor.setup'))->assertRedirect(route('password.confirm'));

    $this->withSession(['auth.password_confirmed_at' => time()]);
    $this->get(route('settings.two-factor.setup'))->assertOk()
        ->assertSee('Set up two-factor authentication')->assertSee('Scan the QR code')->assertSee("Can't scan it?", false)
        ->assertSee('data-two-factor-qr', false)->assertSee('<svg', false)->assertSee('data-code-input', false)->assertSee('Turn on two-factor');

    $user->refresh();
    $secret = Fortify::currentEncrypter()->decrypt($user->two_factor_secret);
    expect($user->hasEnabledTwoFactorAuthentication())->toBeFalse();

    // Reloading keeps the same secret, so a code from the first scan still works.
    $this->get(route('settings.two-factor.setup'))->assertSee(trim(chunk_split($secret, 4, ' ')));
    expect(Fortify::currentEncrypter()->decrypt($user->fresh()->two_factor_secret))->toBe($secret);

    $this->post(route('settings.two-factor.confirm'), ['code' => '000000'])
        ->assertSessionHasErrors(['code' => 'That code is not valid. Check the time on your phone is set automatically and try the newest code.']);
    expect($user->fresh()->hasEnabledTwoFactorAuthentication())->toBeFalse();

    $this->post(route('settings.two-factor.confirm'), ['code' => currentCode($secret)])
        ->assertRedirect(route('settings.two-factor.recovery-codes'));

    $codes = $user->fresh()->recoveryCodes();
    $this->get(route('settings.two-factor.recovery-codes'))->assertOk()
        ->assertSee('Save your recovery codes')->assertSee('data-recovery-codes', false)->assertSee($codes[0])
        ->assertSee('Copy codes')->assertSee("I've saved them", false);

    expect($user->fresh()->hasEnabledTwoFactorAuthentication())->toBeTrue()
        ->and(AuditEvent::where('action', 'account.two_factor_enabled')->count())->toBe(1);

    // Shown once: coming back later goes to the account page, which only counts them.
    $this->get(route('settings.two-factor.recovery-codes'))->assertRedirect(route('settings.security'));
    $this->get(route('settings.security'))->assertDontSee($codes[0])->assertSee('8 recovery codes left')->assertSee('On');
    $this->get(route('settings.two-factor.setup'))->assertRedirect(route('settings.security'));
    $this->get(route('settings.two-factor.continue'))->assertRedirect(route('dashboard'));
});

test('new recovery codes need the current password and replace the old ones', function () {
    [$user] = twoFactorUser();
    Organisation::factory()->create()->members()->attach($user->id, ['role' => OrganisationRole::Developer]);

    $this->actingAs($user)->post(route('settings.two-factor.recovery-codes.regenerate'), ['current_password' => 'wrong'])
        ->assertSessionHasErrors('current_password', null, 'twoFactor');
    expect($user->fresh()->recoveryCodes())->toContain('aaaaa-11111');

    $this->post(route('settings.two-factor.recovery-codes.regenerate'), ['current_password' => TFA_PASSWORD])
        ->assertRedirect(route('settings.two-factor.recovery-codes'));

    $codes = $user->fresh()->recoveryCodes();
    expect($codes)->toHaveCount(8)->not->toContain('aaaaa-11111')
        ->and(AuditEvent::where('action', 'account.two_factor_recovery_codes_regenerated')->count())->toBe(1);
    $this->get(route('settings.two-factor.recovery-codes'))->assertOk()->assertSee($codes[0]);
});

test('the secret and recovery codes never leave in serialised user data', function () {
    [$user] = twoFactorUser();

    expect($user->toArray())->not->toHaveKeys(['two_factor_secret', 'two_factor_recovery_codes'])
        ->and(json_encode($user))->not->toContain('aaaaa-11111');
});

test('turning it off needs the current password and is audited', function () {
    [$user] = twoFactorUser();
    Organisation::factory()->create()->members()->attach($user->id, ['role' => OrganisationRole::Developer]);

    $this->actingAs($user)->get(route('settings.security'))->assertSee('Turn off')->assertDontSee('Move to a new phone');

    $this->delete(route('settings.two-factor.destroy'), ['current_password' => 'wrong'])->assertSessionHasErrors('current_password', null, 'twoFactor');
    expect($user->fresh()->hasEnabledTwoFactorAuthentication())->toBeTrue();

    $this->delete(route('settings.two-factor.destroy'), ['current_password' => TFA_PASSWORD])
        ->assertRedirect(route('settings.security'))
        ->assertSessionHas('status', 'Two-factor authentication is off.');

    expect($user->fresh()->hasEnabledTwoFactorAuthentication())->toBeFalse()
        ->and($user->fresh()->two_factor_secret)->toBeNull()
        ->and(AuditEvent::where('action', 'account.two_factor_disabled')->count())->toBe(1);
});

test('Fortify\'s own routes land on the same pages', function () {
    $user = User::factory()->create(['password' => TFA_PASSWORD]);
    Organisation::factory()->create()->members()->attach($user->id, ['role' => OrganisationRole::Developer]);

    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('two-factor.enable'))->assertRedirect(route('settings.two-factor.setup'));

    $secret = Fortify::currentEncrypter()->decrypt($user->fresh()->two_factor_secret);
    $this->post(route('two-factor.confirm'), ['code' => currentCode($secret)])->assertRedirect(route('settings.two-factor.recovery-codes'));
    $this->get(route('settings.two-factor.recovery-codes'))->assertOk()->assertSee($user->fresh()->recoveryCodes()[0]);

    $this->delete(route('two-factor.disable'))->assertRedirect(route('settings.security'));
    expect($user->fresh()->hasEnabledTwoFactorAuthentication())->toBeFalse();
});

test('an owner who uses it can require it for the team, and it is audited', function () {
    [$owner, $team] = teamOwner();

    $this->actingAs($owner)->get(route('members.index'))->assertSee('Require two-factor authentication');
    $this->put(route('settings.two-factor-requirement'), ['required' => '1'])->assertSessionHas('status');

    expect($team->fresh()->requiresTwoFactor())->toBeTrue()
        ->and(AuditEvent::where('action', 'organisation.two_factor_required')->where('organisation_id', $team->id)->count())->toBe(1);

    $this->put(route('settings.two-factor-requirement'), ['required' => '0']);
    expect($team->fresh()->requiresTwoFactor())->toBeFalse()
        ->and(AuditEvent::where('action', 'organisation.two_factor_not_required')->count())->toBe(1);
});

test('an owner without it can\'t require it, so they can\'t lock themselves out', function () {
    [$owner, $team] = teamOwner(withTwoFactor: false);

    $this->actingAs($owner)->get(route('members.index'))->assertSee('Set it up for yourself first');
    $this->put(route('settings.two-factor-requirement'), ['required' => '1'])
        ->assertSessionHas('error', 'Turn on two-factor authentication for your own account first, under Your account.');

    expect($team->fresh()->requiresTwoFactor())->toBeFalse();
});

test('admins and others can\'t change the requirement', function (OrganisationRole $role) {
    [, $team] = teamOwner();
    [$member] = twoFactorUser();
    $team->members()->attach($member->id, ['role' => $role]);

    $this->actingAs($member)->put(route('settings.two-factor-requirement'), ['required' => '1'])->assertForbidden();
    expect($team->fresh()->requiresTwoFactor())->toBeFalse();
})->with([OrganisationRole::Admin, OrganisationRole::Developer]);

test('members without it are kept to Your account until they turn it on, in every team they belong to', function () {
    [$owner, $team] = teamOwner();
    $team->forceFill(['two_factor_required_at' => now()])->save();
    $member = User::factory()->create();
    $team->members()->attach($member->id, ['role' => OrganisationRole::Developer]);
    $personal = Organisation::factory()->create(['personal' => true]);
    $personal->members()->attach($member->id, ['role' => OrganisationRole::Owner]);
    $project = Project::factory()->for($team)->create();

    $this->actingAs($member)->get(route('dashboard'))
        ->assertRedirect(route('settings.two-factor.setup'))
        ->assertSessionHas('error', 'Acme asks everyone to use two-factor authentication. Set it up to carry on.');
    $this->get(route('projects.show', $project))->assertRedirect(route('settings.two-factor.setup'));
    $this->get(route('settings.security'))->assertOk()->assertSee('Acme requires two-factor authentication');

    // Once it is on, they go back to the page they first asked for.
    $this->withSession(['auth.password_confirmed_at' => time()]);
    $this->get(route('settings.two-factor.setup'))->assertOk()->assertSee('Acme needs a code from your phone')->assertSee('Sign out');
    $secret = Fortify::currentEncrypter()->decrypt($member->fresh()->two_factor_secret);
    $this->post(route('settings.two-factor.confirm'), ['code' => currentCode($secret)]);
    $this->get(route('settings.two-factor.continue'))->assertRedirect(route('projects.show', $project));
    $this->get(route('projects.show', $project))->assertOk();

    $this->post('/logout')->assertRedirect();
});

test('where a team requires it, people can move it to a new phone but not turn it off', function () {
    [$owner, $team] = teamOwner();
    $team->forceFill(['two_factor_required_at' => now()])->save();

    $this->actingAs($owner)->get(route('settings.security'))->assertSee('Move to a new phone')->assertDontSee('Turn off');

    $this->delete(route('settings.two-factor.destroy'), ['current_password' => TFA_PASSWORD])
        ->assertRedirect(route('settings.two-factor.setup'))
        ->assertSessionHas('status', 'Your old authenticator was removed. Scan the new code to finish.');

    expect($owner->fresh()->hasEnabledTwoFactorAuthentication())->toBeFalse();
    $this->get(route('dashboard'))->assertRedirect(route('settings.two-factor.setup'));
});

test('members who use it, and teams that don\'t require it, carry on as normal', function () {
    [$owner, $team] = teamOwner();
    $team->forceFill(['two_factor_required_at' => now()])->save();
    $this->actingAs($owner)->get(route('dashboard'))->assertOk();

    $other = User::factory()->create();
    Organisation::factory()->create()->members()->attach($other->id, ['role' => OrganisationRole::Developer]);
    $this->flushSession();
    $this->actingAs($other)->get(route('dashboard'))->assertOk();
});

test('owners and admins see who hasn\'t turned it on; one team\'s setting doesn\'t reach another', function () {
    [$owner, $team] = teamOwner();
    $member = User::factory()->create(['name' => 'Riley']);
    $team->members()->attach($member->id, ['role' => OrganisationRole::Developer]);

    $other = Organisation::factory()->create();
    $other->forceFill(['two_factor_required_at' => now()])->save();

    $this->actingAs($owner)->get(route('members.index'))->assertSee('data-no-two-factor', false);
    $this->flushSession();
    $this->actingAs($member)->get(route('dashboard'))->assertOk();
});

test('a super admin can turn it off for someone who lost their phone and codes, audited on the platform', function () {
    $admin = User::factory()->create(['super_admin_at' => now()]);
    [$person] = twoFactorUser();

    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('admin.users.show', $person))->assertOk()->assertSee('data-admin-two-factor', false);

    $this->delete(route('admin.users.two-factor.destroy', $person))->assertRedirect();

    expect($person->fresh()->hasEnabledTwoFactorAuthentication())->toBeFalse()
        ->and($person->fresh()->two_factor_secret)->toBeNull()
        ->and(AuditEvent::where('action', 'platform.two_factor_reset')->count())->toBe(1);
});

test('nobody else can turn off someone\'s two-factor authentication', function () {
    [$owner] = teamOwner();
    [$person] = twoFactorUser();

    $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()])
        ->delete(route('admin.users.two-factor.destroy', $person))->assertNotFound();

    expect($person->fresh()->hasEnabledTwoFactorAuthentication())->toBeTrue();
});
