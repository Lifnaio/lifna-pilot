<?php

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Admin\IncomeReport;
use App\Services\Billing\Billing;
use App\Services\Billing\PlanGrants;
use App\Services\Billing\StripeCoupons;
use Illuminate\Support\Str;
use Laravel\Cashier\Subscription;
use Mockery\MockInterface;
use Stripe\ApiRequestor;
use Stripe\Exception\ApiConnectionException;
use Stripe\HttpClient\ClientInterface;

function grantsBillingOn(): void
{
    config([
        'pilot.billing.enabled' => true,
        'pilot.billing.prices' => ['monthly' => 'price_monthly', 'yearly' => 'price_yearly'],
        'pilot.billing.seat_price' => ['monthly' => 15, 'yearly' => 12],
        'pilot.billing.starter' => ['active_repositories' => 3, 'paid_seats' => 3, 'tasks_per_month' => 25],
        'cashier.currency' => 'gbp',
    ]);
}

function grantsAdmin(): User
{
    $user = User::factory()->create(['name' => 'Sam Super']);
    $user->forceFill(['super_admin_at' => now(), 'two_factor_secret' => 'set', 'two_factor_confirmed_at' => now()])->save();

    return $user;
}

function grantsTeam(bool $personal = false): array
{
    $owner = User::factory()->create();
    $team = Organisation::factory()->create(['name' => $personal ? 'Pat\'s workspace' : 'Acme Agency', 'personal' => $personal]);
    $team->members()->attach($owner->id, ['role' => OrganisationRole::Owner]);

    return [$team, $owner];
}

function grantsSubscribe(Organisation $team, ?string $endsAt = null, int $seats = 2): Subscription
{
    return $team->subscriptions()->create([
        'type' => Billing::SUBSCRIPTION, 'stripe_id' => 'sub_'.Str::random(10), 'stripe_status' => 'active',
        'stripe_price' => 'price_monthly', 'quantity' => $seats, 'ends_at' => $endsAt,
    ]);
}

function asGrantsAdmin($test, ?User $admin = null)
{
    return $test->actingAs($admin ?? grantsAdmin())->withSession(['auth.password_confirmed_at' => time()]);
}

function fakeCoupons(): MockInterface
{
    $mock = Mockery::mock(StripeCoupons::class);
    app()->instance(StripeCoupons::class, $mock);

    return $mock;
}

beforeEach(fn () => grantsBillingOn());

test('only super admins can give a free plan or discount, and everyone else gets a 404', function () {
    [$team, $owner] = grantsTeam();
    fakeCoupons()->shouldNotReceive('create');

    foreach ([
        ['post', 'admin.teams.free-plan', []],
        ['delete', 'admin.teams.free-plan.destroy', []],
        ['post', 'admin.teams.discount', ['percent' => 50]],
        ['delete', 'admin.teams.discount.destroy', []],
    ] as [$method, $route, $data]) {
        $this->actingAs($owner)->{$method}(route($route, $team), $data)->assertNotFound();
    }

    expect($team->fresh()->hasFreePlan())->toBeFalse()
        ->and($team->fresh()->hasDiscount())->toBeFalse();
});

test('a free plan lifts the Starter limits for that team only, with no Stripe call, and is audited there', function () {
    [$team, $owner] = grantsTeam();
    [$other] = grantsTeam();
    fakeCoupons()->shouldNotReceive('create');
    $billing = app(Billing::class);

    expect($billing->limited($team))->toBeTrue();

    asGrantsAdmin($this)->post(route('admin.teams.free-plan', $team), ['ends_on' => '2027-03-31', 'note' => 'Partner agency'])
        ->assertRedirect(route('admin.teams.show', $team))
        ->assertSessionHas('status', 'Gave Acme Agency the Team plan for free until 31 March 2027.');

    $team->refresh();
    expect($billing->onTeamPlan($team))->toBeTrue()
        ->and($billing->limited($team))->toBeFalse()
        ->and($billing->paying($team))->toBeFalse()
        ->and($billing->limited($other))->toBeTrue()
        ->and($team->plan_note)->toBe('Partner agency')
        ->and($team->auditEvents()->where('action', 'platform.free_plan_granted')->sole()->metadata)->toBe(['ends_at' => '2027-03-31'])
        ->and($other->auditEvents()->count())->toBe(0);
});

