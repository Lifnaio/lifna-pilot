<?php

use App\Enums\OrganisationRole;
use App\Jobs\SyncBillingSeats;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Services\Billing\Billing;
use App\Services\Billing\PlanLimitReached;
use App\Services\OrganisationService;
use App\Services\Tasks\TaskService;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Laravel\Cashier\Subscription;

function billingOn(array $starter = []): void
{
    config([
        'pilot.billing.enabled' => true,
        'pilot.billing.prices' => ['monthly' => 'price_monthly', 'yearly' => 'price_yearly'],
        'pilot.billing.starter' => [...config('pilot.billing.starter'), ...$starter],
        'cashier.webhook.secret' => 'whsec_test',
    ]);
}

/** Routes are read once at boot, so the webhook only appears after billing is turned on and they are read again. */
function billingReloadRoutes(): void
{
    $router = app('router');
    $router->setRoutes(new RouteCollection);
    Route::middleware('web')->group(base_path('routes/web.php'));
    $router->getRoutes()->refreshNameLookups();
}

/** Connects repositories to the team, each in a new internal group so the count is the team's, not a group's. */
function billingRepositories(Organisation $team, int $count): void
{
    ProjectRepository::factory()->count($count)->for(Project::factory()->for($team))->create();
}

function billingTeam(OrganisationRole $role = OrganisationRole::Owner): array
{
    $user = User::factory()->create();
    $team = Organisation::factory()->create();
    $team->members()->attach($user->id, ['role' => $role]);

    return [$team, $user];
}

function billingSubscribe(Organisation $team, string $status = 'active', ?string $endsAt = null, int $quantity = 1): Subscription
{
    return $team->subscriptions()->create([
        'type' => Billing::SUBSCRIPTION,
        'stripe_id' => 'sub_'.Str::random(10),
        'stripe_status' => $status,
        'stripe_price' => 'price_monthly',
        'quantity' => $quantity,
        'ends_at' => $endsAt,
    ]);
}

function billingSignedWebhook(array $payload, string $secret = 'whsec_test'): array
{
    $body = json_encode($payload);
    $time = time();

    return [$body, ['Stripe-Signature' => "t={$time},v1=".hash_hmac('sha256', "{$time}.{$body}", $secret), 'Content-Type' => 'application/json']];
}

beforeEach(function () {
    config(['pilot.billing.enabled' => false]);
    Bus::fake([SyncBillingSeats::class]);
    Notification::fake();
});

test('billing is off by default, so a self-hosted install has no billing page, webhook or limits', function () {
    [$team, $owner] = billingTeam();
    Project::factory()->for($team)->create();

    $this->actingAs($owner)->get('/settings/billing')->assertNotFound();
    $this->get('/dashboard')->assertDontSee('Billing');
    $this->post('/stripe/webhook')->assertNotFound();

    billingRepositories($team, 5);
    expect(app(Billing::class)->repositoryBlockReason($team))->toBeNull();
});

test('owners see the billing page; admins and other teams cannot', function () {
    billingOn();
    [$team, $owner] = billingTeam();
    $admin = User::factory()->create();
    $team->members()->attach($admin->id, ['role' => OrganisationRole::Admin]);

    $this->actingAs($owner)->get('/settings/billing')
        ->assertOk()
        ->assertSee('Starter')
        ->assertSee('Tasks this month')
        ->assertSee('£15')
        ->assertSee('£12')
        ->assertSee('Reviewers and viewers are free');
    $this->get('/settings/members')->assertSee(route('settings.billing'));

    $this->actingAs($admin)->get('/settings/billing')->assertForbidden();
    $this->get('/settings/members')->assertDontSee(route('settings.billing'));
});

test('owners, admins and developers are paid seats; reviewers and viewers are free', function () {
    expect(OrganisationRole::Owner->isPaidSeat())->toBeTrue()
        ->and(OrganisationRole::Admin->isPaidSeat())->toBeTrue()
        ->and(OrganisationRole::Developer->isPaidSeat())->toBeTrue()
        ->and(OrganisationRole::Reviewer->isPaidSeat())->toBeFalse()
        ->and(OrganisationRole::Viewer->isPaidSeat())->toBeFalse();

    [$team] = billingTeam();
    foreach ([OrganisationRole::Developer, OrganisationRole::Reviewer, OrganisationRole::Viewer] as $role) {
        $team->members()->attach(User::factory()->create()->id, ['role' => $role]);
    }

    expect(app(Billing::class)->paidSeats($team))->toBe(2);
});

