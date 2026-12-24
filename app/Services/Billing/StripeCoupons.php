<?php

namespace App\Services\Billing;

use App\Models\Organisation;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\Subscription;
use Stripe\Exception\InvalidRequestException;

/** The Stripe calls behind discounts and the introductory price, kept apart so tests never reach Stripe. */
class StripeCoupons
{
    /** A coupon, not a promotion code: nobody can type it at checkout, so it only reaches the team it was made for. */
    public function create(Organisation $organisation, int $percent, ?int $months): string
    {
        $coupon = Cashier::stripe()->coupons->create(array_filter([
            'percent_off' => $percent,
            'duration' => $months ? 'repeating' : 'forever',
            'duration_in_months' => $months,
            'name' => "{$percent}% off the Team plan",
            'metadata' => ['organisation_id' => (string) $organisation->id],
        ], fn ($value) => $value !== null));

        return $coupon->id;
    }

    /**
     * The one coupon behind the introductory price, made the first time a team needs it. It has no expiry in
     * Stripe: Pilot decides who gets it, and a checkout opened on the last day can still be finished.
     */
    public function ensureLaunch(LaunchOffer $offer): string
    {
        $id = $offer->couponId();

        try {
            Cashier::stripe()->coupons->create([
                'id' => $id,
                'percent_off' => $offer->percent(),
                'duration' => 'repeating',
                'duration_in_months' => $offer->months(),
                'name' => "Introductory price, {$offer->percent()}% off",
            ]);
        } catch (InvalidRequestException $e) {
            // The id carries the terms, so one that already exists is the same offer.
            if ($e->getStripeCode() !== 'resource_already_exists') {
                throw $e;
            }
        }

        return $id;
    }

    public function apply(Subscription $subscription, string $couponId): void
    {
        $subscription->applyCoupon($couponId);
    }

    public function removeFrom(Subscription $subscription): void
    {
        // An empty string is how Stripe's API clears a list.
        $subscription->updateStripeSubscription(['discounts' => '']);
    }

    /** Deleting the coupon doesn't touch discounts already on a subscription, which is why removeFrom comes first. */
    public function delete(string $couponId): void
    {
        Cashier::stripe()->coupons->delete($couponId);
    }
}
