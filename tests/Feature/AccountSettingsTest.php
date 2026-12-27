<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;

function accountUser(array $attributes = []): User
{
    $user = User::factory()->create(['name' => 'Sam Patel', 'email' => 'sam@example.com', ...$attributes]);
    Organisation::factory()->create(['personal' => true])->members()->attach($user->id, ['role' => OrganisationRole::Owner]);
    Organisation::factory()->create()->members()->attach($user->id, ['role' => OrganisationRole::Developer]);

    return $user;
}

function accountGitHubConfigured(): void
{
    config()->set('services.github', [
        'app_id' => '12345',
        'app_slug' => 'lifna-pilot-test',
        'client_id' => 'Iv1.test',
        'client_secret' => 'shh',
        'private_key' => 'not-used-here',
        'api_url' => 'https://api.github.com',
        'web_url' => 'https://github.com',
    ]);
    Http::preventStrayRequests();
}

function accountFakeGitHub(int $id = 777, string $login = 'sam-gh'): void
{
    Http::fake([
        'github.com/login/oauth/access_token' => Http::response(['access_token' => 'ghu_secret_token', 'token_type' => 'bearer']),
        'api.github.com/user' => Http::response(['id' => $id, 'login' => $login]),
    ]);
}

function accountLink($test, User $user)
{
    $test->actingAs($user)->post(route('settings.account.github'));

    return $test->get(route('settings.account.github.callback', ['code' => 'abc', 'state' => session('github_account_link.state')]));
}

test('guests are sent to sign in', function () {
    $this->get(route('settings.account'))->assertRedirect(route('login'));
    $this->put(route('user-profile-information.update'), ['name' => 'X', 'email' => 'x@example.com'])->assertRedirect(route('login'));
    $this->put(route('user-password.update'), [])->assertRedirect(route('login'));
});

test('the account page shows the person\'s details and is linked from the account menu', function () {
    $user = accountUser();

    $this->actingAs($user)->get(route('dashboard'))->assertSee(route('settings.account'), false);
    $this->get(route('settings.account'))
        ->assertOk()
        ->assertSee('Your account')
        ->assertSee('value="Sam Patel"', false)
        ->assertSee('value="sam@example.com"', false);
});

test('a person can change their name without their password, and every team they belong to records it', function () {
    $user = accountUser();

    $this->actingAs($user)->put(route('user-profile-information.update'), ['name' => 'Sam P', 'email' => 'sam@example.com'])
        ->assertRedirect(route('settings.account'))
        ->assertSessionHas('status', 'Saved your profile.');

    expect($user->fresh()->name)->toBe('Sam P');
    $events = AuditEvent::where('action', 'account.profile_updated')->get();
    expect($events)->toHaveCount(2)
        ->and($events->pluck('organisation_id')->sort()->values()->all())->toBe($user->organisations()->pluck('organisations.id')->sort()->values()->all())
        ->and($events->first()->metadata)->toBe(['fields' => ['name']]);
});

test('saving an unchanged profile records nothing', function () {
    $user = accountUser();

    $this->actingAs($user)->put(route('user-profile-information.update'), ['name' => 'Sam Patel', 'email' => 'sam@example.com'])
        ->assertRedirect(route('settings.account'));

    expect(AuditEvent::where('action', 'account.profile_updated')->count())->toBe(0);
});

