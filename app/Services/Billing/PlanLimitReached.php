<?php

namespace App\Services\Billing;

use Illuminate\Http\RedirectResponse;
use InvalidArgumentException;

/**
 * Extends InvalidArgumentException so the places that already show a service's refusal to the
 * person (invitations, Jira pickup) show this one too.
 */
class PlanLimitReached extends InvalidArgumentException
{
    public function render(): RedirectResponse
    {
        return back()->withInput()->with('error', $this->getMessage());
    }
}
