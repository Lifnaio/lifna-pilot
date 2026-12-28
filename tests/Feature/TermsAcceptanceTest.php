<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\TermsAcceptance;
use App\Models\User;
use App\Notifications\OrganisationInvitationNotification;
use App\Services\Accounts\PersonalDataExport;
use App\Services\InvitationService;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

beforeEach(fn () => config(['pilot.terms.required' => true, 'pilot.terms.version' => '2026-12-21']));

/** @return array<string, string> */
function termsSignUp(array $overrides = []): array
{
    return [
        'name' => 'Sam', 'email' => 'sam@example.com', 'account_type' => 'personal',
        'password' => 'correct horse battery', 'password_confirmation' => 'correct horse battery',
        'terms_version' => '2026-12-21', ...$overrides,
    ];
}

test('signing up links to the terms and records the version and time', function () {
    $this->freezeSecond();

    $this->get('/register')->assertOk()
        ->assertSee('By creating an account you accept the')
        ->assertSee('href="'.route('terms').'"', false)
        ->assertSee('name="terms_version" value="2026-12-21"', false);

    $this->post('/register', termsSignUp())->assertRedirect();

    $acceptance = TermsAcceptance::sole();
    $event = AuditEvent::where('action', 'account.terms_accepted')->sole();
    expect($acceptance->user->email)->toBe('sam@example.com')
        ->and($acceptance->version)->toBe('2026-12-21')
        ->and($acceptance->accepted_at->equalTo(now()))->toBeTrue()
        ->and($event->actor_id)->toBe($acceptance->user_id)
        ->and($event->metadata)->toEqual(['version' => '2026-12-21', 'via' => 'sign_up']);

    $this->get('/dashboard')->assertOk();
});

test('joining through an invitation records it too, in the team that invited them', function () {
    Notification::fake();
    $owner = User::factory()->create();
    $team = Organisation::factory()->create();
    $team->members()->attach($owner->id, ['role' => OrganisationRole::Owner]);
    app(InvitationService::class)->invite($team, $owner, 'alex@example.com', OrganisationRole::Developer);
    $link = null;
    Notification::assertSentOnDemand(OrganisationInvitationNotification::class, function ($notification) use (&$link) {
        $link = $notification->toMail(new AnonymousNotifiable)->actionUrl;

        return true;
    });
    $token = basename($link);

    $this->get(route('invitations.show', $token))->assertOk()->assertSee('name="terms_version" value="2026-12-21"', false);
    $this->post(route('invitations.register', $token), termsSignUp())->assertRedirect(route('dashboard'));

    expect(TermsAcceptance::sole()->user->email)->toBe('alex@example.com')
        ->and(AuditEvent::where('action', 'account.terms_accepted')->sole()->organisation_id)->toBe($team->id);
});

test('existing people are asked to accept before they carry on, then go back to the page they wanted', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/settings/account?from=email')->assertRedirect(route('terms.accept'));
    $this->get(route('terms.accept'))->assertOk()->assertSee('Please accept our terms')->assertSee('Last updated 21 December 2026');
    $this->post(route('terms.accept.store'), ['terms_version' => '2026-12-21'])->assertRedirect(url('/settings/account?from=email'));

    expect(TermsAcceptance::sole()->user_id)->toBe($user->id);
    $this->get('/settings/account')->assertOk();
    $this->get(route('terms.accept'))->assertRedirect(route('dashboard'));
});

test('a new version is asked for again, and the earlier acceptance is kept', function () {
    $user = User::factory()->create();
    TermsAcceptance::create(['user_id' => $user->id, 'version' => '2026-12-21', 'accepted_at' => now()]);
    config(['pilot.terms.version' => '2027-03-01']);

    $this->actingAs($user)->get('/dashboard')->assertRedirect(route('terms.accept'));
    $this->get(route('terms.accept'))->assertSee('Our terms have changed')->assertSee('Last updated 1 March 2027');
    $this->post(route('terms.accept.store'), ['terms_version' => '2027-03-01'])->assertRedirect(url('/dashboard'));

    expect($user->id)->toBe(TermsAcceptance::where('version', '2026-12-21')->sole()->user_id)
        ->and(TermsAcceptance::count())->toBe(2);
});

test('a version that changed while the page was open is never recorded as accepted', function () {
    $this->post('/register', termsSignUp(['terms_version' => '2026-01-01']))->assertRedirect();
    expect(TermsAcceptance::count())->toBe(0);

    $this->get('/dashboard')->assertRedirect(route('terms.accept'));
    $this->post(route('terms.accept.store'), ['terms_version' => '2026-01-01'])
        ->assertRedirect(route('terms.accept'))->assertSessionHas('error');
    $this->post(route('terms.accept.store'))->assertSessionHasErrors('terms_version');

    expect(TermsAcceptance::count())->toBe(0);
});

test('nothing can be changed before accepting, but the terms, privacy page and signing out still work', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $this->post(route('teams.store'), ['name' => 'Sneaky'])->assertRedirect(route('terms.accept'));
    expect(Organisation::where('name', 'Sneaky')->exists())->toBeFalse();

    // Background updates from a page that was already open don't become the page to return to.
    $this->getJson('/dashboard')->assertForbidden()->assertJsonPath('message', fn ($message) => str_contains($message, 'terms'));
    $this->get('/dashboard', ['X-Requested-With' => 'XMLHttpRequest'])->assertForbidden();
    expect(session()->has('terms.return_to'))->toBeFalse();

    $this->get('/terms')->assertOk();
    $this->get('/privacy')->assertOk();
    $this->post('/logout');
    $this->assertGuest();
});

test('a team that requires two-factor authentication doesn\'t get in the way of accepting', function () {
    $user = User::factory()->create();
    $team = Organisation::factory()->create(['two_factor_required_at' => now()]);
    $team->members()->attach($user->id, ['role' => OrganisationRole::Developer]);

    $this->actingAs($user)->get(route('terms.accept'))->assertOk();
    $this->post(route('terms.accept.store'), ['terms_version' => '2026-12-21'])->assertRedirect(route('dashboard'));
    $this->get('/dashboard')->assertRedirect(route('settings.two-factor.setup'));
});

test('an install that doesn\'t require terms asks for nothing and records nothing', function () {
    config(['pilot.terms.required' => false]);

    $this->get('/register')->assertOk()->assertDontSee('terms_version')->assertDontSee('you accept the');
    $this->post('/register', termsSignUp())->assertRedirect();
    $this->get('/dashboard')->assertOk();
    $this->get(route('terms.accept'))->assertRedirect(route('dashboard'));

    expect(TermsAcceptance::count())->toBe(0);
});

test('the personal data export lists what someone accepted, and nobody else\'s', function () {
    [$user, $other] = User::factory()->count(2)->create();
    TermsAcceptance::create(['user_id' => $user->id, 'version' => '2026-12-21', 'accepted_at' => '2026-12-28 10:00:00']);
    TermsAcceptance::create(['user_id' => $other->id, 'version' => '2026-01-01', 'accepted_at' => now()]);

    expect(app(PersonalDataExport::class)->build($user)['terms_accepted'])
        ->toBe([['version' => '2026-12-21', 'accepted_at' => '2026-12-28T10:00:00+00:00']]);
});
