<?php

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;

test('guests who open the dashboard are sent to the login page', function () {
    $this->get('/dashboard')->assertRedirect('/login');
});

test('the login page shows the Pilot sign-in form', function () {
    $this->get('/login')
        ->assertOk()
        ->assertSee('Lifna')
        ->assertSee('Sign in')
        ->assertSee('Forgot password?');
});

test('registering creates the user and their personal organisation', function () {
    $this->post('/register', [
        'name' => 'Ada Lovelace',
        'email' => 'ada@example.com',
        'password' => 'correct horse battery',
        'password_confirmation' => 'correct horse battery',
    ])->assertRedirect('/dashboard');

    $user = User::where('email', 'ada@example.com')->sole();
    $organisation = $user->organisations()->sole();

    $this->assertAuthenticatedAs($user);
    expect($organisation->personal)->toBeTrue()
        ->and($organisation->name)->toBe('Ada Lovelace')
        ->and($organisation->roleOf($user))->toBe(OrganisationRole::Owner);
});

test('passwords shorter than 12 characters are rejected', function () {
    $this->post('/register', [
        'name' => 'Ada',
        'email' => 'ada@example.com',
        'password' => 'short-pass',
        'password_confirmation' => 'short-pass',
    ])->assertSessionHasErrors('password');

    expect(User::count())->toBe(0)
        ->and(Organisation::count())->toBe(0);
});

test('users can sign in and see their dashboard', function () {
    $user = User::factory()->create();
    $user->organisations()->attach(Organisation::factory()->create(['name' => 'Acme']), ['role' => OrganisationRole::Owner]);

    $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/dashboard');

    $this->get('/dashboard')->assertOk()->assertSee('Acme')->assertSee('Sign out');
});

test('a wrong password does not sign in', function () {
    $user = User::factory()->create();

    $this->post('/login', ['email' => $user->email, 'password' => 'wrong-password'])->assertSessionHasErrors('email');

    $this->assertGuest();
});

test('sign-in attempts are rate limited', function () {
    $user = User::factory()->create();

    foreach (range(1, 5) as $attempt) {
        $this->post('/login', ['email' => $user->email, 'password' => 'wrong-password']);
    }

    $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertStatus(429);
    $this->assertGuest();
});

test('users can sign out', function () {
    $this->actingAs(User::factory()->create())->post('/logout')->assertRedirect('/');

    $this->assertGuest();
});

test('a password reset link can be requested and used', function () {
    Notification::fake();
    $user = User::factory()->create();

    $this->post('/forgot-password', ['email' => $user->email])->assertSessionHas('status');

    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user) {
        $this->get('/reset-password/'.$notification->token.'?email='.$user->email)->assertOk()->assertSee('Choose a new password');

        $this->post('/reset-password', [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'a brand new password',
            'password_confirmation' => 'a brand new password',
        ])->assertSessionHasNoErrors();

        return true;
    });

    $this->post('/login', ['email' => $user->email, 'password' => 'a brand new password'])->assertRedirect('/dashboard');
});

test('the create-user command creates a user with a personal organisation', function () {
    $this->artisan('pilot:create-user', ['email' => 'ops@example.com'])
        ->expectsQuestion('Password (at least 12 characters)', 'a very long password')
        ->expectsQuestion('Confirm password', 'a very long password')
        ->expectsOutput('Created ops@example.com.')
        ->assertSuccessful();

    $user = User::where('email', 'ops@example.com')->sole();
    expect($user->name)->toBe('ops')
        ->and($user->organisations()->sole()->personal)->toBeTrue();
});

test('the create-user command reports validation errors', function () {
    $this->artisan('pilot:create-user', ['email' => 'ops@example.com'])
        ->expectsQuestion('Password (at least 12 characters)', 'short')
        ->expectsQuestion('Confirm password', 'short')
        ->assertFailed();

    expect(User::count())->toBe(0);
});

test('the production session cookie is host-only and secure', function () {
    $config = (function () {
        putenv('APP_ENV=production');
        $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'production';

        try {
            return require config_path('session.php');
        } finally {
            putenv('APP_ENV=testing');
            $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'testing';
        }
    })();

    expect($config['cookie'])->toStartWith('__Host-')
        ->and($config['secure'])->toBeTrue()
        ->and($config['domain'])->toBeNull()
        ->and($config['path'])->toBe('/');
});

test('pages link the Pilot favicon', function () {
    $this->get('/login')->assertSee('favicon.svg')->assertSee('apple-touch-icon.png');
});

test('sign-in and password reset use the approved wording', function () {
    $user = User::factory()->create(['email' => 'sam@example.test']);

    $this->from(route('login'))->post(route('login'), ['email' => $user->email, 'password' => 'not-the-password'])
        ->assertSessionHasErrors(['email' => 'That email and password don\'t match.']);

    $this->get(route('password.request'))->assertOk()
        ->assertSeeText('Reset your password')->assertSeeText('We\'ll email you a link to choose a new one')->assertSeeText('Email me a reset link');
});
