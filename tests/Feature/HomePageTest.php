<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\User;
use App\Notifications\OrganisationInvitationNotification;
use App\Services\InvitationService;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

function signUp(array $overrides = []): TestResponse
{
    return test()->post('/register', [
        'name' => 'Ada Lovelace',
        'email' => 'ada@example.com',
        'password' => 'correct horse battery',
        'password_confirmation' => 'correct horse battery',
        ...$overrides,
    ]);
}

test('signed-out visitors see the Pilot landing page', function () {
    $this->get('/')
        ->assertOk()
        ->assertSee('Turn tickets into pull requests')
        ->assertSee('How it works')
        ->assertSee('Pick up Jira and GitHub tickets')
        ->assertSee('Question cards')
        ->assertSee('Pull request follow-up')
        ->assertSee('AI spend you can see')
        ->assertSee(route('register'), false)
        ->assertSee(route('login'), false);
});

test('signed-in people go straight to their dashboard', function () {
    $this->actingAs(User::factory()->create())->get('/')->assertRedirect(route('dashboard'));
});

test('the landing page shows the plans when billing is on', function () {
    config(['pilot.billing.enabled' => true]);

    $this->get('/')
        ->assertOk()
        ->assertSee('id="pricing"', false)
        ->assertSee('Free')
        ->assertSee('£15')
        ->assertSee('£12 a seat a month, paid yearly')
        ->assertSee('25 new tasks a month')
        ->assertSee('Reviewers and viewers are free')
        ->assertSee(route('register', ['account' => 'team']), false);
});

test('a self-hosted install without billing shows no prices', function () {
    config(['pilot.billing.enabled' => false]);

    $this->get('/')
        ->assertOk()
        ->assertDontSee('id="pricing"', false)
        ->assertDontSee('£15')
        ->assertSee('Open source under the Apache-2.0 licence.');
});

test('the sign-up form offers a personal account or a team, and the pricing link picks the team', function () {
    $personal = $this->get('/register')
        ->assertOk()
        ->assertSee('Just me')
        ->assertSee('A team')
        ->assertSee('Team name')
        ->getContent();
    expect($personal)->toMatch('/id="account_personal"\s+name="account_type" value="personal" checked/');

    expect($this->get('/register?account=team')->getContent())
        ->toMatch('/id="account_team"\s+name="account_type" value="team" checked/');
});

test('signing up as a team creates the team with the new person as owner and no personal workspace', function () {
    signUp(['account_type' => 'team', 'team_name' => '  Vintage Saga  '])->assertRedirect('/dashboard');

    $user = User::where('email', 'ada@example.com')->sole();
    $team = $user->organisations()->sole();

    $this->assertAuthenticatedAs($user);
    expect($team->personal)->toBeFalse()
        ->and($team->name)->toBe('Vintage Saga')
        ->and($team->roleOf($user))->toBe(OrganisationRole::Owner)
        ->and(AuditEvent::where('organisation_id', $team->id)->where('action', 'organisation.created')->exists())->toBeTrue();

    $this->get('/dashboard')->assertOk()->assertSee('Vintage Saga');
});

test('signing up as a team needs a team name', function () {
    signUp(['account_type' => 'team', 'team_name' => ''])->assertSessionHasErrors('team_name');

    expect(User::count())->toBe(0)
        ->and(Organisation::count())->toBe(0);
});

test('a personal sign-up ignores any team name it is sent', function () {
    signUp(['account_type' => 'personal', 'team_name' => 'Ignored'])->assertRedirect('/dashboard');

    $organisation = User::where('email', 'ada@example.com')->sole()->organisations()->sole();
    expect($organisation->personal)->toBeTrue()
        ->and($organisation->name)->toBe('Ada Lovelace');
});

test('an unknown account type is refused', function () {
    signUp(['account_type' => 'agency'])->assertSessionHasErrors('account_type');

    expect(User::count())->toBe(0);
});

test('two teams can sign up with the same name and stay separate', function () {
    signUp(['account_type' => 'team', 'team_name' => 'Acme']);
    $this->post('/logout');
    signUp(['email' => 'grace@example.com', 'account_type' => 'team', 'team_name' => 'Acme']);

    $ada = User::where('email', 'ada@example.com')->sole();
    $grace = User::where('email', 'grace@example.com')->sole();

    expect($ada->organisations()->sole()->isNot($grace->organisations()->sole()))->toBeTrue()
        ->and($ada->organisations()->sole()->members()->pluck('users.id')->all())->toBe([$ada->id])
        ->and($grace->organisations()->sole()->slug)->toBe('acme-2');
});

test('someone joining through an invitation still gets no workspace of their own', function () {
    Notification::fake();
    $owner = User::factory()->create();
    $team = Organisation::factory()->create();
    $team->members()->attach($owner->id, ['role' => OrganisationRole::Owner]);
    app(InvitationService::class)->invite($team, $owner, 'new@example.com', OrganisationRole::Developer);

    $link = null;
    Notification::assertSentTo(new AnonymousNotifiable, OrganisationInvitationNotification::class, function ($n) use (&$link) {
        $link = parse_url($n->url(), PHP_URL_PATH);

        return true;
    });

    $this->post($link.'/register', [
        'name' => 'New Person',
        'password' => 'a-long-enough-password',
        'password_confirmation' => 'a-long-enough-password',
        'account_type' => 'team',
        'team_name' => 'Sneaky',
    ]);

    $user = User::where('email', 'new@example.com')->sole();
    expect($user->organisations()->pluck('organisations.id')->all())->toBe([$team->id])
        ->and(Organisation::where('name', 'Sneaky')->exists())->toBeFalse();
});
