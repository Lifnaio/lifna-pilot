<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\SupportRequest;
use App\Models\User;
use App\Notifications\SupportRequestNotification;
use App\Services\Support\HelpGuides;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

function supportMember(string $team = 'Vintage Saga', string $email = 'sam@example.com'): array
{
    $user = User::factory()->create(['name' => 'Sam Taylor', 'email' => $email]);
    $organisation = Organisation::factory()->create(['name' => $team]);
    $organisation->members()->attach($user->id, ['role' => OrganisationRole::Developer]);

    return [$user, $organisation];
}

function supportMessage(array $overrides = []): array
{
    return [
        'topic' => 'problem',
        'subject' => 'Plan approval button does nothing',
        'body' => "I choose Approve plan and nothing happens.\n\nIt started this morning.",
        ...$overrides,
    ];
}

beforeEach(function () {
    config(['pilot.support.email' => 'support@pilot.test']);
    Notification::fake();
});

test('guests are sent to sign in for help and support', function (string $url) {
    $this->get($url)->assertRedirect('/login');
})->with(['/help', '/help/getting-started', '/support']);

test('the help page lists every guide and links to contact support', function () {
    [$user] = supportMember();

    $response = $this->actingAs($user)->get('/help')->assertOk()->assertSee('Start here')->assertSee('Search the guides');

    foreach (app(HelpGuides::class)->all() as $slug => $guide) {
        $response->assertSee($guide['title'])->assertSee(route('help.show', $slug), false);
    }
    $response->assertSee(route('support.create'), false);
});

test('every guide opens', function (string $slug) {
    [$user] = supportMember();

    $this->actingAs($user)->get(route('help.show', $slug))
        ->assertOk()
        ->assertSee('data-help-guide="'.$slug.'"', false)
        ->assertSee(app(HelpGuides::class)->find($slug)['title']);
})->with(fn () => array_keys(app(HelpGuides::class)->all()));

test('searching the guides looks in their text and says when nothing matches', function () {
    [$user] = supportMember();

    $this->actingAs($user)->get('/help?q=composer.lock')->assertOk()->assertSee('1 guide mentions')
        ->assertSee(route('help.show', 'pull-requests'), false)->assertDontSee(route('help.show', 'jira'), false);
    $this->actingAs($user)->get('/help?q='.urlencode('<b>zebra'))->assertOk()->assertSee('No guide mentions')
        ->assertSee('&lt;b&gt;zebra', false)->assertDontSee('<b>zebra', false);
});

test('a guide lists its sections and the guides either side', function () {
    [$user] = supportMember();

    $this->actingAs($user)->get(route('help.show', 'testing'))->assertOk()
        ->assertSee('href="#section-record-a-pass-or-a-fail"', false)->assertSee('id="section-record-a-pass-or-a-fail"', false)
        ->assertSeeInOrder(['Previous', 'Pull requests and follow-ups', 'Next', 'Preview sites']);
    $this->actingAs($user)->get(route('help.show', 'getting-started'))->assertDontSee('>Previous<', false)->assertSee('Next');
});

test('the guides never send people to places the app no longer has', function (string $slug) {
    [$user] = supportMember();

    $this->actingAs($user)->get(route('help.show', $slug))->assertDontSee('Repository groups')
        ->assertDontSee('coming soon')->assertDontSee('Team →', false)->assertDontSee('Hosting</strong> in the sidebar', false);
})->with(fn () => array_keys(app(HelpGuides::class)->all()));

test('guides show live settings such as roles and the pickup label', function () {
    [$user] = supportMember();
    config(['pilot.jira.pickup_label' => 'ready-for-pilot']);

    $this->actingAs($user)->get(route('help.show', 'getting-started'))->assertSee('Create tasks and chat with the agent');
    $this->actingAs($user)->get(route('help.show', 'jira'))->assertSee('ready-for-pilot')->assertSee('Triage support');
});

test('an unknown guide is not found', function () {
    [$user] = supportMember();

    $this->actingAs($user)->get('/help/not-a-guide')->assertNotFound();
});

test('the sidebar links to help and support', function () {
    [$user] = supportMember();

    $this->actingAs($user)->get('/dashboard')->assertOk()->assertSee(route('help.index'), false);
});

test('sending a message saves it, audits it and emails support with the sender as reply-to', function () {
    [$user, $organisation] = supportMember();

    $this->actingAs($user)
        ->post('/support', supportMessage(['page_url' => config('app.url').'/projects/1']))
        ->assertRedirect(route('support.create'))
        ->assertSessionHas('status');

    $request = SupportRequest::sole();
    expect($request->organisation_id)->toBe($organisation->id)
        ->and($request->user_id)->toBe($user->id)
        ->and($request->topic)->toBe('problem')
        ->and($request->page_url)->toBe(config('app.url').'/projects/1')
        ->and($request->emailed_at)->not->toBeNull();

    $event = AuditEvent::where('action', 'support.requested')->sole();
    expect($event->organisation_id)->toBe($organisation->id)
        ->and($event->actor_id)->toBe($user->id)
        ->and($event->metadata)->toEqual(['topic' => 'problem']);

    Notification::assertSentOnDemand(SupportRequestNotification::class, function ($notification, $channels, AnonymousNotifiable $notifiable) use ($request) {
        $mail = $notification->toMail($notifiable);

        return $notifiable->routes['mail'] === 'support@pilot.test'
            && $notification->request->is($request)
            && $mail->replyTo === [['sam@example.com', 'Sam Taylor']]
            && str_contains($mail->subject, 'Plan approval button does nothing');
    });
});