test('Starter allows three active repositories, counted across the whole team', function () {
    billingOn();
    [$team] = billingTeam();
    billingRepositories($team, 2);
    // Repositories in another internal group still count: groups are not a way round the limit.
    billingRepositories($team, 1);

    expect(fn () => app(Billing::class)->addingRepository($team, fn () => billingRepositories($team, 1)))
        ->toThrow(PlanLimitReached::class, 'Starter includes 3 active repositories. Remove one from Pilot, or move to the Team plan for unlimited repositories.');
    expect(app(Billing::class)->activeRepositories($team))->toBe(3);

    // Removing one from Pilot frees its place.
    ProjectRepository::query()->whereIn('project_id', $team->projects()->select('id'))->first()->delete();
    app(Billing::class)->addingRepository($team, fn () => billingRepositories($team, 1));
    expect(app(Billing::class)->activeRepositories($team))->toBe(3);
});

test('Starter stops new tasks at the monthly allowance, counting deleted ones', function () {
    Bus::fake();
    billingOn(['tasks_per_month' => 2]);
    [$team, $owner] = billingTeam();
    $project = Project::factory()->for($team)->create();
    Task::factory()->for($project)->create();
    Task::factory()->for($project)->create(['created_at' => now()->subMonthNoOverflow()]);
    Task::factory()->for($project)->create()->delete();

    expect(fn () => app(TaskService::class)->create($project, $owner, 'One more', 'Please', null))
        ->toThrow(PlanLimitReached::class, 'used its 2 Starter tasks');

    $this->actingAs($owner)->from(route('projects.tasks.create', $project))
        ->post(route('projects.tasks.store', $project), ['title' => 'One more', 'description' => 'Please'])
        ->assertSessionHas('error');

    expect(app(Billing::class)->taskBlockReason($team))->toContain('Starter tasks');
});

test('Starter allows three paid seats, counting invitations, but reviewers and viewers can always join', function () {
    billingOn();
    [$team, $owner] = billingTeam();
    $team->members()->attach(User::factory()->create()->id, ['role' => OrganisationRole::Developer]);

    $this->actingAs($owner)->post('/settings/invitations', ['email' => 'third@example.com', 'role' => 'developer'])->assertSessionHas('status');
    $this->post('/settings/invitations', ['email' => 'fourth@example.com', 'role' => 'developer'])
        ->assertSessionHas('error', 'Starter includes 3 owners, admins and developers. Reviewers and viewers are free, so you can still add people in those roles.')
        ->assertSessionHas('plan_limit', true);
    $this->post('/settings/invitations', ['email' => 'client@example.com', 'role' => 'reviewer'])->assertSessionHas('status');
    $this->post('/settings/invitations', ['email' => 'watcher@example.com', 'role' => 'viewer'])->assertSessionHas('status');

    // Sending the third person a new invitation replaces their old one, so it doesn't count twice.
    $this->post('/settings/invitations', ['email' => 'third@example.com', 'role' => 'admin'])->assertSessionHas('status');

    expect(OrganisationInvitation::pluck('email')->sort()->values()->all())->toBe(['client@example.com', 'third@example.com', 'watcher@example.com']);
});

test('promoting a reviewer to a paid role needs a free seat, but moving between paid roles does not', function () {
    billingOn(['paid_seats' => 2]);
    [$team, $owner] = billingTeam();
    $developer = User::factory()->create();
    $reviewer = User::factory()->create();
    $team->members()->attach($developer->id, ['role' => OrganisationRole::Developer]);
    $team->members()->attach($reviewer->id, ['role' => OrganisationRole::Reviewer]);
    $service = app(OrganisationService::class);

    expect(fn () => $service->changeRole($team, $owner, $reviewer, OrganisationRole::Developer))->toThrow(PlanLimitReached::class);

    $service->changeRole($team, $owner, $developer, OrganisationRole::Admin);
    expect($team->roleOf($developer))->toBe(OrganisationRole::Admin);
});

