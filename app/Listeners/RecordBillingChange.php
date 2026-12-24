<?php

namespace App\Listeners;

use App\Models\Organisation;
use App\Services\AuditLogger;
use App\Services\Billing\Billing;
use App\Services\Billing\LaunchOffer;
use Carbon\CarbonImmutable;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\Events\WebhookHandled;

/** Plan changes happen in Stripe, so they reach the audit trail from Stripe's signed webhooks. */
class RecordBillingChange
{
    private const ACTIONS = [
        'customer.subscription.created' => 'billing.subscription_started',
        'customer.subscription.updated' => 'billing.subscription_updated',
        'customer.subscription.deleted' => 'billing.subscription_ended',
    ];

    public function __construct(private readonly AuditLogger $audit, private readonly LaunchOffer $launchOffer) {}

    public function handle(WebhookHandled $event): void
    {
        $action = self::ACTIONS[$event->payload['type'] ?? ''] ?? null;
        $subscription = $event->payload['data']['object'] ?? [];

        if (! $action || ! ($organisation = Cashier::findBillable($subscription['customer'] ?? null))) {
            return;
        }

        /** @var Organisation $organisation */
        $metadata = $subscription['metadata'] ?? [];

        if ($action === 'billing.subscription_started') {
            $this->launchOffer->recordFor($organisation, $metadata, CarbonImmutable::createFromTimestamp($subscription['start_date'] ?? time()));
        }

        // Stripe can report an old plan ending after a new one started, and that must not touch the new one's offer.
        if ($action === 'billing.subscription_ended' && ! $organisation->subscribed(Billing::SUBSCRIPTION)) {
            $this->launchOffer->forget($organisation);
        }

        $this->audit->record($organisation, null, $action, null, array_filter([
            'status' => $subscription['status'] ?? null,
            'seats' => $subscription['quantity'] ?? $subscription['items']['data'][0]['quantity'] ?? null,
            'price' => $subscription['items']['data'][0]['price']['id'] ?? null,
            'go_live_offer_percent' => $action === 'billing.subscription_started' ? ($metadata['launch_percent'] ?? null) : null,
            'cancel_at_period_end' => ($subscription['cancel_at_period_end'] ?? false) ?: null,
        ], fn ($value) => $value !== null));
    }
}
