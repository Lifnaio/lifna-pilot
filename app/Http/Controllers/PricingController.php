<?php

namespace App\Http\Controllers;

use App\Services\Billing\LaunchOffer;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;

class PricingController extends Controller
{
    public function __invoke(LaunchOffer $launchOffer): View
    {
        // A self-hosted install has no plans or limits, so it has no pricing page either.
        abort_unless(config('pilot.billing.enabled'), 404);

        return view('pricing', [
            'canRegister' => Route::has('register'),
            'seatPrice' => config('pilot.billing.seat_price'),
            'launchOffer' => $launchOffer->running() ? $launchOffer : null,
            'starter' => config('pilot.billing.starter'),
        ]);
    }
}
