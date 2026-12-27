<?php

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Services\Billing\Billing;
use App\Services\Billing\LaunchOffer;

beforeEach(function () {
    config([
        'pilot.billing.enabled' => true,
        'pilot.billing.trial_days' => 14,
        'pilot.billing.prices' => ['monthly' => 'price_monthly', 'yearly' => 'price_yearly'],
        'pilot.billing.launch_offer' => ['percent' => 25, 'months' => 12, 'ends_on' => '2027-03-31'],
    ]);
    $this->travelTo('2027-01-10 12:00:00');
});

function trialTeam(OrganisationRole $role = OrganisationRole::Owner): array
{
    $user = User::factory()->create();
    $team = Organisation::factory()->create();
    $team->members()->attach($user->id, ['role' => $role]);

    return [$team, $user];
}

function trialSubscribe(Organisation $team, string $status = 'active'): void
{
    $team->subscriptions()->create([
        'type' => Billing::SUBSCRIPTION, 'stripe_id' => 'sub_'.Str::random(10), 'stripe_status' => $status,
        'stripe_price' => 'price_monthly', 'quantity' => 1, 'ends_at' => $status === 'canceled' ? now()->subDay() : null,
    ]);
}

test('an owner starts one 14 day trial from the reminder, and it lifts the limits to the end of the last day', function () {
    [$team, $owner] = trialTeam();
    $billing = app(Billing::class);

    $this->actingAs($owner)->get('/dashboard')->assertSee('Start 14 day free trial');
    $this->from('/dashboard')->post('/settings/billing/trial')->assertRedirect('/dashboard')->assertSessionHas('status');
    $this->post('/settings/billing/trial')->assertRedirect(route('settings.billing'))->assertSessionHas('error');

    $team->refresh();
    expect($team->trial_ends_at->toDateString())->toBe('2027-01-24')
        ->and($billing->limited($team))->toBeFalse()
        ->and($team->auditEvents()->where('action', 'billing.trial_started')->count())->toBe(1);

    $this->travelTo('2027-01-24 23:00:00');
    expect($billing->limited($team))->toBeFalse();

    $this->travelTo('2027-01-25 00:00:01');
    expect($billing->limited($team))->toBeTrue()
        ->and($billing->canStartTrial($team))->toBeFalse();
});

test('only owners can start a trial, and only for their own team', function (OrganisationRole $role) {
    [$team, $member] = trialTeam($role);
    [$other] = trialTeam();

    $this->actingAs($member)->get('/dashboard')->assertDontSee('data-start-trial', false);
    $this->post('/settings/billing/trial')->assertForbidden();

    expect($team->fresh()->trial_ends_at)->toBeNull()
        ->and($other->fresh()->trial_ends_at)->toBeNull();
})->with([OrganisationRole::Admin, OrganisationRole::Developer, OrganisationRole::Reviewer, OrganisationRole::Viewer]);

test('starting a trial leaves the owner\'s other teams alone', function () {
    [$team, $owner] = trialTeam();
    [$other] = trialTeam();

    $this->actingAs($owner)->post('/settings/billing/trial');

    expect($team->fresh()->trial_ends_at)->not->toBeNull()
        ->and($other->fresh()->trial_ends_at)->toBeNull();
});

test('a team that has had the Team plan, or an install with trials or billing off, is not offered one', function (Closure $arrange, int $status) {
    [$team, $owner] = trialTeam();
    $arrange($team);

    $this->actingAs($owner)->get('/dashboard')->assertDontSee('data-start-trial', false);
    $this->post('/settings/billing/trial')->assertStatus($status);

    expect($team->fresh()->trial_ends_at)->toBeNull();
})->with([
    'paying' => [fn (Organisation $team) => trialSubscribe($team), 302],
    'cancelled' => [fn (Organisation $team) => trialSubscribe($team, 'canceled'), 302],
    'given a free plan before' => [fn (Organisation $team) => $team->forceFill(['free_plan_granted_at' => now()->subMonth(), 'free_plan_ends_at' => now()->subDay()])->save(), 302],
    'trials off' => [fn () => config(['pilot.billing.trial_days' => 0]), 302],
    'billing off' => [fn () => config(['pilot.billing.enabled' => false]), 404],
]);

