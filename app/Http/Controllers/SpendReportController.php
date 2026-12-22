<?php

namespace App\Http\Controllers;

use App\Services\AuditLogger;
use App\Services\CurrentOrganisation;
use App\Services\Reports\SpendReport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SpendReportController extends Controller
{
    private const PERIODS = ['7d' => 'Last 7 days', '30d' => 'Last 30 days', 'month' => 'This month', 'last_month' => 'Last month'];

    public function show(Request $request, CurrentOrganisation $current, SpendReport $report): View
    {
        $organisation = $current->for($request->user());
        abort_unless($organisation, 404);
        $this->authorize('viewReports', $organisation);

        $period = array_key_exists($request->query('period'), self::PERIODS) ? $request->query('period') : '30d';
        [$from, $to] = match ($period) {
            '7d' => [now()->subDays(6)->startOfDay(), now()],
            'month' => [now()->startOfMonth(), now()],
            'last_month' => [now()->subMonthNoOverflow()->startOfMonth(), now()->subMonthNoOverflow()->endOfMonth()],
            default => [now()->subDays(29)->startOfDay(), now()],
        };

        $projects = $organisation->projects()->orderBy('name')->get(['id', 'name']);
        $projectId = $projects->firstWhere('id', $request->integer('project'))?->id;

        return view('reports.spend', [
            'organisation' => $organisation,
            'periods' => self::PERIODS,
            'period' => $period,
            'from' => $from,
            'to' => $to,
            'projects' => $projects,
            'projectId' => $projectId,
            'report' => $report->for($organisation, $from, $to, $projectId),
            'monthToDate' => $report->monthToDate($organisation),
        ]);
    }

    public function updateBudget(Request $request, CurrentOrganisation $current, AuditLogger $audit): RedirectResponse
    {
        $organisation = $current->for($request->user());
        abort_unless($organisation, 404);
        $this->authorize('viewReports', $organisation);

        $data = $request->validate([
            'monthly_ai_budget' => ['nullable', 'numeric', 'min:1', 'max:1000000'],
            'pause_at_budget' => ['sometimes', 'boolean'],
        ]);

        $organisation->update([
            'monthly_ai_budget' => $data['monthly_ai_budget'] ?? null,
            'pause_at_budget' => $request->boolean('pause_at_budget') && filled($data['monthly_ai_budget'] ?? null),
        ]);

        $audit->record($organisation, $request->user(), 'organisation.ai_budget_changed', $organisation, [
            'monthly_ai_budget' => $organisation->monthly_ai_budget,
            'pause_at_budget' => $organisation->pause_at_budget,
        ]);

        return back()->with('status', 'Budget saved.');
    }
}
