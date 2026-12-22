<?php

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;

function unverifiedOwner(): User
{
    $user = User::factory()->unverified()->create();
    Organisation::factory()->create()->members()->attach($user->id, ['role' => OrganisationRole::Owner]);

    return $user;
}

function signUpAs(string $email): TestResponse
{
    return test()->post('/register', [
        'name' => 'Ada',
        'email' => $email,
        'password' => 'correct horse battery',
        'password_confirmation' => 'correct horse battery',
    ]);
}

test('a new account is sent a confirmation email and starts unconfirmed', function () {
    Notification::fake();

    signUpAs('ada@example.com')->assertRedirect('/dashboard');

    $user = User::where('email', 'ada@example.com')->sole();
    expect($user->hasVerifiedEmail())->toBeFalse();
    Notification::assertSentTo($user, VerifyEmail::class, function (VerifyEmail $notification) use ($user) {
        $mail = $notification->toMail($user);

        return $mail->subject === 'Confirm your email for Pilot' && $mail->actionText === 'Confirm my email';
    });
});

test('until the email is confirmed, connecting outside accounts or keys is refused', function (string $method, string $route, array $parameters) {
    $user = unverifiedOwner();
    $project = Project::factory()->for($user->organisations()->sole())->create();
    $parameters = array_map(fn ($value) => $value === 'PROJECT' ? $project : $value, $parameters);

    $this->actingAs($user)->{$method}(route($route, $parameters))->assertRedirect(route('verification.notice'));
})->with([
    'GitHub App' => ['post', 'github.connect', []],
    'GitHub App setup' => ['get', 'github.setup', []],
    'GitHub account' => ['post', 'settings.account.github', []],
    'Claude key' => ['put', 'settings.ai.update', []],
    'Jira' => ['post', 'jira.connect', []],
    'Jira app' => ['post', 'settings.jira.app', []],
    'GitLab token' => ['put', 'projects.gitlab.connect', ['PROJECT']],
    'hosting token' => ['put', 'settings.hosting.update', ['upsun']],
    'Lifna hosting' => ['post', 'settings.hosting.lifna.connect', []],
    'log search token' => ['put', 'settings.logs.update', ['logzio']],
]);

test('an unconfirmed account can still look around, and is told why connecting is waiting', function () {
    $user = unverifiedOwner();

    $this->actingAs($user)->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-verify-email', false)
        ->assertSee('Open the link we sent to '.$user->email);

    $this->get(route('verification.notice'))->assertOk()->assertSee('Confirm your email')->assertSee('Send the link again');
});

test('the link confirms the email and lifts the restriction', function () {
    $user = unverifiedOwner();
    $url = URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $user->id, 'hash' => sha1($user->email)]);

    $this->actingAs($user)->get($url)
        ->assertRedirect(route('settings.account'))
        ->assertSessionHas('status', 'Your email address is confirmed.');

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
    $this->get(route('dashboard'))->assertDontSee('data-verify-email', false);
});

test('the link can be sent again, with plain words rather than a status code', function () {
    Notification::fake();
    $user = unverifiedOwner();

    $this->actingAs($user)->from(route('dashboard'))->post(route('verification.send'))
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas('status', "We've sent a new link to {$user->email}. It can take a minute to arrive.");

    Notification::assertSentTo($user, VerifyEmail::class);
});

test('changing the email address needs it confirming again', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'sam@example.com', 'password' => 'correct horse battery']);

    $this->actingAs($user)->put(route('user-profile-information.update'), [
        'name' => $user->name,
        'email' => 'sam@new.example',
        'current_password' => 'correct horse battery',
    ])->assertSessionHasNoErrors();

    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
    Notification::assertSentTo($user, VerifyEmail::class);
});

test('changing only the name keeps the email confirmed', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'sam@example.com']);

    $this->actingAs($user)->put(route('user-profile-information.update'), ['name' => 'Sam P', 'email' => 'sam@example.com']);

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
    Notification::assertNothingSent();
});

test('an operator can turn confirmation off for an install that has no mail', function () {
    config(['pilot.email_verification' => false]);
    Notification::fake();

    signUpAs('ada@example.com');
    $user = User::where('email', 'ada@example.com')->sole();

    expect($user->hasVerifiedEmail())->toBeTrue();
    Notification::assertNothingSent();
    $this->get(route('dashboard'))->assertDontSee('data-verify-email', false);
});

test('people created from the command line start confirmed', function () {
    $this->artisan('pilot:create-user', ['email' => 'ops@example.com'])
        ->expectsQuestion('Password (at least 12 characters)', 'correct horse battery')
        ->expectsQuestion('Confirm password', 'correct horse battery')
        ->assertSuccessful();

    expect(User::where('email', 'ops@example.com')->sole()->email_verified_at)->not->toBeNull();
});

test('accounts that existed before confirmation began are treated as confirmed', function () {
    $existing = User::factory()->unverified()->create(['created_at' => now()->subMonth()]);
    $erased = User::factory()->unverified()->create(['erased_at' => now()]);

    (require database_path('migrations/2026_12_18_000400_confirm_existing_users_emails.php'))->up();

    expect($existing->fresh()->email_verified_at->timestamp)->toBe($existing->created_at->timestamp)
        ->and($erased->fresh()->email_verified_at)->toBeNull();
});

test('sign-ups from one address are limited', function () {
    Notification::fake();

    foreach (range(1, 10) as $i) {
        signUpAs("person{$i}@example.com")->assertRedirect('/dashboard');
        auth()->logout();
    }

    signUpAs('person11@example.com')->assertSessionHasErrors(['email' => 'Too many attempts. Try again in 60 minutes.']);
    expect(User::where('email', 'person11@example.com')->exists())->toBeFalse();
});

test('password reset emails are limited per address and per email', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'sam@example.com']);

    foreach (range(1, 5) as $i) {
        $this->post(route('password.email'), ['email' => "nobody{$i}@example.com"])->assertSessionHasNoErrors();
    }

    $this->post(route('password.email'), ['email' => 'sam@example.com'])
        ->assertSessionHasErrors(['email' => 'Too many attempts. Try again in 1 minute.']);
    Notification::assertNotSentTo($user, ResetPassword::class);
});

test('the limits apply only to posts, so the forms still open', function () {
    foreach (range(1, 12) as $i) {
        $this->get('/register')->assertOk();
        $this->get(route('password.request'))->assertOk();
    }
});

test('asking for a reset link never reveals whether an address has an account', function () {
    Notification::fake();
    User::factory()->create(['email' => 'sam@example.com']);

    $unknown = $this->post(route('password.email'), ['email' => 'nobody@example.com']);
    $known = $this->post(route('password.email'), ['email' => 'sam@example.com']);
    $again = $this->post(route('password.email'), ['email' => 'sam@example.com']);

    foreach ([$unknown, $known, $again] as $response) {
        $response->assertSessionHasNoErrors()->assertSessionHas('status', trans(Password::RESET_LINK_SENT));
    }
});

test('an expired or altered confirmation link leads to sending a new one, not to a page about roles', function () {
    $user = unverifiedOwner();
    $expired = URL::temporarySignedRoute('verification.verify', now()->subMinute(), ['id' => $user->id, 'hash' => sha1($user->email)]);
    $someoneElses = URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => User::factory()->create()->id, 'hash' => 'x']);

    foreach ([$expired, $someoneElses] as $url) {
        $this->actingAs($user)->get($url)->assertRedirect(route('verification.notice'));
        $this->get(route('verification.notice'))->assertSee('That link has expired or belongs to another account')->assertSee('Send the link again');
    }

    expect($user->fresh()->email_verified_at)->toBeNull();
});