test('the Team plan lifts the Starter limits, and so does a payment Stripe is still retrying', function (string $status) {
    billingOn();
    [$team, $owner] = billingTeam();
    billingRepositories($team, 3);
    billingSubscribe($team, $status);

    app(Billing::class)->addingRepository($team, fn () => billingRepositories($team, 1));

    expect(app(Billing::class)->activeRepositories($team))->toBe(4);
    $this->actingAs($owner)->get('/settings/billing')->assertSee('Team plan')->assertSee('Manage cards, invoices and plan');
})->with(['active', 'trialing', 'past_due']);

test('a payment Stripe is retrying shows a warning to update the card', function () {
    billingOn();
    [$team, $owner] = billingTeam();
    billingSubscribe($team, 'past_due');

    $this->actingAs($owner)->get('/settings/billing')->assertSee('Your last payment failed');
});

test('a cancelled plan keeps its limits lifted until the period ends, then Starter applies and nothing is deleted', function () {
    billingOn();
    [$team, $owner] = billingTeam();
    billingRepositories($team, 5);
    $subscription = billingSubscribe($team, 'active', now()->addWeek()->toDateTimeString());

    $this->actingAs($owner)->get('/settings/billing')->assertSee('The Team plan ends on');
    expect(app(Billing::class)->limited($team))->toBeFalse();

    $subscription->update(['stripe_status' => 'canceled', 'ends_at' => now()->subDay()]);

    expect(app(Billing::class)->limited($team->fresh()))->toBeTrue()
        ->and(app(Billing::class)->activeRepositories($team))->toBe(5);
});

test('another team paying does not lift this team\'s limits', function () {
    billingOn();
    [$team, $owner] = billingTeam();
    [$other] = billingTeam();
    billingRepositories($team, 3);
    billingSubscribe($other);

    expect(app(Billing::class)->repositoryBlockReason($team))->not->toBeNull();
    expect(app(Billing::class)->limited($team))->toBeTrue()
        ->and(app(Billing::class)->limited($other))->toBeFalse();
});

test('choosing a plan sends the owner to Stripe checkout and records it', function () {
    billingOn();
    [$team, $owner] = billingTeam();
    $this->mock(Billing::class, function ($mock) use ($team) {
        $mock->makePartial();
        $mock->shouldReceive('checkoutUrl')->once()->withArgs(fn ($org, $user, $interval) => $org->is($team) && $interval === 'yearly')->andReturn('https://checkout.stripe.com/c/pay/cs_test');
    });

    $this->actingAs($owner)->post('/settings/billing/checkout', ['interval' => 'yearly'])
        ->assertRedirect('https://checkout.stripe.com/c/pay/cs_test');

    expect($team->auditEvents()->where('action', 'billing.checkout_started')->sole()->metadata)->toBe(['interval' => 'yearly']);
});

test('checkout refuses an unknown interval, a team already paying, and an install without prices', function () {
    billingOn();
    [$team, $owner] = billingTeam();

    $this->actingAs($owner)->post('/settings/billing/checkout', ['interval' => 'weekly'])->assertSessionHasErrors('interval');

    config(['pilot.billing.prices.monthly' => null]);
    $this->post('/settings/billing/checkout', ['interval' => 'monthly'])->assertSessionHas('error', 'Paid plans aren\'t set up on this installation yet.');

    billingSubscribe($team);
    $this->post('/settings/billing/checkout', ['interval' => 'yearly'])->assertSessionHas('status', 'This team is already on the Team plan.');
});

test('admins cannot start a checkout or open the billing portal', function () {
    billingOn();
    [$team, $admin] = billingTeam(OrganisationRole::Admin);
    $team->forceFill(['stripe_id' => 'cus_test'])->save();

    $this->actingAs($admin)->post('/settings/billing/checkout', ['interval' => 'monthly'])->assertForbidden();
    $this->post('/settings/billing/portal')->assertForbidden();
});

test('member changes update the seat count on the subscription', function () {
    [$team, $owner] = billingTeam();
    $team->update(['personal' => false]);
    $member = User::factory()->create();
    $service = app(OrganisationService::class);

    $service->addMember($team, $owner, $member, OrganisationRole::Developer);
    $service->changeRole($team, $owner, $member, OrganisationRole::Reviewer);
    $service->removeMember($team, $owner, $member);

    Bus::assertDispatchedAfterResponseTimes(SyncBillingSeats::class, 3);
});

