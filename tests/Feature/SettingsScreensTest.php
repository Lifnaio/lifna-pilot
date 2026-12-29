<?php

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\User;
use App\Services\AI\ModelName;
use Laravel\Fortify\Fortify;

function screenMember(OrganisationRole $role = OrganisationRole::Admin): array
{
    $user = User::factory()->create(['password' => 'a-long-test-password']);
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role]);

    return [$user, $organisation];
}

test('a connected Claude key keeps its replacement box folded until it is asked for, or refused', function () {
    [$user, $organisation] = screenMember();
    $organisation->aiCredentials()->create(['provider' => 'anthropic', 'api_key' => 'sk-ant-test-1234', 'key_hint' => '1234', 'verified_at' => now()]);

    $box = fn () => str($this->get(route('settings.ai'))->assertOk()->getContent())->match('/<details id="replace-key"[^>]*>/')->toString();

    $this->actingAs($user);
    expect($box())->not->toBe('')->not->toMatch('/\sopen\b/');

    $this->from(route('settings.ai'))->put(route('settings.ai.update'), ['api_key' => 'nope']);
    expect($box())->toMatch('/\sopen\b/');
});

test('with no Claude key the box is in view', function () {
    [$user] = screenMember();

    $this->actingAs($user)->get(route('settings.ai'))->assertSee('Save and verify')->assertDontSee('id="replace-key"', false);
});

test('model names are readable, and an unfamiliar id is shown as it is', function (string $id, string $name) {
    expect(ModelName::fromId($id))->toBe($name);
})->with([
    ['claude-opus-5-6', 'Claude Opus 5.6'],
    ['claude-sonnet-5', 'Claude Sonnet 5'],
    ['claude-opus-5-20270101', 'claude-opus-5-20270101'],
    ['some-other-model', 'some-other-model'],
]);

test('a model label splits into its name and what sets it apart', function () {
    expect(ModelName::parts('Claude Opus 5.6 (better results)'))->toBe(['Claude Opus 5.6', 'Better results'])
        ->and(ModelName::parts('Claude Opus 5.6'))->toBe(['Claude Opus 5.6', null]);
});

test('changing only the name needs no password', function () {
    [$user] = screenMember();

    $this->actingAs($user)->put(route('user-profile-information.update'), ['name' => 'New Name', 'email' => $user->email, 'current_password' => ''])->assertSessionHasNoErrors();

    expect($user->fresh()->name)->toBe('New Name');
});

test('a wrong password is shown beside the two-factor action it was typed for', function (string $method, string $route, string $open, string $closed) {
    [$user] = screenMember();
    $user->forceFill([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('SECRETSECRETSECR'),
        'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(['aaaaa-11111'])),
        'two_factor_confirmed_at' => now(),
    ])->save();

    // As the page sends it: a form post that names its method in a field.
    $this->actingAs($user)->from(route('settings.security'))->post(route($route), ['_method' => $method, 'current_password' => 'wrong']);
    $page = str($this->get(route('settings.security'))->assertOk()->getContent());

    expect($page->match('/<details id="'.$open.'"[^>]*>/')->toString())->toMatch('/\sopen\b/')
        ->and($page->match('/<details id="'.$closed.'"[^>]*>/')->toString())->not->toBe('')->not->toMatch('/\sopen\b/')
        ->and($user->fresh()->hasEnabledTwoFactorAuthentication())->toBeTrue();
})->with([
    'new codes' => ['POST', 'settings.two-factor.recovery-codes.regenerate', 'recovery-codes', 'remove-two-factor'],
    'turning off' => ['DELETE', 'settings.two-factor.destroy', 'remove-two-factor', 'recovery-codes'],
]);

test('sign-in and security lists GitHub only where it can be used to sign in', function () {
    [$user] = screenMember();
    $this->actingAs($user)->get(route('settings.security'))->assertDontSee('data-sign-in-methods', false);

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
    config()->set('pilot.github_sign_in', true);
    $this->get(route('settings.security'))->assertSee('data-sign-in-methods', false)->assertSee('Link account');
});

test('integrations say whose connection each one is, and when my GitLab token has expired', function () {
    config()->set('pilot.gitlab.hosts', ['gitlab.com']);
    [$user, $organisation] = screenMember();
    $colleague = User::factory()->create();
    $organisation->members()->attach($colleague->id, ['role' => OrganisationRole::Developer]);
    $connect = fn (User $person, $expires) => $organisation->gitlabConnections()->create([
        'user_id' => $person->id, 'host' => 'gitlab.com', 'token' => 'glpat-test', 'token_hint' => 'test',
        'gitlab_user_id' => $person->id, 'gitlab_username' => 'person-'.$person->id, 'expires_at' => $expires, 'verified_at' => now(),
    ]);

    // A colleague's expired token is theirs to replace.
    $connect($colleague, now()->subWeek());
    $this->actingAs($user)->get(route('settings.integrations'))->assertSee('whole team')->assertSee('your own account')->assertDontSee('Token expired');

    $mine = $connect($user, now());
    $this->get(route('settings.integrations'))->assertSee('Connected as person-'.$user->id)->assertDontSee('Token expired');

    $mine->update(['expires_at' => now()->subDay()]);
    $this->get(route('settings.integrations'))->assertSee('Token expired')->assertSee('Your token for gitlab.com has expired');
});

test('the members table says why a permission can\'t be changed', function () {
    [$user, $organisation] = screenMember(OrganisationRole::Owner);
    $viewer = User::factory()->create(['name' => 'Vic']);
    $organisation->members()->attach($viewer->id, ['role' => OrganisationRole::Viewer]);

    $this->actingAs($user)->get(route('members.index'))
        ->assertSee('Always (owner)')->assertSee('No (viewer)')
        ->assertSee('Remove Vic from '.$organisation->name.'?');
});
