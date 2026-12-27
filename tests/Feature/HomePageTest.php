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
        ->assertSee('From ticket to reviewed pull request, with your team deciding each step.')
        ->assertSee('How a task moves')
        ->assertSee('What works today, and what is next')
        ->assertSee('Managed by Lifna, or self-hosted by you')
        ->assertSee('href="https://lifna.io/managed-or-self-hosted/"', false)
        ->assertSee(route('register'), false)
        ->assertSee(route('login'), false);
});

// Self-hosting stays In development until the install is documented and verified.
test('the landing page never sells self-hosting as ready', function () {
    $this->get('/')
        ->assertOk()
        ->assertSee('Self-hosted by you')
        ->assertSee('In development');
});

// Search engines cut titles at about 60 characters and descriptions at about 160.
test('the marketing pages keep titles and descriptions within search result limits', function () {
    config(['pilot.billing.enabled' => true]);

    foreach (['/', '/pricing'] as $path) {
        $html = $this->get($path)->assertOk()->getContent();

        preg_match('/<title>(.*?)<\/title>/s', $html, $title);
        preg_match('/<meta name="description" content="([^"]*)"/', $html, $description);

        expect(mb_strlen(html_entity_decode($title[1])))->toBeLessThanOrEqual(60, $path)
            ->and(mb_strlen(html_entity_decode($description[1])))->toBeLessThanOrEqual(160, $path)
            ->and($html)->toContain('<meta name="twitter:card" content="summary">')
            ->and($html)->toContain('<link rel="canonical"');
    }
});

test('the landing page describes Pilot as free software to search engines', function () {
    $this->get('/')
        ->assertOk()
        ->assertSee('"@type":"SoftwareApplication"', false)
        ->assertSee('"offers":{"@type":"Offer","price":0,"priceCurrency":"GBP"}', false);
});

test('the pricing page names no hard-coded host and links Self-host to the landing page', function () {
    config(['pilot.billing.enabled' => true]);

    $this->get('/pricing')
        ->assertOk()
        ->assertDontSee('pilot.lifna.io/pricing')
        ->assertSee('href="'.route('home').'#self-host"', false);
});

// Chris, 21 Dec 2026: say plainly how ready self-hosting is.
test('the marketing pages say self-hosting is for evaluation until the install guide is ready', function () {
    config(['pilot.billing.enabled' => true]);

    $this->get('/')->assertOk()->assertSee('production install guide is in development');
    $this->get('/pricing')->assertOk()->assertSee('we do not yet recommend self-hosting for production');
});

// Chris, 21 Dec 2026: the site needs prices, so the landing page shows the plans, not only the pricing page.
test('with billing on, the landing page shows the plans and prices', function () {
    config(['pilot.billing.enabled' => true]);

    $this->get('/')
        ->assertOk()
        ->assertSee('Plans and prices')
        ->assertSee('£15')
        ->assertSee('Go-live offer, then £20 a seat a month')
        ->assertSee('3 active repositories')
        ->assertSee('href="#plans"', false);
});

// The feature list must match what this release does (release readiness, 21 Dec 2026).
test('the landing page describes multi-repository work, ticket suggestions and testing as shipped', function () {
    $this->get('/')
        ->assertOk()
        ->assertSee('then a pull request in each repository that needs a change, in merge order')
        ->assertDontSee('Changes in every repository come later')
        ->assertSee('Testing in Pilot')
        ->assertDontSee('optionally required before merge')
        ->assertSee('when you ask, resolves merge conflicts on GitHub');
});

// Chris, 21 Dec 2026: official marks from lifna-ui's brand-logo component, never local copies.
test('the landing page shows the official marks of the services it names', function () {
    $html = $this->get('/')->assertOk()->getContent();

    foreach (['github', 'gitlab', 'jira', 'drupal'] as $brand) {
        expect($html)->toContain('data-brand-logo="'.$brand.'"');
    }
});

