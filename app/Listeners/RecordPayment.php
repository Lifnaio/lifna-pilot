<?php

namespace App\Listeners;

use App\Models\Payment;
use Illuminate\Support\Carbon;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\Events\WebhookHandled;

/** Keeps a copy of each paid invoice so the super admin area can show income. */
class RecordPayment
{
    public function handle(WebhookHandled $event): void
    {
        $invoice = $event->payload['data']['object'] ?? [];

        if (($event->payload['type'] ?? null) !== 'invoice.payment_succeeded' || empty($invoice['id']) || (int) ($invoice['amount_paid'] ?? 0) <= 0) {
            return;
        }

        $organisation = Cashier::findBillable($invoice['customer'] ?? null);
        $paid = (int) $invoice['amount_paid'];
        // Stripe's newer API versions dropped `tax`, but both keep the totals with and without it.
        $tax = max(0, (int) ($invoice['total'] ?? 0) - (int) ($invoice['total_excluding_tax'] ?? $invoice['total'] ?? 0));
        $periodEnd = $invoice['lines']['data'][0]['period']['end'] ?? null;
        $paidAt = $invoice['status_transitions']['paid_at'] ?? null;

        // Stripe may send the same event more than once.
        Payment::updateOrCreate(['stripe_invoice_id' => $invoice['id']], [
            'organisation_id' => $organisation?->getKey(),
            'stripe_subscription_id' => $invoice['subscription'] ?? $invoice['parent']['subscription_details']['subscription'] ?? null,
            'amount' => max(0, $paid - $tax),
            'tax' => min($tax, $paid),
            'currency' => strtolower($invoice['currency'] ?? config('cashier.currency')),
            'paid_at' => $paidAt ? Carbon::createFromTimestamp($paidAt) : now(),
            'period_end' => $periodEnd ? Carbon::createFromTimestamp($periodEnd) : null,
        ]);
    }
}