test('a personal workspace can get a free plan with no end date', function () {
    [$workspace] = grantsTeam(personal: true);

    asGrantsAdmin($this)->post(route('admin.teams.free-plan', $workspace))->assertSessionHasNoErrors();

    expect($workspace->fresh()->hasFreePlan())->toBeTrue()
        ->and($workspace->fresh()->free_plan_ends_at)->toBeNull();
});

test('a free plan ends on its date or when a super admin ends it, and Starter applies again', function () {
    [$team] = grantsTeam();
    $admin = grantsAdmin();
    app(PlanGrants::class)->grantFreePlan($admin, $team, now()->addDays(3), null);

    expect(app(Billing::class)->limited($team->fresh()))->toBeFalse();

    $this->travel(4)->days();
    expect(app(Billing::class)->limited($team->fresh()))->toBeTrue();

    $this->travelBack();
    asGrantsAdmin($this, $admin)->delete(route('admin.teams.free-plan.destroy', $team))->assertSessionHasNoErrors();

    expect($team->fresh()->hasFreePlan())->toBeFalse()
        ->and($team->auditEvents()->where('action', 'platform.free_plan_ended')->count())->toBe(1);
});

test('a team that pays through Stripe can\'t get a free plan until its plan is cancelled', function () {
    [$team] = grantsTeam();
    $subscription = grantsSubscribe($team);

    asGrantsAdmin($this)->post(route('admin.teams.free-plan', $team))->assertSessionHasErrors('free_plan');
    expect($team->fresh()->hasFreePlan())->toBeFalse();

    $subscription->forceFill(['ends_at' => now()->addWeek()])->save();
    asGrantsAdmin($this)->post(route('admin.teams.free-plan', $team))->assertSessionHasNoErrors();
    expect($team->fresh()->hasFreePlan())->toBeTrue();
});

test('the end date must be in the future', function () {
    [$team] = grantsTeam();

    asGrantsAdmin($this)->post(route('admin.teams.free-plan', $team), ['ends_on' => now()->toDateString()])->assertSessionHasErrors('ends_on');
});

test('nothing can be granted while billing is off', function () {
    config(['pilot.billing.enabled' => false]);
    [$team] = grantsTeam();
    fakeCoupons()->shouldNotReceive('create');

    asGrantsAdmin($this)->post(route('admin.teams.free-plan', $team))->assertSessionHasErrors('plan');
    asGrantsAdmin($this)->post(route('admin.teams.discount', $team), ['percent' => 20])->assertSessionHasErrors('plan');
});

test('a discount for a team on Starter is a Stripe coupon kept for its checkout', function () {
    [$team] = grantsTeam();
    fakeCoupons()->shouldReceive('create')->once()->withArgs(fn ($org, $percent, $months) => $org->is($team) && $percent === 50 && $months === 3)->andReturn('coupon_abc');

    asGrantsAdmin($this)->post(route('admin.teams.discount', $team), ['percent' => 50, 'months' => 3])
        ->assertSessionHas('status', 'Gave Acme Agency 50% off the Team plan for 3 months.');

    $team->refresh();
    expect($team->hasDiscount())->toBeTrue()
        ->and($team->stripe_coupon_id)->toBe('coupon_abc')
        ->and($team->discount_percent)->toBe(50)
        ->and($team->discount_months)->toBe(3)
        ->and($team->auditEvents()->where('action', 'platform.discount_granted')->sole()->metadata)
        // MySQL's JSON columns don't keep key order.
        ->toEqual(['percent' => 50, 'months' => 3, 'applied_to_subscription' => false, 'replaced_percent' => null]);
});

