<?php

namespace App\Jobs;

use App\Models\Organisation;
use App\Services\Billing\Billing;
use Illuminate\Foundation\Bus\Dispatchable;

/** Runs after the response, so a slow Stripe never holds up adding or removing a member. */
class SyncBillingSeats
{
    use Dispatchable;

    public function __construct(public readonly Organisation $organisation) {}

    public function handle(Billing $billing): void
    {
        $billing->syncSeats($this->organisation);
    }
}