test('owners are told when the trial ends until they choose, and asked again once it has if they did not', function () {
    [, $owner] = trialTeam();
    $this->actingAs($owner)->post('/settings/billing/trial');

    $this->get('/dashboard')->assertSee('data-choose-plan', false)->assertSee('free until 24 January 2027')->assertDontSee('data-start-trial', false);
    $this->get('/settings/billing')->assertSee('Move to Starter when it ends')->assertSee('Choose monthly')->assertDontSee('Stay on Starter</', false);

    $this->travelTo('2027-01-25 09:00:00');
    $this->get('/dashboard')->assertSee('trial ended on 24 January 2027');
});

test('choosing Starter during the trial keeps the trial running and stops the reminder', function () {
    [$team, $owner] = trialTeam();
    $this->actingAs($owner)->post('/settings/billing/trial');
    $this->post('/settings/billing/starter')->assertSessionHas('status', fn (string $status) => str_contains($status, 'when the trial ends on 24 January 2027'));

    expect(app(Billing::class)->limited($team->fresh()))->toBeFalse();
    $this->get('/dashboard')->assertDontSee('data-choose-plan', false);

    $this->travelTo('2027-01-25 09:00:00');
    $this->get('/dashboard')->assertDontSee('data-choose-plan', false);
});

test('a team that stayed on Starter can still try the Team plan, and is asked again about what follows', function () {
    [$team, $owner] = trialTeam();
    $this->actingAs($owner)->post('/settings/billing/starter');
    $this->get('/settings/billing')->assertSee('data-start-trial', false);
    $this->post('/settings/billing/trial');

    expect(app(Billing::class)->needsPlanChoice($team->fresh()))->toBeTrue();
});

test('a team on trial can reach checkout, and still has the go-live offer', function () {
    [$team, $owner] = trialTeam();
    config(['pilot.billing.prices.monthly' => null]);
    $this->actingAs($owner)->post('/settings/billing/trial');

    // Past the "already on the Team plan" check, and stopped only because this test has no price set.
    $this->post('/settings/billing/checkout', ['interval' => 'monthly'])->assertSessionHas('error', 'Paid plans aren\'t set up on this installation yet.');
    expect(app(LaunchOffer::class)->availableTo($team->fresh()))->toBeTrue();
});

test('after a trial everything stays, and its tasks do not use up the Starter allowance', function () {
    config(['pilot.billing.starter.tasks_per_month' => 2]);
    [$team, $owner] = trialTeam();
    $this->actingAs($owner)->post('/settings/billing/trial');
    $project = Project::factory()->for($team)->create();
    ProjectRepository::factory()->count(4)->for($project)->create();
    Task::factory()->count(5)->for($project)->create();

    $this->travelTo('2027-01-25 09:00:00');
    $team->refresh();
    $billing = app(Billing::class);
    expect($billing->taskBlockReason($team))->toBeNull()
        ->and($billing->overLimits($team))->toBe(['4 active repositories (Starter includes 3)'])
        ->and($billing->repositoryBlockReason($team))->not->toBeNull();

    Task::factory()->count(2)->for($project)->create();
    expect($billing->taskBlockReason($team))->toContain('Starter tasks');
});

test('an owner who meets a limit can start the trial from the message', function () {
    config(['pilot.billing.starter.tasks_per_month' => 0]);
    [$team, $owner] = trialTeam();
    $team->forceFill(['starter_chosen_at' => now()])->save();

    $this->actingAs($owner)->get(route('tasks.create'))->assertOk()->assertSee('This needs the Team plan')->assertSee('data-start-trial', false);
});

test('the public pages offer the trial only while there is one', function () {
    $this->get('/pricing')->assertOk()->assertSee('Free for 14 days, no card needed')->assertSee('Try Team free')->assertSee('How does the free trial work?');
    $this->get('/terms')->assertOk()->assertSee('try Team free for 14 days');

    config(['pilot.billing.trial_days' => 0]);
    $this->get('/pricing')->assertOk()->assertDontSee('no card needed')->assertSee('Start a team');
    $this->get('/terms')->assertOk()->assertDontSee('try Team free');
});
