<?php

namespace App\Services\Billing;

use App\Models\Organisation;
use Carbon\CarbonImmutable;

/**
 * The go-live offer for teams choosing the Team plan for the first time (decision A83).
 * One Stripe coupon is shared by every team on the same terms, so its id says what the terms are.
 */
class LaunchOffer
{
    private const COUPON_PREFIX = 'pilot-launch-';

    public function running(): bool
    {
        return config('pilot.billing.enabled')
            && $this->percent() > 0 && $this->percent() < 100
            && $this->months() > 0
            && now()->lte($this->endsOn()->endOfDay());
    }

    /** Only a team's first Team plan, so cancelling and coming back doesn't start the offer again. */
    public function availableTo(Organisation $organisation): bool
    {
        return $this->running()
            && ! $organisation->hasDiscount()
            && ! $organisation->subscriptions()->where('type', Billing::SUBSCRIPTION)->exists();
    }

    public function percent(): int
    {
        return (int) config('pilot.billing.launch_offer.percent');
    }

    public function months(): int
    {
        return (int) config('pilot.billing.launch_offer.months');
    }

    /** The last day a team can take the offer, in UK time. */
    public function endsOn(): CarbonImmutable
    {
        return CarbonImmutable::parse(config('pilot.billing.launch_offer.ends_on'), 'Europe/London');
    }

    /**
     * What a seat costs each month while the offer applies. Pass a team's own percentage once it has joined,
     * as the offer may have changed since.
     *
     * @return array{monthly: float, yearly: float}
     */
    public function seatPrice(?int $percent = null): array
    {
        return array_map(
            fn (int|float $price) => round($price * (100 - ($percent ?? $this->percent())) / 100, 2),
            config('pilot.billing.seat_price'),
        );
    }

    public function couponId(?int $percent = null, ?int $months = null): string
    {
        return self::COUPON_PREFIX.($percent ?? $this->percent()).'-'.($months ?? $this->months()).'m';
    }

    /** A team's own coupon can be deleted with its discount; this one belongs to every team on the offer. */
    public function isLaunchCoupon(?string $couponId): bool
    {
        return $couponId !== null && str_starts_with($couponId, self::COUPON_PREFIX);
    }

    /**
     * Carried on the Stripe subscription, so the webhook knows which terms the team signed up on
     * even if the offer changed or ended while its owner was at checkout.
     *
     * @return array<string, string>
     */
    public function metadata(): array
    {
        return ['launch_percent' => (string) $this->percent(), 'launch_months' => (string) $this->months()];
    }

    /** Keeps the offer on the team, so the billing page and income report know about it. */
    public function recordFor(Organisation $organisation, array $metadata, CarbonImmutable $startedAt): void
    {
        $percent = (int) ($metadata['launch_percent'] ?? 0);
        $months = (int) ($metadata['launch_months'] ?? 0);

        if ($percent < 1 || $months < 1 || $organisation->hasDiscount()) {
            return;
        }

        $organisation->forceFill([
            'discount_percent' => $percent,
            'discount_months' => $months,
            'discount_granted_at' => $startedAt,
            'stripe_coupon_id' => $this->couponId($percent, $months),
        ])->save();
    }

    /** Without this, a team that cancelled and came back would check out with the shared coupon again. */
    public function forget(Organisation $organisation): void
    {
        if (! $this->isLaunchCoupon($organisation->stripe_coupon_id)) {
            return;
        }

        $organisation->forceFill([
            'discount_percent' => null,
            'discount_months' => null,
            'discount_granted_at' => null,
            'stripe_coupon_id' => null,
        ])->save();
    }

    /** When a team's go-live offer stops, or null when it isn't on one or it has already stopped. */
    public function endsFor(Organisation $organisation): ?CarbonImmutable
    {
        if (! $this->isLaunchCoupon($organisation->stripe_coupon_id) || ! $organisation->discount_granted_at || ! $organisation->discount_months) {
            return null;
        }

        $ends = $organisation->discount_granted_at->toImmutable()->addMonthsNoOverflow($organisation->discount_months);

        return $ends->isFuture() ? $ends : null;
    }
}
