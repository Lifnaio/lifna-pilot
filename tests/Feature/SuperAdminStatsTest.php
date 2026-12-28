<?php

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\Payment;
use App\Models\Project;
use App\Models\SupportRequest;
use App\Models\Task;
use App\Models\User;
use App\Services\Admin\IncomeReport;
use App\Services\Billing\Billing;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;

function statsAdmin(): User
{
    $user = User::factory()->create();
    $user->forceFill(['super_admin_at' => now(), 'two_factor_secret' => 'set', 'two_factor_confirmed_at' => now()])->save();

    return $user;
}

function statsBillingOn(): void
{
    config([
        'pilot.billing.enabled' => true,
        'pilot.billing.prices' => ['monthly' => 'price_monthly', 'yearly' => 'price_yearly'],
        'pilot.billing.seat_price' => ['monthly' => 15, 'yearly' => 12],
        'cashier.currency' => 'gbp',
        'cashier.currency_locale' => 'en_GB',
        'cashier.webhook.secret' => 'whsec_test',
    ]);
}

function statsTeam(string $customer): Organisation
{
    $team = Organisation::factory()->create();
    $team->members()->attach(User::factory()->create()->id, ['role' => OrganisationRole::Owner]);
    $team->forceFill(['stripe_id' => $customer])->save();

    return $team;
}

function statsSubscribe(Organisation $team, string $subscription, string $price = 'price_monthly', int $seats = 1, string $status = 'active', $endsAt = null): void
{
    $team->subscriptions()->create([
        'type' => Billing::SUBSCRIPTION, 'stripe_id' => $subscription, 'stripe_status' => $status,
        'stripe_price' => $price, 'quantity' => $seats, 'ends_at' => $endsAt,
    ]);
}

function statsPay(?Organisation $team, string $subscription, int $amount, $paidAt, $periodEnd, int $tax = 0, string $currency = 'gbp'): Payment
{
    return Payment::create([
        'organisation_id' => $team?->id, 'stripe_invoice_id' => 'in_'.Str::random(10), 'stripe_subscription_id' => $subscription,
        'amount' => $amount, 'tax' => $tax, 'currency' => $currency, 'paid_at' => $paidAt, 'period_end' => $periodEnd,
    ]);
}

function statsWebhook(array $payload)
{
    $router = app('router');
    $router->setRoutes(new RouteCollection);
    Route::middleware('web')->group(base_path('routes/web.php'));
    $router->getRoutes()->refreshNameLookups();

    $body = json_encode($payload);
    $time = time();

    return test()->call('POST', '/stripe/webhook', [], [], [], [
        'HTTP_STRIPE_SIGNATURE' => "t={$time},v1=".hash_hmac('sha256', "{$time}.{$body}", 'whsec_test'),
        'CONTENT_TYPE' => 'application/json',
    ], $body);
}

function statsInvoice(array $overrides = []): array
{
    return ['id' => 'evt_'.Str::random(6), 'type' => 'invoice.payment_succeeded', 'data' => ['object' => [
        'id' => 'in_1', 'customer' => 'cus_team', 'subscription' => 'sub_1', 'currency' => 'gbp',
        'amount_paid' => 3600, 'total' => 3600, 'total_excluding_tax' => 3000,
        'status_transitions' => ['paid_at' => now()->subDay()->timestamp],
        'lines' => ['data' => [['period' => ['start' => now()->subDay()->timestamp, 'end' => now()->subDay()->addMonth()->timestamp]]]],
        ...$overrides,
    ]]];
}

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 12, 15)->setTime(12, 0));
    config(['pilot.billing.enabled' => false]);
});

test('a paid invoice from the signed webhook is recorded once, after VAT, for the team that paid', function () {
    statsBillingOn();
    $team = statsTeam('cus_team');
    statsTeam('cus_other');

    statsWebhook(statsInvoice())->assertOk();
    statsWebhook(statsInvoice())->assertOk();

    $payment = Payment::sole();
    expect($payment->organisation_id)->toBe($team->id)
        ->and($payment->stripe_subscription_id)->toBe('sub_1')
        ->and($payment->amount)->toBe(3000)
        ->and($payment->tax)->toBe(600)
        ->and($payment->currency)->toBe('gbp')
        ->and($payment->paid_at->toDateString())->toBe('2026-12-14')
        ->and($payment->period_end->toDateString())->toBe('2027-01-14');
});

test('newer Stripe invoices name the subscription under parent, and free invoices are not income', function () {
    statsBillingOn();
    statsTeam('cus_team');

    statsWebhook(statsInvoice(['id' => 'in_free', 'amount_paid' => 0, 'total' => 0, 'total_excluding_tax' => 0]))->assertOk();
    statsWebhook(statsInvoice(['id' => 'in_new', 'subscription' => null, 'parent' => ['subscription_details' => ['subscription' => 'sub_new']]]))->assertOk();

    expect(Payment::pluck('stripe_subscription_id')->all())->toBe(['sub_new']);
});

test('other webhooks record no payment', function () {
    statsBillingOn();
    statsTeam('cus_team');

    statsWebhook([...statsInvoice(), 'type' => 'invoice.payment_action_required'])->assertOk();

    expect(Payment::count())->toBe(0);
});

