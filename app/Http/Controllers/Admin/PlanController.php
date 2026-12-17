<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Organisation;
use App\Services\Billing\PlanGrants;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class PlanController extends Controller
{
    public function __construct(private readonly PlanGrants $grants) {}

    public function grantFreePlan(Request $request, Organisation $organisation): RedirectResponse
    {
        $data = $request->validate([
            'ends_on' => ['nullable', 'date', 'after:today'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $endsAt = filled($data['ends_on'] ?? null) ? Carbon::parse($data['ends_on']) : null;
        $this->grants->grantFreePlan($request->user(), $organisation, $endsAt, $data['note'] ?? null);

        return $this->back($organisation, 'Gave '.$organisation->name.' the Team plan for free'.($endsAt ? ' until '.$endsAt->format('j F Y') : '').'.');
    }

    public function endFreePlan(Request $request, Organisation $organisation): RedirectResponse
    {
        $this->grants->endFreePlan($request->user(), $organisation);

        return $this->back($organisation, 'Ended the free plan. Starter limits apply to new work unless the team pays.');
    }

    public function grantDiscount(Request $request, Organisation $organisation): RedirectResponse
    {
        $data = $request->validate([
            'percent' => ['required', 'integer', 'between:1,100'],
            'months' => ['nullable', 'integer', 'between:1,36'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $months = isset($data['months']) ? (int) $data['months'] : null;
        $this->grants->grantDiscount($request->user(), $organisation, (int) $data['percent'], $months, $data['note'] ?? null);

        return $this->back($organisation, "Gave {$organisation->name} {$data['percent']}% off the Team plan".($months ? ' for '.trans_choice(':count month|:count months', $months) : '').'.');
    }

    public function removeDiscount(Request $request, Organisation $organisation): RedirectResponse
    {
        $this->grants->removeDiscount($request->user(), $organisation);

        return $this->back($organisation, 'Removed the discount. The next invoice is at the full price.');
    }

    private function back(Organisation $organisation, string $status): RedirectResponse
    {
        return redirect()->route('admin.teams.show', $organisation)->with('status', $status);
    }
}
