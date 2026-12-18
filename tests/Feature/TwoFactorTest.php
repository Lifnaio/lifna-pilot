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

/** @return array{User, string} a user with two-step sign-in on, and its secret */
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

test('signing in with a password asks for the code when two-step sign-in is on', function () {
    [$user, $secret] = twoFactorUser();

    $this->post('/login', ['email' => $user->email, 'password' => TFA_PASSWORD])->assertRedirect(route('two-factor.login'));
    $this->assertGuest();

    // One plain `code` field that the bundled script splits into boxes, so it still posts without JavaScript.
    $this->get(route('two-factor.login'))->assertOk()->assertSee('Two-step sign-in')->assertSee('Use a recovery code')
        ->assertSee('name="code" data-code-input', false)->assertSee('autocomplete="one-time-code"', false);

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

test('people without two-step sign-in sign in with their password alone', function () {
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

test('turning it on needs the password, a scanned code and shows recovery codes once', function () {
    $user = User::factory()->create(['password' => TFA_PASSWORD]);
    Organisation::factory()->create()->members()->attach($user->id, ['role' => OrganisationRole::Developer]);

    $this->actingAs($user)->post(route('two-factor.enable'))->assertRedirect(route('password.confirm'));

    $this->withSession(['auth.password_confirmed_at' => time()])->post(route('two-factor.enable'))
        ->assertRedirect(route('settings.account').'#two-factor')
        ->assertSessionHas('status', 'Scan the QR code with your authenticator app, then enter the code it shows.');

    $user->refresh();
    expect($user->hasEnabledTwoFactorAuthentication())->toBeFalse();
    $this->get(route('settings.account'))->assertOk()->assertSee('data-two-factor-qr', false)->assertSee('<svg', false)
        ->assertSee('name="code" data-code-input', false);

    $this->post(route('two-factor.confirm'), ['code' => '000000'])->assertSessionHasErrors('code', null, 'confirmTwoFactorAuthentication');

    $secret = Fortify::currentEncrypter()->decrypt($user->two_factor_secret);
    $this->followingRedirects()->post(route('two-factor.confirm'), ['code' => currentCode($secret)])
        ->assertOk()
        ->assertSee('Two-step sign-in is on. Save your recovery codes somewhere safe.')
        ->assertSee('data-recovery-codes', false)
        ->assertSee($user->fresh()->recoveryCodes()[0]);

    expect($user->fresh()->hasEnabledTwoFactorAuthentication())->toBeTrue()
        ->and(AuditEvent::where('action', 'account.two_factor_enabled')->count())->toBe(1);

    $this->get(route('settings.account'))->assertDontSee('data-recovery-codes', false)->assertSee('You have 8 recovery codes left.');
});

test('the secret and recovery codes never leave in serialised user data', function () {
    [$user] = twoFactorUser();

    expect($user->toArray())->not->toHaveKeys(['two_factor_secret', 'two_factor_recovery_codes'])
        ->and(json_encode($user))->not->toContain('aaaaa-11111');
});

test('turning it off is audited', function () {
    [$user] = twoFactorUser();
    Organisation::factory()->create()->members()->attach($user->id, ['role' => OrganisationRole::Developer]);

    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])->delete(route('two-factor.disable'))
        ->assertSessionHas('status', 'Two-step sign-in is off.');

    expect($user->fresh()->hasEnabledTwoFactorAuthentication())->toBeFalse()
        ->and(AuditEvent::where('action', 'account.two_factor_disabled')->count())->toBe(1);
});

test('an owner who uses it can require it for the team, and it is audited', function () {
    [$owner, $team] = teamOwner();

    $this->actingAs($owner)->get(route('members.index'))->assertSee('Require two-step sign-in');
    $this->put(route('settings.two-factor-requirement'), ['required' => '1'])->assertSessionHas('status');

    expect($team->fresh()->requiresTwoFactor())->toBeTrue()
        ->and(AuditEvent::where('action', 'organisation.two_factor_required')->where('organisation_id', $team->id)->count())->toBe(1);

    $this->put(route('settings.two-factor-requirement'), ['required' => '0']);
    expect($team->fresh()->requiresTwoFactor())->toBeFalse()
        ->and(AuditEvent::where('action', 'organisation.two_factor_not_required')->count())->toBe(1);
});

test('an owner without it can\'t require it, so they can\'t lock themselves out', function () {
    [$owner, $team] = teamOwner(withTwoFactor: false);

    $this->actingAs($owner)->get(route('members.index'))->assertSee('Turn it on for yourself first');
    $this->put(route('settings.two-factor-requirement'), ['required' => '1'])
        ->assertSessionHas('error', 'Turn on two-step sign-in for your own account first, under Your account.');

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
        ->assertRedirect(route('settings.account').'#two-factor')
        ->assertSessionHas('error', 'Acme asks everyone to use two-step sign-in. Turn it on below to carry on.');
    $this->get(route('projects.show', $project))->assertRedirect(route('settings.account').'#two-factor');
    $this->get(route('settings.account'))->assertOk()->assertSee('Acme requires two-step sign-in');
    $this->post('/logout')->assertRedirect();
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

    $this->actingAs($owner)->get(route('members.index'))->assertSee('No two-step sign-in');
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

test('nobody else can turn off someone\'s two-step sign-in', function () {
    [$owner] = teamOwner();
    [$person] = twoFactorUser();

    $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()])
        ->delete(route('admin.users.two-factor.destroy', $person))->assertNotFound();

    expect($person->fresh()->hasEnabledTwoFactorAuthentication())->toBeTrue();
});