test('changing the email address needs the current password', function () {
    $user = accountUser();

    $this->actingAs($user)->from(route('settings.account'))
        ->put(route('user-profile-information.update'), ['name' => 'Sam Patel', 'email' => 'new@example.com'])
        ->assertRedirect(route('settings.account'))
        ->assertSessionHasErrorsIn('updateProfileInformation', 'current_password');

    $this->put(route('user-profile-information.update'), ['name' => 'Sam Patel', 'email' => 'new@example.com', 'current_password' => 'wrong'])
        ->assertSessionHasErrorsIn('updateProfileInformation', 'current_password');

    expect($user->fresh()->email)->toBe('sam@example.com');

    $this->put(route('user-profile-information.update'), ['name' => 'Sam Patel', 'email' => 'New@Example.com', 'current_password' => 'password'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('settings.account'));

    expect($user->fresh()->email)->toBe('new@example.com')
        ->and(AuditEvent::where('action', 'account.profile_updated')->first()->metadata)->toBe(['fields' => ['email']]);
});

test('an email address another person uses is refused', function () {
    $user = accountUser();
    User::factory()->create(['email' => 'taken@example.com']);

    $this->actingAs($user)->put(route('user-profile-information.update'), ['name' => 'Sam Patel', 'email' => 'taken@example.com', 'current_password' => 'password'])
        ->assertSessionHasErrorsIn('updateProfileInformation', 'email');

    expect($user->fresh()->email)->toBe('sam@example.com');
});

test('the account page leads to the password form', function () {
    $this->actingAs(accountUser())->get(route('settings.account'))->assertOk()
        ->assertSee('href="'.route('settings.security').'#change-password"', false);

    $this->get(route('settings.security'))->assertOk()->assertSee('id="change-password"', false);
});

test('changing the password needs the current one and a confirmed new one', function () {
    $user = accountUser();

    $this->actingAs($user)->put(route('user-password.update'), ['current_password' => 'wrong', 'password' => 'a-new-long-password', 'password_confirmation' => 'a-new-long-password'])
        ->assertSessionHasErrorsIn('updatePassword', 'current_password');

    $this->put(route('user-password.update'), ['current_password' => 'password', 'password' => 'a-new-long-password', 'password_confirmation' => 'different'])
        ->assertSessionHasErrorsIn('updatePassword', 'password');

    expect(Hash::check('password', $user->fresh()->password))->toBeTrue()
        ->and(AuditEvent::where('action', 'account.password_changed')->count())->toBe(0);
});

test('a person can change their password, stays signed in, and the password is never audited', function () {
    $user = accountUser();

    $this->actingAs($user)->get(route('settings.account'))->assertOk();
    $this->put(route('user-password.update'), ['current_password' => 'password', 'password' => 'a-new-long-password', 'password_confirmation' => 'a-new-long-password'])
        ->assertRedirect(route('settings.security'))
        ->assertSessionHas('status');

    expect(Hash::check('a-new-long-password', $user->fresh()->password))->toBeTrue();
    $this->get(route('settings.account'))->assertOk();

    $events = AuditEvent::where('action', 'account.password_changed')->get();
    expect($events)->toHaveCount(2)
        ->and($events->first()->metadata)->toBeNull();
});

test('a browser signed in before a password change is signed out', function () {
    $user = accountUser();

    $this->actingAs($user)->get(route('dashboard'))->assertOk();
    $user->forceFill(['password' => 'changed-somewhere-else'])->save();

    $this->get(route('dashboard'))->assertRedirect(route('login'));
    $this->assertGuest();
});

test('without a GitHub App the page says so and linking is unavailable', function () {
    config()->set('services.github.app_id', null);
    $user = accountUser();

    $this->actingAs($user)->get(route('settings.account'))->assertOk()->assertSee('GitHub isn\'t set up on this Pilot yet', false);
    $this->post(route('settings.account.github'))->assertNotFound();
});

test('linking sends the person to GitHub with state and PKCE', function () {
    accountGitHubConfigured();
    $user = accountUser();

    $response = $this->actingAs($user)->post(route('settings.account.github'));
    parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);

    expect($response->headers->get('Location'))->toStartWith('https://github.com/login/oauth/authorize?')
        ->and($query['client_id'])->toBe('Iv1.test')
        ->and($query['redirect_uri'])->toBe(route('settings.account.github.callback'))
        ->and($query['state'])->toBe(session('github_account_link.state'))
        ->and($query['code_challenge_method'])->toBe('S256')
        ->and($query['code_challenge'])->not->toBeEmpty();
});

test('a person links the GitHub account GitHub vouches for, and the token is not kept', function () {
    accountGitHubConfigured();
    accountFakeGitHub();
    $user = accountUser(['github_username' => 'typed-name']);

    accountLink($this, $user)
        ->assertRedirect(route('settings.account'))
        ->assertSessionHas('status', 'Linked GitHub account sam-gh.');

    $user->refresh();
    expect($user->github_user_id)->toBe(777)
        ->and($user->github_username)->toBe('sam-gh')
        ->and($user->github_linked_at)->not->toBeNull()
        ->and(json_encode(DB::table('users')->get()))->not->toContain('ghu_secret_token')
        ->and(json_encode(session()->all()))->not->toContain('ghu_secret_token');

    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'login/oauth/access_token') && filled($r['code_verifier']));
    expect(AuditEvent::where('action', 'account.github_linked')->count())->toBe(2);

    $this->get(route('settings.account'))->assertSee('Linked as sam-gh');
});

test('a callback with the wrong state links nothing', function () {
    accountGitHubConfigured();
    accountFakeGitHub();
    $user = accountUser();

    $this->actingAs($user)->post(route('settings.account.github'));
    $this->get(route('settings.account.github.callback', ['code' => 'abc', 'state' => 'forged']))
        ->assertRedirect(route('settings.account'))
        ->assertSessionHas('error');

    expect($user->fresh()->github_user_id)->toBeNull();
    Http::assertNothingSent();
});

test('a link started by one person cannot be finished by another', function () {
    accountGitHubConfigured();
    accountFakeGitHub();
    $starter = accountUser();
    $other = accountUser(['email' => 'other@example.com']);

    $this->actingAs($starter)->post(route('settings.account.github'));
    $state = session('github_account_link.state');

    $this->actingAs($other)->get(route('settings.account.github.callback', ['code' => 'abc', 'state' => $state]))
        ->assertSessionHas('error');

    expect($starter->fresh()->github_user_id)->toBeNull()
        ->and($other->fresh()->github_user_id)->toBeNull();
});

