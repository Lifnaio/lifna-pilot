<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;

class HomeController extends Controller
{
    public function __invoke(Request $request): View|RedirectResponse
    {
        if ($request->user()) {
            return redirect()->route('dashboard');
        }

        return view('home', [
            'canRegister' => Route::has('register'),
            // Prices only mean something where Lifna charges for Pilot; a self-hosted install has no plans or limits.
            'billing' => config('pilot.billing.enabled'),
            'seatPrice' => config('pilot.billing.seat_price'),
            'starter' => config('pilot.billing.starter'),
        ]);
    }
}
