<?php

namespace App\Services\Admin;

use App\Models\Payment;
use App\Services\Billing\Billing;
use Illuminate\Support\Collection;
use Laravel\Cashier\Subscription;

/**
 * Income from Team plans for the super admin area. Received income comes from paid invoices
 * recorded from Stripe's webhook; monthly recurring revenue is estimated from the seat prices in
 * Pilot's configuration. Stripe's dashboard is the books.
 */
class IncomeReport
{
    public function __construct(private readonly Billing $billing) {}

    /** @return array<string, mixed>|null Null when billing is off, as on a self-hosted install. */
    public function summary(int $months = 6): ?array
    {
        if (! $this->billing->enabled()) {
            return null;
        }

        $currency = strtolower((string) config('cashier.currency'));
        $now = now();
        $monthEnd = $now->copy()->endOfMonth();
        $active = $this->activeSubscriptions();
        $renewing = $active->whereNull('ends_at');

        $payments = Payment::where('currency', $currency)
            ->where('paid_at', '>=', $now->copy()->subMonthsNoOverflow($months - 1)->startOfMonth())
            ->get(['amount', 'tax', 'paid_at']);
        $thisMonth = $payments->where('paid_at', '>=', $now->copy()->startOfMonth());

        $latest = Payment::where('currency', $currency)
            ->whereIn('stripe_subscription_id', $renewing->pluck('stripe_id'))
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->get(['stripe_subscription_id', 'amount', 'period_end'])
            ->unique('stripe_subscription_id');
        // A renewal that fell due earlier and is still being retried is still expected this month.
        $due = $latest->filter(fn (Payment $p) => $p->period_end && $p->period_end->lte($monthEnd));

        $series = [];
        for ($month = $now->copy()->subMonthsNoOverflow($months - 1)->startOfMonth(); $month <= $now; $month->addMonthNoOverflow()) {
            $series[] = [
                'label' => $month->format('F Y'),
                'amount' => $this->major($payments->filter(fn (Payment $p) => $p->paid_at->isSameMonth($month))->sum('amount')),
            ];
        }

        $received = $thisMonth->sum('amount');

        return [
            'currency' => $currency,
            'received' => $this->major($received),
            'tax' => $this->major($thisMonth->sum('tax')),
            'expected' => $this->major($received + $due->sum('amount')),
            'renewals_due' => $due->count(),
            'month_end' => $monthEnd,
            'mrr' => round($renewing->sum(fn (Subscription $s) => $this->seatPrice($s) * (int) $s->quantity), 2),
            'paying_teams' => $active->pluck('organisation_id')->unique()->count(),
            'seats' => (int) $active->sum('quantity'),
            'cancelling' => $active->whereNotNull('ends_at')->count(),
            'ended_this_month' => Subscription::where('type', Billing::SUBSCRIPTION)
                ->whereBetween('ends_at', [$now->copy()->startOfMonth(), $now])
                ->count(),
            'monthly' => $series,
        ];
    }

    /** Subscriptions that are paying now, including those cancelled at the end of the period they paid for. */
    /** @return Collection<int, Subscription> */
    private function activeSubscriptions(): Collection
    {
        return Subscription::where('type', Billing::SUBSCRIPTION)
            ->whereIn('stripe_status', ['active', 'past_due'])
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->get(['id', 'organisation_id', 'stripe_id', 'stripe_price', 'quantity', 'ends_at']);
    }

    /** Monthly value of one seat: the yearly price is already quoted per month. */
    private function seatPrice(Subscription $subscription): float
    {
        $interval = $subscription->stripe_price === config('pilot.billing.prices.yearly') ? 'yearly' : 'monthly';

        return (float) config("pilot.billing.seat_price.{$interval}");
    }

    private function major(int|float $minor): float
    {
        return round($minor / 100, 2);
    }
}