test('the support email names the team and keeps the sender\'s paragraphs', function () {
    [$user, $organisation] = supportMember();
    $request = SupportRequest::factory()->for($organisation)->for($user)->create(supportMessage());

    $mail = (new SupportRequestNotification($request))->toMail(new AnonymousNotifiable);

    expect($mail->subject)->toBe("[Pilot support #{$request->id}] Plan approval button does nothing")
        ->and($mail->introLines)->toContain('From Sam Taylor (sam@example.com) in Vintage Saga.')
        ->toContain('Topic: Something isn\'t working')
        ->toContain('I choose Approve plan and nothing happens.')
        ->toContain('It started this morning.');
});

test('links to other sites are not kept as the page a message came from', function () {
    [$user] = supportMember();

    $this->actingAs($user)->post('/support', supportMessage(['page_url' => 'https://evil.example/phish']));

    expect(SupportRequest::sole()->page_url)->toBeNull();
});

test('a message is validated', function (array $overrides, string $field) {
    [$user] = supportMember();

    $this->actingAs($user)->post('/support', supportMessage($overrides))->assertSessionHasErrors($field);

    expect(SupportRequest::count())->toBe(0);
    Notification::assertNothingSent();
})->with([
    'unknown topic' => [['topic' => 'refund-me'], 'topic'],
    'no subject' => [['subject' => ''], 'subject'],
    'long subject' => [['subject' => str_repeat('a', 151)], 'subject'],
    'no message' => [['body' => ''], 'body'],
    'long message' => [['body' => str_repeat('a', 5001)], 'body'],
]);

test('when the email fails the message is still saved and the person is told', function () {
    [$user] = supportMember();
    Notification::shouldReceive('route')->andThrow(new RuntimeException('SMTP is down'));

    $this->actingAs($user)->post('/support', supportMessage())
        ->assertRedirect(route('support.create'))
        ->assertSessionHas('error');

    expect(SupportRequest::sole()->emailed_at)->toBeNull();
});

test('without a support address the form is hidden and sending is refused', function () {
    config(['pilot.support.email' => null]);
    [$user] = supportMember();

    $this->actingAs($user)->get('/support')->assertOk()->assertSee('Support isn\'t set up here yet')->assertDontSee('Send message');
    $this->actingAs($user)->get('/help')->assertDontSee(route('support.create'), false);
    $this->actingAs($user)->post('/support', supportMessage())->assertNotFound();

    expect(SupportRequest::count())->toBe(0);
});

test('a message is sent from the team the person is working in', function () {
    [$user] = supportMember();
    $other = Organisation::factory()->create(['name' => 'Second Team']);
    $other->members()->attach($user->id, ['role' => OrganisationRole::Viewer]);

    $this->actingAs($user)->post(route('organisations.switch', $other));
    $this->actingAs($user)->post('/support', supportMessage());

    expect(SupportRequest::sole()->organisation_id)->toBe($other->id);
});

test('people only see their own recent messages from the team they are in, never another team\'s', function () {
    [$user, $organisation] = supportMember();
    [$stranger, $otherTeam] = supportMember('Other Agency', 'alex@example.com');
    $teammate = User::factory()->create();
    $organisation->members()->attach($teammate->id, ['role' => OrganisationRole::Owner]);

    SupportRequest::factory()->for($organisation)->for($user)->create(['subject' => 'My own question']);
    SupportRequest::factory()->for($organisation)->for($teammate)->create(['subject' => 'A teammate\'s question']);
    SupportRequest::factory()->for($otherTeam)->for($stranger)->create(['subject' => 'Another team\'s question']);
    SupportRequest::factory()->for($otherTeam)->for($user)->create(['subject' => 'Sent from a team I left']);

    $this->actingAs($user)->get('/support')
        ->assertOk()
        ->assertSee('My own question')
        ->assertDontSee('A teammate&#039;s question', false)
        ->assertDontSee('Another team&#039;s question', false)
        ->assertDontSee('Sent from a team I left');
});

test('sending is rate limited', function () {
    [$user] = supportMember();

    foreach (range(1, 5) as $i) {
        $this->actingAs($user)->post('/support', supportMessage())->assertRedirect();
    }

    $this->actingAs($user)->post('/support', supportMessage())->assertStatus(429);
});

test('the privacy page explains what happens to support messages', function () {
    $this->get('/privacy')->assertOk()->assertSee('Support messages');
});

test('on a hosted install the help page offers the operator\'s own support team', function () {
    config(['pilot.privacy.operator' => 'Lifna']);
    [$user] = supportMember();

    $this->actingAs($user)->get('/help')
        ->assertOk()
        ->assertSee('Contact Lifna support')
        ->assertSee('Send the Lifna support team a message')
        ->assertDontSee('whoever runs this Pilot installation');
    $this->actingAs($user)->get(route('help.show', 'getting-started'))->assertSee('Contact Lifna support');
    $this->actingAs($user)->get('/support')->assertSee('Contact Lifna support')->assertSee('Send message');
});

test('a hosted install without a support address never tells people to ask whoever runs it', function () {
    config(['pilot.privacy.operator' => 'Lifna', 'pilot.support.email' => null]);
    [$user] = supportMember();

    $this->actingAs($user)->get('/help')
        ->assertOk()
        ->assertSee('Lifna support can&#039;t take messages from Pilot just yet', false)
        ->assertDontSee('whoever runs this Pilot installation')
        ->assertDontSee('hasn&#039;t set up a support address', false);
    $this->actingAs($user)->get('/support')->assertOk()->assertDontSee('Send message')->assertDontSee('Your team&#039;s owner or admin will know who runs it', false);
});

test('a self-hosted install without an operator keeps the generic wording', function () {
    config(['pilot.privacy.operator' => null, 'pilot.support.email' => null]);
    [$user] = supportMember();

    $this->actingAs($user)->get('/help')->assertSee('Ask whoever runs this Pilot installation for help.');
});
