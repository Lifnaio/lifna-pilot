<?php

namespace App\Services\Billing;

use App\Models\Organisation;
use App\Models\User;
use App\Services\AuditLogger;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Laravel\Cashier\Subscription;
use Stripe\Exception\ApiErrorException;

/**
 * Free plans and discounts that a super admin gives a team or personal workspace (decision A39).
 * A free plan lives only in Pilot; a discount is a Stripe coupon, so invoices and VAT show it.
 * Each change lands in that team's audit trail.
 */
class PlanGrants
{
    public function __construct(
        private readonly Billing $billing,
        private readonly StripeCoupons $coupons,
        private readonly AuditLogger $audit,
        private readonly LaunchOffer $launchOffer,
    ) {}

    public function grantFreePlan(User $admin, Organisation $organisation, ?CarbonInterface $endsAt, ?string $note): void
    {
        $this->assertBillingOn();

        // Stripe would keep charging a paying team, so the admin cancels that plan first or gives 100% off.
        if ($this->billing->paying($organisation) && ! $organisation->subscription(Billing::SUBSCRIPTION)->onGracePeriod()) {
            throw ValidationException::withMessages(['free_plan' => 'This team pays through Stripe. Cancel its plan in Stripe first, or give it a 100% discount instead.']);
        }

        $organisation->forceFill([
            'free_plan_granted_at' => now(),
            'free_plan_ends_at' => $endsAt?->copy()->endOfDay(),
            'plan_note' => $note,
        ])->save();

        $this->audit->record($organisation, $admin, 'platform.free_plan_granted', $organisation, [
            'ends_at' => $organisation->free_plan_ends_at?->toDateString(),
        ]);
    }

    public function endFreePlan(User $admin, Organisation $organisation): void
    {
        if ($organisation->free_plan_granted_at === null) {
            return;
        }

        $organisation->forceFill(['free_plan_granted_at' => null, 'free_plan_ends_at' => null])->save();

        $this->audit->record($organisation, $admin, 'platform.free_plan_ended', $organisation);
    }

    /** A team on Starter gets the discount when it next checks out; a paying team gets it from its next invoice. */
    public function grantDiscount(User $admin, Organisation $organisation, int $percent, ?int $months, ?string $note): void
    {
        $this->assertBillingOn();

        $subscription = $this->liveSubscription($organisation);
        $previous = $organisation->hasDiscount() ? ['coupon' => $organisation->stripe_coupon_id, 'percent' => $organisation->discount_percent] : null;

        $couponId = $this->stripe(fn () => $this->coupons->create($organisation, $percent, $months), $organisation);

        try {
            // Applying replaces the subscription's discounts, so an earlier one comes off in the same call.
            if ($subscription) {
                $this->stripe(fn () => $this->coupons->apply($subscription, $couponId), $organisation);
            }
        } catch (ValidationException $e) {
            rescue(fn () => $this->coupons->delete($couponId), report: false);

            throw $e;
        }

        if ($previous) {
            $this->discardCoupon($previous['coupon']);
        }

        $organisation->forceFill([
            'discount_percent' => $percent,
            'discount_months' => $months,
            'discount_granted_at' => now(),
            'stripe_coupon_id' => $couponId,
            'plan_note' => $note,
        ])->save();

        $this->audit->record($organisation, $admin, 'platform.discount_granted', $organisation, [
            'percent' => $percent,
            'months' => $months,
            'applied_to_subscription' => $subscription !== null,
            'replaced_percent' => $previous['percent'] ?? null,
        ]);
    }

    public function removeDiscount(User $admin, Organisation $organisation): void
    {
        if (! $organisation->hasDiscount()) {
            return;
        }

        $percent = $organisation->discount_percent;
        $couponId = $organisation->stripe_coupon_id;

        if ($subscription = $this->liveSubscription($organisation)) {
            $this->stripe(fn () => $this->coupons->removeFrom($subscription), $organisation);
        }

        // The discount is already off the subscription, so a coupon Stripe won't delete is harmless: nobody can type it.
        $this->discardCoupon($couponId);

        $organisation->forceFill([
            'discount_percent' => null,
            'discount_months' => null,
            'discount_granted_at' => null,
            'stripe_coupon_id' => null,
        ])->save();

        $this->audit->record($organisation, $admin, 'platform.discount_removed', $organisation, ['percent' => $percent]);
    }

    private function liveSubscription(Organisation $organisation): ?Subscription
    {
        $subscription = $organisation->subscription(Billing::SUBSCRIPTION);

        return $subscription && ! $subscription->ended() ? $subscription : null;
    }

    private function discardCoupon(string $couponId): void
    {
        if (! $this->launchOffer->isLaunchCoupon($couponId)) {
            rescue(fn () => $this->coupons->delete($couponId), report: false);
        }
    }

    private function assertBillingOn(): void
    {
        if (! $this->billing->enabled()) {
            throw ValidationException::withMessages(['plan' => 'Billing is off on this installation, so every team already has everything.']);
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $call
     * @return T
     */
    private function stripe(callable $call, Organisation $organisation): mixed
    {
        try {
            return $call();
        } catch (ApiErrorException $e) {
            Log::warning('Stripe discount change failed.', ['organisation_id' => $organisation->id, 'reason' => $e->getMessage()]);

            throw ValidationException::withMessages(['discount' => 'Stripe couldn\'t change the discount. Nothing was changed; please try again in a moment.']);
        }
    }
}