test('syncing seats does nothing for a team without a subscription or with billing off', function () {
    [$team] = billingTeam();
    billingSubscribe($team, quantity: 5);

    app(Billing::class)->syncSeats($team);
    billingOn();
    [$unpaid] = billingTeam();
    app(Billing::class)->syncSeats($unpaid);

    expect($team->subscription()->quantity)->toBe(5);
});

test('the Stripe webhook needs billing on, a secret and a valid signature', function () {
    billingOn();
    config(['cashier.webhook.secret' => null]);
    billingReloadRoutes();
    $this->postJson('/stripe/webhook', ['type' => 'ping'])->assertNotFound();

    billingOn();
    billingReloadRoutes();
    [$body, $headers] = billingSignedWebhook(['type' => 'ping'], 'whsec_wrong');

    $this->call('POST', '/stripe/webhook', [], [], [], collect($headers)->mapWithKeys(fn ($v, $k) => ['HTTP_'.strtoupper(str_replace('-', '_', $k)) => $v])->all(), $body)
        ->assertForbidden();
});

test('a signed subscription webhook starts the Team plan and is recorded for that team only', function () {
    billingOn();
    billingReloadRoutes();
    [$team, $owner] = billingTeam();
    [$other] = billingTeam();
    $team->forceFill(['stripe_id' => 'cus_team'])->save();
    $other->forceFill(['stripe_id' => 'cus_other'])->save();

    [$body, $headers] = billingSignedWebhook([
        'id' => 'evt_1',
        'type' => 'customer.subscription.created',
        'data' => ['object' => [
            'id' => 'sub_1',
            'customer' => 'cus_team',
            'status' => 'active',
            'quantity' => 2,
            'trial_end' => null,
            'cancel_at_period_end' => false,
            'metadata' => ['type' => Billing::SUBSCRIPTION],
            'items' => ['data' => [[
                'id' => 'si_1',
                'quantity' => 2,
                'price' => ['id' => 'price_monthly', 'product' => 'prod_1'],
            ]]],
        ]],
    ]);

    $this->call('POST', '/stripe/webhook', [], [], [], collect($headers)->mapWithKeys(fn ($v, $k) => ['HTTP_'.strtoupper(str_replace('-', '_', $k)) => $v])->all(), $body)
        ->assertOk();

    expect(app(Billing::class)->onTeamPlan($team->fresh()))->toBeTrue()
        ->and(app(Billing::class)->onTeamPlan($other->fresh()))->toBeFalse()
        ->and($team->auditEvents()->where('action', 'billing.subscription_started')->sole()->metadata)->toEqual(['status' => 'active', 'seats' => 2, 'price' => 'price_monthly'])
        ->and(AuditEvent::where('organisation_id', $other->id)->where('action', 'like', 'billing.%')->exists())->toBeFalse();
});

test('a plan limit is shown as a next step, not reported as an error', function () {
    Exceptions::fake();
    billingOn(['paid_seats' => 1]);
    [$team, $owner] = billingTeam();

    $this->actingAs($owner)->from('/settings/members')->post('/settings/invitations', ['email' => 'sam@example.test', 'role' => 'developer'])->assertRedirect('/settings/members');
    $this->get('/settings/members')
        ->assertSee('This needs the Team plan')
        ->assertSee(route('settings.billing'));

    $this->postJson('/settings/invitations', ['email' => 'sam@example.test', 'role' => 'developer'])
        ->assertStatus(422)
        ->assertJson(['plan_limit' => true]);

    Exceptions::assertNothingReported();
});

test('people who cannot manage billing are told to ask an owner', function () {
    Bus::fake();
    billingOn(['tasks_per_month' => 1]);
    [$team, $admin] = billingTeam(OrganisationRole::Admin);
    $project = Project::factory()->for($team)->create();
    Task::factory()->for($project)->create();

    $this->actingAs($admin)->get(route('tasks.create'))
        ->assertSee('used its 1 Starter tasks this month')
        ->assertSee('Ask an owner of '.$team->name)
        ->assertDontSee(route('settings.billing'));
});

test('promoting someone past the seat limit shows the plan message on the members page', function () {
    billingOn(['paid_seats' => 1]);
    [$team, $owner] = billingTeam();
    $reviewer = User::factory()->create();
    $team->members()->attach($reviewer->id, ['role' => OrganisationRole::Reviewer]);

    $this->actingAs($owner)->from('/settings/members')->patch("/settings/members/{$reviewer->id}", ['role' => 'developer'])
        ->assertRedirect('/settings/members')
        ->assertSessionHas('plan_limit', true);

    expect($team->roleOf($reviewer))->toBe(OrganisationRole::Reviewer);
});

