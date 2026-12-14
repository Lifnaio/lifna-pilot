<?php

namespace App\Services\Admin;

use App\Models\Organisation;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Services\Reports\SpendReport;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Figures across every team for the super admin area. Counts and estimated costs only: task
 * chats, plans, code and credentials never appear here.
 */
class PlatformOverview
{
    public function __construct(private readonly SpendReport $spend) {}

    /** @return array<string, mixed> */
    public function summary(): array
    {
        $spend = $this->spend->perOrganisation(now()->startOfMonth(), now());
        $lastMonth = $this->spend->perOrganisation(now()->subMonthNoOverflow()->startOfMonth(), now()->subMonthNoOverflow()->endOfMonth());

        return [
            'teams' => Organisation::where('personal', false)->count(),
            'workspaces' => Organisation::where('personal', true)->count(),
            'users' => User::count(),
            'new_users' => User::where('created_at', '>=', now()->subDays(30))->count(),
            'projects' => Project::count(),
            'tasks' => Task::count(),
            'tasks_this_month' => Task::where('created_at', '>=', now()->startOfMonth())->count(),
            'merged' => Task::where('status', Task::STATUS_MERGED)->count(),
            'spend_month' => round($spend->sum(), 2),
            'spend_last_month' => round($lastMonth->sum(), 2),
            'top_spenders' => Organisation::whereIn('id', $spend->sortDesc()->keys()->take(5))->get(['id', 'name', 'personal'])
                ->map(fn (Organisation $o) => ['organisation' => $o, 'cost' => $spend[$o->id]])
                ->sortByDesc('cost')
                ->values(),
        ];
    }

    public function teams(?string $search): LengthAwarePaginator
    {
        $spend = $this->spend->perOrganisation(now()->startOfMonth(), now());

        $teams = Organisation::query()
            ->withCount(['members', 'projects'])
            ->addSelect(['tasks_count' => Task::selectRaw('count(*)')
                ->join('projects', 'projects.id', '=', 'tasks.project_id')
                ->whereColumn('projects.organisation_id', 'organisations.id')])
            ->when(filled($search), fn ($q) => $q->where('name', 'like', '%'.addcslashes((string) $search, '%_\\').'%'))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString();

        $teams->getCollection()->each(fn (Organisation $o) => $o->setAttribute('spend_month', $spend[$o->id] ?? 0.0));

        return $teams;
    }

    /** @return array<string, mixed> */
    public function team(Organisation $organisation): array
    {
        $spend = fn ($from, $to) => $this->spend->perOrganisation($from, $to)[$organisation->id] ?? 0.0;

        return [
            'members' => $organisation->members()->orderBy('name')->get(['users.id', 'users.name', 'users.email']),
            'projects' => $organisation->projects()->withCount('tasks')->orderBy('name')->get(['id', 'organisation_id', 'name', 'created_at']),
            'spend_month' => $spend(now()->startOfMonth(), now()),
            'spend_30d' => $spend(now()->subDays(29)->startOfDay(), now()),
            'connections' => [
                'GitHub' => $organisation->githubInstallations()->exists(),
                'Jira' => $organisation->hasJiraSite(),
                'AI provider' => $organisation->aiCredentials()->exists(),
                'Hosting' => $organisation->hostingConnections()->exists(),
            ],
        ];
    }

    public function users(?string $search): LengthAwarePaginator
    {
        $term = '%'.addcslashes((string) $search, '%_\\').'%';

        return User::query()
            ->withCount('organisations')
            // Only database sessions record when someone was last active.
            ->when(config('session.driver') === 'database', fn ($q) => $q->addSelect(['last_active' => DB::table('sessions')->selectRaw('max(last_activity)')->whereColumn('sessions.user_id', 'users.id')]))
            ->when(filled($search), fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', $term)->orWhere('email', 'like', $term)))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString();
    }
}
