<?php

namespace App\Http\Controllers;

use App\Models\Organisation;
use App\Services\AuditLogger;
use App\Services\Billing\Billing;
use App\Services\Billing\LaunchOffer;
use App\Services\CurrentOrganisation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Stripe\Exception\ApiErrorException;

class BillingController extends Controller
{
    public function __construct(
        private readonly CurrentOrganisation $current,
        private readonly Billing $billing,
        private readonly AuditLogger $audit,
        private readonly LaunchOffer $launchOffer,
    ) {}

    public function show(Request $request): View
    {
        $organisation = $this->organisation($request);
        $subscription = $organisation->subscription(Billing::SUBSCRIPTION);

        return view('settings.billing', [
            'organisation' => $organisation,
            'onTeamPlan' => $this->billing->onTeamPlan($organisation),
            'freePlan' => $organisation->hasFreePlan() && ! $this->billing->paying($organisation),
            'subscription' => $subscription,
            'yearly' => $subscription?->hasPrice((string) config('pilot.billing.prices.yearly')) ?? false,
            'paidSeats' => $this->billing->paidSeats($organisation),
            'usage' => $this->billing->starterUsage($organisation),
            'overLimits' => $this->billing->overLimits($organisation),
            'seatPrice' => config('pilot.billing.seat_price'),
            'launchOffer' => $this->launchOffer->availableTo($organisation) ? $this->launchOffer : null,
            'launchPriceEnds' => $this->launchOffer->endsFor($organisation),
            'hasLaunchPrice' => $this->launchOffer->isLaunchCoupon($organisation->stripe_coupon_id),
            'justSubscribed' => $request->query('checkout') === 'done',
        ]);
    }

    public function checkout(Request $request): RedirectResponse
    {
        $organisation = $this->organisation($request);
        $data = $request->validate(['interval' => ['required', Rule::in(Billing::INTERVALS)]]);

        if ($this->billing->onTeamPlan($organisation)) {
            return back()->with('status', 'This team is already on the Team plan.');
        }

        if (blank(config("pilot.billing.prices.{$data['interval']}"))) {
            return back()->with('error', 'Paid plans aren\'t set up on this installation yet.');
        }

        try {
            $url = $this->billing->checkoutUrl($organisation, $request->user(), $data['interval']);
        } catch (ApiErrorException $e) {
            Log::warning('Stripe checkout failed.', ['organisation_id' => $organisation->id, 'reason' => $e->getMessage()]);

            return back()->with('error', 'Stripe couldn\'t start the checkout. Please try again in a moment.');
        }

        $this->audit->record($organisation, $request->user(), 'billing.checkout_started', $organisation, ['interval' => $data['interval']]);

        return redirect()->away($url);
    }

    public function portal(Request $request): RedirectResponse
    {
        $organisation = $this->organisation($request);
        abort_unless($organisation->hasStripeId(), 404);

        try {
            return redirect()->away($this->billing->portalUrl($organisation));
        } catch (ApiErrorException $e) {
            Log::warning('Stripe billing portal failed.', ['organisation_id' => $organisation->id, 'reason' => $e->getMessage()]);

            return back()->with('error', 'Stripe couldn\'t open your billing details. Please try again in a moment.');
        }
    }

    private function organisation(Request $request): Organisation
    {
        abort_unless($this->billing->enabled(), 404);
        $organisation = $this->current->for($request->user());
        abort_unless($organisation, 404);
        $this->authorize('manageBilling', $organisation);

        return $organisation;
    }
}