test('a team already over a limit keeps what it has and is told so on the billing page', function () {
    billingOn();
    [$team, $owner] = billingTeam();
    $projects = Project::factory()->for($team)->count(2)->create();
    billingRepositories($team, 4);

    expect(app(Billing::class)->overLimits($team))->toBe(['4 active repositories (Starter includes 3)']);

    $this->actingAs($owner)->get('/settings/billing')
        ->assertSee('Everything you already have keeps working')
        ->assertSee('4 active repositories (Starter includes 3)');
    $this->get(route('tasks.index'))->assertOk();

    billingSubscribe($team);
    expect(app(Billing::class)->overLimits($team->fresh()))->toBe([]);
});

test('owners are reminded to choose a plan on every page until they stay on Starter', function () {
    billingOn();
    [$team, $owner] = billingTeam();
    $project = Project::factory()->for($team)->create();
    $task = Task::factory()->for($project)->create();
    $pages = [route('dashboard'), route('tasks.index'), route('repositories.index'), route('settings.billing'), route('projects.tasks.show', [$project, $task])];

    foreach ($pages as $page) {
        $this->actingAs($owner)->get($page)->assertOk()->assertSee('data-choose-plan', false);
    }

    $this->post('/settings/billing/starter')->assertRedirect(route('settings.billing'))->assertSessionHas('status');
    $this->post('/settings/billing/starter');

    foreach ($pages as $page) {
        $this->get($page)->assertOk()->assertDontSee('data-choose-plan', false);
    }
    $this->get('/settings/billing')->assertDontSee('Stay on Starter');
    expect($team->auditEvents()->where('action', 'billing.starter_chosen')->count())->toBe(1);
});

test('members who cannot choose a plan are not reminded and cannot choose one', function (OrganisationRole $role) {
    billingOn();
    [$team, $member] = billingTeam($role);

    $this->actingAs($member)->get('/dashboard')->assertOk()->assertDontSee('data-choose-plan', false);
    $this->post('/settings/billing/starter')->assertForbidden();

    expect($team->fresh()->starter_chosen_at)->toBeNull();
})->with([OrganisationRole::Admin, OrganisationRole::Developer, OrganisationRole::Reviewer, OrganisationRole::Viewer]);

test('an install without billing never asks for a plan', function () {
    [, $owner] = billingTeam();

    $this->actingAs($owner)->get('/dashboard')->assertOk()->assertDontSee('data-choose-plan', false);
    $this->post('/settings/billing/starter')->assertNotFound();
});

test('a subscription counts as a choice, even once it has ended, unless its first payment never went through', function (string $status, bool $asked) {
    billingOn();
    [$team, $owner] = billingTeam();
    billingSubscribe($team, $status, $status === 'canceled' ? now()->subDay()->toDateTimeString() : null);

    $response = $this->actingAs($owner)->get('/dashboard')->assertOk();
    $asked ? $response->assertSee('data-choose-plan', false) : $response->assertDontSee('data-choose-plan', false);
})->with([['active', false], ['past_due', false], ['canceled', false], ['incomplete', true], ['incomplete_expired', true]]);

test('a free plan pauses the reminder, which returns if it ends with nothing chosen', function () {
    billingOn();
    [$team] = billingTeam();
    $team->forceFill(['free_plan_granted_at' => now(), 'free_plan_ends_at' => now()->addWeek()])->save();
    expect(app(Billing::class)->needsPlanChoice($team))->toBeFalse();

    $this->travel(8)->days();
    expect(app(Billing::class)->needsPlanChoice($team))->toBeTrue();
});

test('one team choosing Starter leaves the others to choose for themselves', function () {
    billingOn();
    [$team, $owner] = billingTeam();
    [$other] = billingTeam();

    $this->actingAs($owner)->post('/settings/billing/starter');

    expect($team->fresh()->starter_chosen_at)->not->toBeNull()
        ->and($other->fresh()->starter_chosen_at)->toBeNull();
});

test('the reminder makes way for the payment message on return from checkout', function () {
    billingOn();
    [, $owner] = billingTeam();

    $this->actingAs($owner)->get('/settings/billing?checkout=done')->assertSee('Payment received')->assertDontSee('data-choose-plan', false);
});
