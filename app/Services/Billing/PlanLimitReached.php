<?php

namespace App\Services\Billing;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Extends InvalidArgumentException so the places that already show a service's refusal to the
 * person (Jira pickup) show this one too. It is expected, not a fault, so it never goes to the error log.
 */
class PlanLimitReached extends InvalidArgumentException implements ShouldntReport
{
    public function render(Request $request): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $this->getMessage(), 'plan_limit' => true], 422);
        }

        return back()->withInput()->with('error', $this->getMessage())->with('plan_limit', true);
    }
}