test('one GitHub account cannot be linked to two Pilot users', function () {
    accountGitHubConfigured();
    accountFakeGitHub(id: 777);
    User::factory()->create()->forceFill(['github_user_id' => 777, 'github_username' => 'sam-gh'])->save();
    $user = accountUser();

    accountLink($this, $user)->assertSessionHas('error', 'That GitHub account is already linked to another Pilot user.');

    expect($user->fresh()->github_user_id)->toBeNull();
});

test('GitHub being unreachable is reported without linking', function () {
    accountGitHubConfigured();
    Http::fake(['github.com/login/oauth/access_token' => Http::response('', 502)]);
    $user = accountUser();

    accountLink($this, $user)->assertSessionHas('error', 'GitHub could not be reached. Please try again.');

    expect($user->fresh()->github_user_id)->toBeNull();
});

test('unlinking clears only the signed-in person\'s GitHub account', function () {
    $user = accountUser();
    $user->forceFill(['github_user_id' => 777, 'github_username' => 'sam-gh', 'github_linked_at' => now()])->save();
    $other = User::factory()->create();
    $other->forceFill(['github_user_id' => 888, 'github_username' => 'other-gh', 'github_linked_at' => now()])->save();

    $this->actingAs($user)->delete(route('settings.account.github.destroy'))
        ->assertRedirect(route('settings.account'))
        ->assertSessionHas('status', 'Unlinked your GitHub account.');

    expect($user->fresh()->github_user_id)->toBeNull()
        ->and($user->fresh()->github_username)->toBeNull()
        ->and($other->fresh()->github_user_id)->toBe(888)
        ->and(AuditEvent::where('action', 'account.github_unlinked')->count())->toBe(2);
});

test('the GitHub account id cannot be set through mass assignment', function () {
    $user = accountUser();

    $user->update(['github_user_id' => 999]);

    expect($user->fresh()->github_user_id)->toBeNull();
});

function accountSignIn($test)
{
    $test->post(route('login.github'));

    return $test->get(route('login.github.callback', ['code' => 'abc', 'state' => session('github_sign_in.state')]));
}

test('sign in with GitHub is off unless the operator turns it on', function () {
    accountGitHubConfigured();

    $this->get(route('login'))->assertOk()->assertDontSee('data-github-sign-in', false);
    $this->post(route('login.github'))->assertNotFound();
    $this->get(route('login.github.callback', ['code' => 'abc', 'state' => 'x']))->assertNotFound();
});

test('sign in with GitHub needs the GitHub App as well as the setting', function () {
    config()->set('pilot.github_sign_in', true);
    config()->set('services.github.app_id', null);

    $this->get(route('login'))->assertOk()->assertDontSee('data-github-sign-in', false);
    $this->post(route('login.github'))->assertNotFound();
});

test('a person with a linked GitHub account can sign in with it', function () {
    accountGitHubConfigured();
    config()->set('pilot.github_sign_in', true);
    accountFakeGitHub(id: 777, login: 'sam-gh');
    $user = accountUser();
    $user->forceFill(['github_user_id' => 777, 'github_username' => 'sam-gh', 'github_linked_at' => now()])->save();

    $this->get(route('login'))->assertSee('data-github-sign-in', false);

    $response = $this->post(route('login.github'));
    parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
    expect($query['redirect_uri'])->toBe(route('login.github.callback'))
        ->and($query['code_challenge_method'])->toBe('S256');

    $this->get(route('login.github.callback', ['code' => 'abc', 'state' => $query['state']]))
        ->assertRedirect('/dashboard');

    $this->assertAuthenticatedAs($user);
    expect(AuditEvent::where('action', 'account.signed_in_with_github')->count())->toBe(2)
        ->and(json_encode(session()->all()))->not->toContain('ghu_secret_token');
});

test('a GitHub account linked to nobody signs no one in, even when its email matches a Pilot account', function () {
    accountGitHubConfigured();
    config()->set('pilot.github_sign_in', true);
    accountFakeGitHub(id: 999, login: 'sam-patel');
    accountUser(['email' => 'sam@example.com']);

    accountSignIn($this)
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors('github');

    $this->assertGuest();
});

test('a forged state signs no one in', function () {
    accountGitHubConfigured();
    config()->set('pilot.github_sign_in', true);
    accountFakeGitHub(id: 777);
    $user = accountUser();
    $user->forceFill(['github_user_id' => 777])->save();

    $this->post(route('login.github'));
    $this->get(route('login.github.callback', ['code' => 'abc', 'state' => 'forged']))->assertSessionHasErrors('github');

    $this->assertGuest();
    Http::assertNothingSent();
});

test('after unlinking, GitHub no longer signs the person in', function () {
    accountGitHubConfigured();
    config()->set('pilot.github_sign_in', true);
    accountFakeGitHub(id: 777);
    $user = accountUser();
    $user->forceFill(['github_user_id' => 777, 'github_username' => 'sam-gh'])->save();

    $this->actingAs($user)->delete(route('settings.account.github.destroy'));
    auth()->logout();

    accountSignIn($this)->assertSessionHasErrors('github');
    $this->assertGuest();
});