test('income adds up this month, expects renewals due before the month ends and estimates recurring revenue', function () {
    statsBillingOn();
    $monthly = statsTeam('cus_a');
    $yearly = statsTeam('cus_b');
    $renewed = statsTeam('cus_c');
    $cancelling = statsTeam('cus_d');
    $ended = statsTeam('cus_e');

    statsSubscribe($monthly, 'sub_a', seats: 2);
    statsPay($monthly, 'sub_a', 3000, '2026-11-20', '2026-12-20', tax: 600);

    statsSubscribe($yearly, 'sub_b', 'price_yearly', seats: 3);
    statsPay($yearly, 'sub_b', 43200, '2026-03-01', '2027-03-01');

    statsSubscribe($renewed, 'sub_c');
    statsPay($renewed, 'sub_c', 1500, '2026-11-02', '2026-12-02', tax: 300);
    statsPay($renewed, 'sub_c', 1500, '2026-12-02', '2027-01-02', tax: 300);

    statsSubscribe($cancelling, 'sub_d', endsAt: '2026-12-28');
    statsPay($cancelling, 'sub_d', 1500, '2026-12-01', '2026-12-28');

    statsSubscribe($ended, 'sub_e', status: 'canceled', endsAt: '2026-12-10');
    statsPay(null, 'sub_x', 999, '2026-12-03', null, currency: 'usd');

    $income = app(IncomeReport::class)->summary();

    expect($income['received'])->toBe(30.0)
        ->and($income['tax'])->toBe(3.0)
        ->and($income['expected'])->toBe(60.0)
        ->and($income['renewals_due'])->toBe(1)
        ->and($income['mrr'])->toBe(81.0)
        ->and($income['paying_teams'])->toBe(4)
        ->and($income['seats'])->toBe(7)
        ->and($income['cancelling'])->toBe(1)
        ->and($income['ended_this_month'])->toBe(1)
        ->and(array_column($income['monthly'], 'amount'))->toBe([0.0, 0.0, 0.0, 0.0, 45.0, 30.0])
        ->and(end($income['monthly'])['label'])->toBe('December 2026');
});

test('there are no income figures while billing is off', function () {
    expect(app(IncomeReport::class)->summary())->toBeNull();
});

test('billing shows income, and the overview shows support requests, active teams and the merge rate', function () {
    statsBillingOn();
    $team = statsTeam('cus_a');
    statsSubscribe($team, 'sub_a', seats: 2);
    statsPay($team, 'sub_a', 3000, '2026-12-05', '2027-01-05', tax: 600);

    $project = Project::factory()->for($team)->create();
    Project::factory()->for(statsTeam('cus_quiet'))->create();
    Task::factory()->for($project)->create(['status' => Task::STATUS_MERGED, 'merged_at' => now()]);
    Task::factory()->for($project)->create(['status' => Task::STATUS_MERGED, 'merged_at' => now()->subMonths(2), 'created_at' => now()->subMonths(2)]);
    Task::factory()->for($project)->create(['status' => Task::STATUS_MERGED, 'merged_at' => now()->subMonths(2), 'created_at' => now()->subMonths(2)]);
    Task::factory()->for($project)->create(['status' => Task::STATUS_PR_CLOSED, 'created_at' => now()->subMonths(2)]);

    SupportRequest::factory()->for($team)->count(2)->create(['topic' => 'problem']);
    SupportRequest::factory()->for($team)->create(['topic' => 'billing', 'emailed_at' => null]);
    SupportRequest::factory()->for($team)->create(['created_at' => '2026-11-10']);

    $this->actingAs(statsAdmin())->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('admin.billing'))
        ->assertOk()
        ->assertSee('data-chart-value>£30.00<', false)
        ->assertSee('Expected by 31 December')
        ->assertSee('data-income="mrr">£30.00<', false)
        ->assertSee('data-income="paying-teams">1<', false)
        ->assertSee('£6.00 VAT collected')
        ->assertDontSee('Billing is off on this installation');

    $this->get(route('admin.overview'))
        ->assertOk()
        ->assertDontSee('data-income="mrr"', false)
        ->assertSee('1 of 2 active this month')
        ->assertSee('1 merged, 75% of pull requests merged')
        ->assertSee('data-support="month">3<', false)
        ->assertSee('data-support="last-month">1<', false)
        ->assertSee('data-support="total">4<', false)
        ->assertSee('Something isn&#039;t working', false)
        ->assertSee('1 request couldn&#039;t be emailed', false)
        ->assertSee('data-activity="support"', false);
});

test('the overview never shows what people wrote to support', function () {
    SupportRequest::factory()->create(['subject' => 'Private subject line', 'body' => 'Private message body']);

    $this->actingAs(statsAdmin())->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('admin.overview'))
        ->assertOk()
        ->assertSee('data-support="month">1<', false)
        ->assertDontSee('Private subject line')
        ->assertDontSee('Private message body');
});

test('payments are only visible to super admins', function () {
    statsPay(statsTeam('cus_a'), 'sub_a', 3000, now(), now()->addMonth());
    $owner = User::factory()->create();
    $team = Organisation::factory()->create();
    $team->members()->attach($owner->id, ['role' => OrganisationRole::Owner]);

    $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('admin.overview'))
        ->assertNotFound();
});
