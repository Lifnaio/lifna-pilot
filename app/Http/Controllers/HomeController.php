<?php

namespace App\Http\Controllers;

use App\Services\Billing\Billing;
use App\Services\Billing\LaunchOffer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;

class HomeController extends Controller
{
    public function __invoke(Request $request, LaunchOffer $launchOffer, Billing $billing): View|RedirectResponse
    {
        if ($request->user()) {
            return redirect()->route('dashboard');
        }

        return view('home', [
            'canRegister' => Route::has('register'),
            // Prices only mean something where Lifna charges for Pilot; a self-hosted install has no plans or limits.
            'billing' => config('pilot.billing.enabled'),
            'seatPrice' => config('pilot.billing.seat_price'),
            'launchOffer' => $launchOffer->running() ? $launchOffer : null,
            'trialDays' => $billing->trialDays(),
            'starter' => config('pilot.billing.starter'),
        ]);
    }
}
