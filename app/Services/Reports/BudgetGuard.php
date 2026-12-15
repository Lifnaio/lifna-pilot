<?php

namespace App\Services\Reports;

use App\Models\Organisation;

class BudgetGuard
{
    public function __construct(private readonly SpendReport $spend) {}

    /** The message to show when the team chose to pause agent work at its monthly budget, or null. */
    public function blockReason(Organisation $organisation): ?string
    {
        if (! $organisation->pause_at_budget || ! $organisation->monthly_ai_budget) {
            return null;
        }

        $budget = (float) $organisation->monthly_ai_budget;

        return $this->spend->monthToDate($organisation) >= $budget
            ? 'This team has reached its monthly AI budget of '.AiCurrency::format($budget).'. An owner or admin can raise it under Usage and spend.'
            : null;
    }
}