test('checkout carries the team\'s coupon to Stripe', function () {
    [$team, $owner] = grantsTeam();
    $team->forceFill(['discount_percent' => 25, 'stripe_coupon_id' => 'coupon_abc', 'discount_granted_at' => now()])->save();
    config(['cashier.secret' => 'sk_test_fake']);

    $requests = [];
    ApiRequestor::setHttpClient(new class($requests) implements ClientInterface
    {
        public function __construct(private array &$requests) {}

        public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
        {
            $this->requests[] = [parse_url($absUrl, PHP_URL_PATH), $params];
            $body = str_contains($absUrl, 'checkout/sessions')
                ? ['id' => 'cs_test', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_test']
                : ['id' => 'cus_test', 'object' => 'customer'];

            return [json_encode($body), 200, []];
        }
    });

    try {
        app(Billing::class)->checkoutUrl($team, $owner, 'monthly');
    } finally {
        ApiRequestor::setHttpClient(null);
    }

    $session = collect($requests)->firstWhere(0, '/v1/checkout/sessions')[1];
    expect($session['discounts'])->toBe([['coupon' => 'coupon_abc']]);
});

test('a discount for a paying team goes onto its subscription, and replacing it deletes the old coupon', function () {
    [$team] = grantsTeam();
    $subscription = grantsSubscribe($team);
    $coupons = fakeCoupons();
    $coupons->shouldReceive('create')->andReturn('coupon_one', 'coupon_two');
    $coupons->shouldReceive('apply')->twice()->withArgs(fn ($sub, $id) => $sub->is($subscription));
    $coupons->shouldReceive('delete')->once()->with('coupon_one');

    asGrantsAdmin($this)->post(route('admin.teams.discount', $team), ['percent' => 20])->assertSessionHasNoErrors();
    asGrantsAdmin($this)->post(route('admin.teams.discount', $team), ['percent' => 100])->assertSessionHasNoErrors();

    $team->refresh();
    expect($team->stripe_coupon_id)->toBe('coupon_two')
        ->and($team->discount_percent)->toBe(100)
        ->and($team->discount_months)->toBeNull()
        ->and($team->auditEvents()->where('action', 'platform.discount_granted')->latest('id')->first()->metadata)
        ->toEqual(['percent' => 100, 'months' => null, 'applied_to_subscription' => true, 'replaced_percent' => 20]);
});

test('removing a discount takes it off the subscription and deletes the coupon', function () {
    [$team] = grantsTeam();
    $subscription = grantsSubscribe($team);
    $team->forceFill(['discount_percent' => 30, 'stripe_coupon_id' => 'coupon_abc', 'discount_granted_at' => now()])->save();
    $coupons = fakeCoupons();
    $coupons->shouldReceive('removeFrom')->once()->withArgs(fn ($sub) => $sub->is($subscription));
    $coupons->shouldReceive('delete')->once()->with('coupon_abc');

    asGrantsAdmin($this)->delete(route('admin.teams.discount.destroy', $team))->assertSessionHasNoErrors();

    expect($team->fresh()->hasDiscount())->toBeFalse()
        ->and($team->auditEvents()->where('action', 'platform.discount_removed')->sole()->metadata)->toBe(['percent' => 30]);
});

test('when Stripe fails, the discount is unchanged and the new coupon is cleaned up', function () {
    [$team] = grantsTeam();
    grantsSubscribe($team);
    $coupons = fakeCoupons();
    $coupons->shouldReceive('create')->andReturn('coupon_new');
    $coupons->shouldReceive('apply')->andThrow(new ApiConnectionException('Stripe is down'));
    $coupons->shouldReceive('delete')->once()->with('coupon_new');

    asGrantsAdmin($this)->post(route('admin.teams.discount', $team), ['percent' => 40])->assertSessionHasErrors('discount');

    expect($team->fresh()->hasDiscount())->toBeFalse()
        ->and($team->auditEvents()->where('action', 'platform.discount_granted')->count())->toBe(0);
});

test('the percent must be between 1 and 100 and the months between 1 and 36', function () {
    [$team] = grantsTeam();
    fakeCoupons()->shouldNotReceive('create');

    asGrantsAdmin($this)->post(route('admin.teams.discount', $team), ['percent' => 0])->assertSessionHasErrors('percent');
    asGrantsAdmin($this)->post(route('admin.teams.discount', $team), ['percent' => 101])->assertSessionHasErrors('percent');
    asGrantsAdmin($this)->post(route('admin.teams.discount', $team), ['percent' => 10, 'months' => 37])->assertSessionHasErrors('months');
});

test('a deleted team can\'t be given anything', function () {
    [$team] = grantsTeam();
    $team->delete();

    asGrantsAdmin($this)->post(route('admin.teams.free-plan', $team))->assertNotFound();
});

test('the owner sees a free plan and a discount on the billing page, and can\'t check out while free', function () {
    [$team, $owner] = grantsTeam();
    $team->forceFill(['free_plan_granted_at' => now(), 'free_plan_ends_at' => '2027-03-31 23:59:59'])->save();

    $this->actingAs($owner)->get('/settings/billing')->assertOk()
        ->assertSee('Team plan at no charge until 31 March 2027')
        ->assertDontSee('Choose monthly');
    $this->actingAs($owner)->post('/settings/billing/checkout', ['interval' => 'monthly'])
        ->assertSessionHas('status', 'This team is already on the Team plan.');

    $team->forceFill(['free_plan_granted_at' => null, 'free_plan_ends_at' => null, 'discount_percent' => 50, 'discount_months' => 6, 'stripe_coupon_id' => 'coupon_abc', 'discount_granted_at' => now()])->save();

    $this->actingAs($owner)->get('/settings/billing')->assertOk()
        ->assertSee('50% off the Team plan for the first 6 months')
        ->assertSee('Choose monthly');
});

test('the super admin pages show plans and discounts, and the team page offers the forms', function () {
    [$team] = grantsTeam();
    [$plain] = grantsTeam();
    $plain->update(['name' => 'Plain Ltd']);
    $team->forceFill(['free_plan_granted_at' => now(), 'discount_percent' => 15, 'stripe_coupon_id' => 'coupon_abc', 'discount_granted_at' => now(), 'plan_note' => 'Partner agency'])->save();
    $admin = grantsAdmin();

    asGrantsAdmin($this, $admin)->get(route('admin.teams'))->assertOk()
        ->assertSee('Free plan')
        ->assertSee('15% off');

    asGrantsAdmin($this, $admin)->get(route('admin.teams.show', $team))->assertOk()
        ->assertSee('Team, free')
        ->assertSee('15% off for as long as it pays')
        ->assertSee('Partner agency')
        ->assertSee('End free plan')
        ->assertSee('Replace discount');

    asGrantsAdmin($this, $admin)->get(route('admin.teams.show', $plain))->assertOk()
        ->assertSee('Give the Team plan free')
        ->assertSee('Give discount')
        ->assertDontSee('Partner agency');
});

test('the plan card is hidden while billing is off', function () {
    config(['pilot.billing.enabled' => false]);
    [$team] = grantsTeam();

    asGrantsAdmin($this)->get(route('admin.teams.show', $team))->assertOk()->assertDontSee('data-plan-card', false);
});

test('recurring revenue takes discounts off while they run, and free plans are counted', function () {
    [$discounted] = grantsTeam();
    [$expired] = grantsTeam();
    [$free] = grantsTeam();
    grantsSubscribe($discounted, seats: 2);
    grantsSubscribe($expired, seats: 2);
    $discounted->forceFill(['discount_percent' => 50, 'stripe_coupon_id' => 'c1', 'discount_granted_at' => now()])->save();
    $expired->forceFill(['discount_percent' => 50, 'discount_months' => 1, 'stripe_coupon_id' => 'c2', 'discount_granted_at' => now()->subMonths(2)])->save();
    Subscription::where('organisation_id', $expired->id)->update(['created_at' => now()->subMonths(3)]);
    $free->forceFill(['free_plan_granted_at' => now()])->save();

    $income = app(IncomeReport::class)->summary();

    expect($income['mrr'])->toBe(45.0)
        ->and($income['free_teams'])->toBe(1)
        ->and($income['discounted_teams'])->toBe(2);
});

test('a free plan counts as the Team plan but not as paying, so it doesn\'t stop an erasure', function () {
    [$team, $owner] = grantsTeam();
    $team->forceFill(['free_plan_granted_at' => now()])->save();

    expect(app(Billing::class)->paying($team))->toBeFalse()
        ->and(app(Billing::class)->onTeamPlan($team))->toBeTrue();
});
