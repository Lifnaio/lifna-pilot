<?php

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Admin\IncomeReport;
use App\Services\Billing\Billing;
use App\Services\Billing\LaunchOffer;
use App\Services\Billing\PlanGrants;
use App\Services\Billing\StripeCoupons;
use Laravel\Cashier\Events\WebhookHandled;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

beforeEach(function () {
    config([
        'pilot.billing.enabled' => true,
        'pilot.billing.prices' => ['monthly' => 'price_monthly', 'yearly' => 'price_yearly'],
        'pilot.billing.seat_price' => ['monthly' => 20, 'yearly' => 16],
        'pilot.billing.launch_offer' => ['percent' => 25, 'months' => 12, 'ends_on' => '2027-03-31'],
        'cashier.secret' => 'sk_test_fake',
        'cashier.currency' => 'gbp',
    ]);
    $this->travelTo('2027-01-10 12:00:00');
});

afterEach(fn () => ApiRequestor::setHttpClient(null));

function launchTeam(): array
{
    $owner = User::factory()->create();
    $team = Organisation::factory()->create();
    $team->members()->attach($owner->id, ['role' => OrganisationRole::Owner]);
    $team->forceFill(['stripe_id' => 'cus_'.$team->id])->save();

    return [$team, $owner];
}

function launchSubscribe(Organisation $team, string $status = 'active', ?string $endsAt = null): void
{
    $team->subscriptions()->create([
        'type' => Billing::SUBSCRIPTION, 'stripe_id' => 'sub_'.Str::random(10), 'stripe_status' => $status,
        'stripe_price' => 'price_monthly', 'quantity' => 2, 'ends_at' => $endsAt,
    ]);
}

