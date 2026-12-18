<?php

namespace App\Http\Controllers;

use App\Services\Reports\DashboardLayout;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DashboardLayoutController extends Controller
{
    public function update(Request $request, DashboardLayout $layout): RedirectResponse
    {
        $card = ['string', Rule::in(array_keys(DashboardLayout::CARDS))];
        $validated = $request->validate([
            'main' => ['nullable', 'array', 'max:20'],
            'main.*' => $card,
            'side' => ['nullable', 'array', 'max:20'],
            'side.*' => $card,
            'hidden' => ['nullable', 'array', 'max:20'],
            'hidden.*' => $card,
        ]);

        $layout->save($request->user(), $validated);

        return to_route('dashboard')->with('status', 'Your Dashboard layout is saved.');
    }

    public function destroy(Request $request, DashboardLayout $layout): RedirectResponse
    {
        $layout->reset($request->user());

        return to_route('dashboard')->with('status', 'Your Dashboard is back to the standard layout.');
    }
}