// Chris, 23 Dec 2026: visitors couldn't tell how to move between the walkthrough's steps.
test('each walkthrough can be stepped through by hand', function () {
    $html = $this->get('/')->assertOk()->getContent();
    $page = new DOMXPath(tap(new DOMDocument, fn (DOMDocument $document) => @$document->loadHTML('<?xml encoding="UTF-8">'.$html)));
    $walkthroughs = $page->query('//*[@data-walkthrough]');

    expect($walkthroughs)->toHaveCount(2);

    foreach ($walkthroughs as $walkthrough) {
        $steps = iterator_to_array($page->query('.//*[@data-step-button]', $walkthrough));
        $names = array_map(fn (DOMElement $step) => $step->getAttribute('aria-label'), $steps);
        $previous = $page->query('.//*[@data-previous]', $walkthrough)->item(0);

        expect($steps)->toHaveCount(5)
            ->and($names[1])->toBe('Step 2, Plan: Write a plan')
            ->and(array_unique($names))->toHaveCount(5)
            ->and($page->query('.//*[@data-step-button][@aria-current="step"]', $walkthrough))->toHaveCount(1)
            ->and($steps[0]->getAttribute('aria-current'))->toBe('step')
            ->and(trim($previous->textContent))->toBe('Previous')
            ->and($previous->getAttribute('aria-disabled'))->toBe('true')
            ->and(trim($page->query('.//*[@data-next]', $walkthrough)->item(0)->textContent))->toBe('Next step')
            ->and($page->query('.//*[@data-play]', $walkthrough)->item(0)->getAttribute('aria-label'))->toBe('Pause walkthrough')
            ->and($page->query('.//*[@role="status"][@data-announce]', $walkthrough))->toHaveCount(1)
            // Announcing the steps themselves would talk over a screen reader every few seconds during autoplay.
            ->and($page->query('.//*[@aria-live]', $walkthrough))->toHaveCount(0)
            ->and($page->query('.//details//li', $walkthrough))->toHaveCount(5);
    }
});

// Chris, 26 Dec 2026: Security in the header led to lifna.io, which confused people. Connections and Workflows replace it.
test('every link in the marketing header stays on Pilot and lands on a section that exists', function () {
    config(['pilot.billing.enabled' => true]);
    $page = fn (string $path) => new DOMXPath(tap(new DOMDocument, fn (DOMDocument $document) => @$document->loadHTML('<?xml encoding="UTF-8">'.$this->get($path)->assertOk()->getContent())));
    $home = $page('/');

    foreach (['/' => $home, '/pricing' => $page('/pricing')] as $xpath) {
        $links = collect(iterator_to_array($xpath->query('//nav[@aria-label="Main"]//ul//a')))->mapWithKeys(fn (DOMElement $a) => [trim($a->textContent) => $a->getAttribute('href')]);

        expect($links->keys()->all())->toBe(['How it works', 'Connections', 'Workflows', 'Teams', 'Self-host', 'Pricing']);

        foreach ($links as $href) {
            [$url, $section] = [...explode('#', $href, 2), null];
            expect(in_array($url, ['', route('home'), route('pricing')], true))->toBeTrue($href);
            if ($section) {
                expect($home->query("//section[@id='{$section}']"))->toHaveCount(1, $href);
            }
        }
    }
});

test('the landing page lists the connections, and doesn\'t offer Figma as ready before Figma approves the app', function () {
    $html = $this->get('/')->assertOk()->assertSeeInOrder(['Connects to the tools you already use', 'GitHub', 'GitLab', 'Jira', 'Figma', 'Hosting', 'Logz.io', 'Workflows that match how your team works', 'Start from a template', 'Investigation only'])->getContent();

    expect(preg_match('/<span>Figma<\/span>.*?data-status="(\w+)"/s', $html, $status))->toBe(1)
        ->and($status[1])->toBe('development');
});

test('signed-in people go straight to their dashboard', function () {
    $this->actingAs(User::factory()->create())->get('/')->assertRedirect(route('dashboard'));
});

test('the landing page links to pricing when billing is on', function () {
    config(['pilot.billing.enabled' => true]);

    $this->get('/')
        ->assertOk()
        ->assertSee('href="'.route('pricing').'"', false)
        ->assertSee('Starter is free for 3 active repositories, 3 people and 25 tasks a month.');
});

test('the pricing page shows the plans from the billing config', function () {
    config(['pilot.billing.enabled' => true, 'pilot.billing.launch_offer.percent' => 0, 'pilot.billing.seat_price.monthly' => 18, 'pilot.billing.starter.tasks_per_month' => 40, 'pilot.billing.starter.active_repositories' => 4]);

    $this->get('/pricing')
        ->assertOk()
        ->assertSee('Free')
        ->assertSee('£18')
        ->assertSee('40 new tasks a month')
        ->assertSee('4 active repositories')
        ->assertSee('Workflow builder and automated security updates')
        ->assertSee('Unlimited active repositories and tasks')
        ->assertDontSee('repository group')
        ->assertSee('Reviewers and viewers are free')
        ->assertSee(route('register', ['account' => 'team']), false);
});

test('a self-hosted install without billing shows no prices', function () {
    config(['pilot.billing.enabled' => false]);

    $this->get('/')
        ->assertOk()
        ->assertDontSee('£')
        ->assertDontSee('/pricing', false)
        ->assertSee('Open source under the Apache-2.0 licence.');

    $this->get('/pricing')->assertNotFound();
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