/** Answers Stripe's API and keeps what was sent. With $couponExists, creating the coupon fails as Stripe's would. */
function launchFakeStripe(bool $couponExists = false): ArrayObject
{
    $requests = new ArrayObject;
    ApiRequestor::setHttpClient(new class($requests, $couponExists) implements ClientInterface
    {
        public function __construct(private ArrayObject $requests, private bool $couponExists) {}

        public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
        {
            $path = parse_url($absUrl, PHP_URL_PATH);
            $this->requests[$path] = $params;

            if ($path === '/v1/coupons' && $this->couponExists) {
                return [json_encode(['error' => ['type' => 'invalid_request_error', 'code' => 'resource_already_exists', 'message' => 'Coupon already exists.']]), 400, []];
            }

            return [json_encode(match ($path) {
                '/v1/checkout/sessions' => ['id' => 'cs_test', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_test'],
                '/v1/coupons' => ['id' => $params['id'], 'object' => 'coupon'],
                default => ['id' => 'cus_test', 'object' => 'customer'],
            }), 200, []];
        }
    });

    return $requests;
}

function launchWebhook(string $type, Organisation $team, array $metadata = []): void
{
    event(new WebhookHandled(['type' => $type, 'data' => ['object' => [
        'id' => 'sub_1', 'customer' => $team->stripe_id, 'status' => 'active', 'start_date' => now()->timestamp, 'metadata' => $metadata,
    ]]]));
}

test('a first checkout carries the go-live offer and its terms to Stripe', function (bool $couponExists) {
    [$team, $owner] = launchTeam();
    $requests = launchFakeStripe($couponExists);

    app(Billing::class)->checkoutUrl($team, $owner, 'yearly');

    expect($requests['/v1/coupons'])->toMatchArray(['id' => 'pilot-launch-25-12m', 'percent_off' => 25, 'duration' => 'repeating', 'duration_in_months' => 12])
        ->and($requests['/v1/checkout/sessions']['discounts'])->toBe([['coupon' => 'pilot-launch-25-12m']])
        ->and($requests['/v1/checkout/sessions']['subscription_data']['metadata'])->toMatchArray(['launch_percent' => '25', 'launch_months' => '12', 'type' => Billing::SUBSCRIPTION]);
})->with(['new coupon' => false, 'coupon already in Stripe' => true]);

test('a checkout without the offer sends no coupon', function (Closure $arrange) {
    [$team, $owner] = launchTeam();
    $arrange($team);
    $requests = launchFakeStripe();

    app(Billing::class)->checkoutUrl($team, $owner, 'monthly');

    expect($requests)->not->toHaveKey('/v1/coupons')
        ->and($requests['/v1/checkout/sessions'])->not->toHaveKey('discounts');
    $this->actingAs($owner)->get('/settings/billing')->assertOk()->assertDontSee('data-launch-offer', false)->assertSee('£20');
})->with([
    'turned off' => [fn () => config(['pilot.billing.launch_offer.percent' => 0])],
    'after the last day' => [fn () => test()->travelTo('2027-04-01 00:00:00')],
    'had a Team plan before' => [fn (Organisation $team) => launchSubscribe($team, 'canceled', '2027-01-01 00:00:00')],
]);

test('the last day runs to midnight in the UK', function () {
    // British Summer Time starts on 28 March 2027, so midnight is 23:00 UTC.
    $this->travelTo('2027-03-31 22:59:00');
    expect(app(LaunchOffer::class)->running())->toBeTrue();

    $this->travelTo('2027-03-31 23:01:00');
    expect(app(LaunchOffer::class)->running())->toBeFalse();
});

test('a team\'s own discount wins over the go-live offer', function () {
    [$team, $owner] = launchTeam();
    $team->forceFill(['discount_percent' => 50, 'stripe_coupon_id' => 'coupon_abc', 'discount_granted_at' => now()])->save();
    $requests = launchFakeStripe();

    app(Billing::class)->checkoutUrl($team, $owner, 'monthly');

    expect($requests['/v1/checkout/sessions']['discounts'])->toBe([['coupon' => 'coupon_abc']]);

    launchWebhook('customer.subscription.created', $team, ['launch_percent' => '25', 'launch_months' => '12']);
    expect($team->fresh()->stripe_coupon_id)->toBe('coupon_abc');
});

test('the billing page shows what a team pays now and what it pays later', function () {
    [, $owner] = launchTeam();

    $this->actingAs($owner)->get('/settings/billing')->assertOk()
        ->assertSee('Choose the Team plan by 31 March 2027 and pay 25% less for your first 12 months')
        ->assertSee('For your first 12 months, then £20 a seat a month.')
        ->assertSee('For your first 12 months, then £16 a seat a month.')
        ->assertSee('£144 for the first year');
});

test('Stripe\'s webhook records the go-live offer for that team only, until it runs out', function () {
    [$team, $owner] = launchTeam();
    [$other] = launchTeam();
    launchSubscribe($team);

    launchWebhook('customer.subscription.created', $team, ['launch_percent' => '25', 'launch_months' => '12']);

    expect($team->fresh())->discount_percent->toBe(25)->discount_months->toBe(12)->stripe_coupon_id->toBe('pilot-launch-25-12m')
        ->and($other->fresh()->hasDiscount())->toBeFalse()
        ->and($team->auditEvents()->where('action', 'billing.subscription_started')->sole()->metadata['go_live_offer_percent'])->toBe('25')
        ->and(app(IncomeReport::class)->summary()['mrr'])->toBe(30.0);
    $this->actingAs($owner)->get('/settings/billing')->assertOk()
        ->assertSeeInOrder(['Go-live offer: 25% off', '£15', 'a seat a month', 'Until 10 January 2028, then £20 a seat a month.', '2 seats, paid monthly: £30 a month']);

    $this->travelTo('2028-01-11 12:00:00');
    expect(app(IncomeReport::class)->summary()['mrr'])->toBe(40.0);
    $this->actingAs($owner)->get('/settings/billing')->assertOk()->assertDontSee('data-discount', false)->assertSee('2 seats, paid monthly: £40 a month');
});

test('a yearly team sees its own terms, even after the offer changes', function () {
    [$team, $owner] = launchTeam();
    launchSubscribe($team);
    $team->subscriptions()->update(['stripe_price' => 'price_yearly']);
    $team->forceFill(['discount_percent' => 25, 'discount_months' => 12, 'stripe_coupon_id' => 'pilot-launch-25-12m', 'discount_granted_at' => now()])->save();
    config(['pilot.billing.launch_offer.percent' => 10]);

    $this->actingAs($owner)->get('/settings/billing')->assertOk()
        ->assertSeeInOrder(['Go-live offer: 25% off', '£12', 'then £16 a seat a month.', '2 seats, paid yearly: £288 a year']);

    // Once cancelled, the team never pays the full price, so nothing says it will.
    $team->subscriptions()->update(['ends_at' => now()->addMonth()]);
    $this->get('/settings/billing')->assertOk()->assertSee('Cancelled.')->assertDontSee('then £16');
});

test('a team that cancels does not get the go-live offer again', function () {
    [$team, $owner] = launchTeam();
    launchSubscribe($team, 'canceled', '2027-01-09 00:00:00');
    $team->forceFill(['discount_percent' => 25, 'discount_months' => 12, 'stripe_coupon_id' => 'pilot-launch-25-12m', 'discount_granted_at' => now()->subMonth()])->save();

    launchWebhook('customer.subscription.deleted', $team);
    expect($team->fresh()->hasDiscount())->toBeFalse();

    $requests = launchFakeStripe();
    app(Billing::class)->checkoutUrl($team->fresh(), $owner, 'monthly');
    expect($requests['/v1/checkout/sessions'])->not->toHaveKey('discounts');
});

test('removing one team\'s go-live offer leaves the shared coupon for everyone else', function () {
    [$team, $owner] = launchTeam();
    launchSubscribe($team);
    $team->forceFill(['discount_percent' => 25, 'discount_months' => 12, 'stripe_coupon_id' => 'pilot-launch-25-12m', 'discount_granted_at' => now()])->save();
    $coupons = $this->mock(StripeCoupons::class);
    $coupons->shouldReceive('removeFrom')->once();
    $coupons->shouldNotReceive('delete');

    app(PlanGrants::class)->removeDiscount($owner, $team);

    expect($team->fresh()->hasDiscount())->toBeFalse();
});

test('the pricing page gives the go-live offer, its last day and the price that follows', function () {
    $this->get('/pricing')->assertOk()
        ->assertSee('Go-live offer, then £20 a seat a month')
        ->assertSee('Choose Team by 31 March 2027.')
        ->assertSee('£12 a seat a month, then £16')
        ->assertSee('How does the go-live offer work?');

    config(['pilot.billing.launch_offer.percent' => 0]);
    $this->get('/pricing')->assertOk()
        ->assertSee('£16 a seat a month paid yearly')
        ->assertDontSee('o-live offer');
});
