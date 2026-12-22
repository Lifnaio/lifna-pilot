<?php

namespace App\Services\Admin;

use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\SupportRequest;
use App\Models\Task;
use App\Models\User;
use App\Services\Reports\SpendReport;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * Figures across every team for the super admin area. Counts and estimated costs only: task
 * chats, plans, code and credentials never appear here.
 */
class PlatformOverview
{
    public function __construct(private readonly SpendReport $spend, private readonly IncomeReport $income) {}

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
            'tasks' => Task::count(),
            'tasks_this_month' => Task::where('created_at', '>=', now()->startOfMonth())->count(),
            'merged' => Task::where('status', Task::STATUS_MERGED)->count(),
            'spend_month' => round($spend->sum(), 2),
            'spend_last_month' => round($lastMonth->sum(), 2),
            'top_spenders' => Organisation::whereIn('id', $spend->sortDesc()->keys()->take(5))->get(['id', 'name', 'personal'])
                ->map(fn (Organisation $o) => ['organisation' => $o, 'cost' => $spend[$o->id]])
                ->sortByDesc('cost')
                ->values(),
            'active_teams' => Project::whereHas('tasks', fn ($q) => $q->where('created_at', '>=', now()->startOfMonth()))->distinct()->count('organisation_id'),
            'merged_this_month' => Task::where('status', Task::STATUS_MERGED)->where('merged_at', '>=', now()->startOfMonth())->count(),
            'merge_rate' => $this->mergeRate(),
            'income' => $this->income->summary(),
            'support' => $this->support(),
            'activity' => $this->activity(30),
        ];
    }

    /**
     * Estimated AI spend for every team and workspace this month, highest first, with last month beside it.
     *
     * @return array{month: float, last_month: float, rows: Collection<int, array{organisation: Organisation, cost: float, last: float}>}
     */
    public function usage(): array
    {
        $spend = $this->spend->perOrganisation(now()->startOfMonth(), now());
        $last = $this->spend->perOrganisation(now()->subMonthNoOverflow()->startOfMonth(), now()->subMonthNoOverflow()->endOfMonth());
        $ids = $spend->keys()->merge($last->keys())->unique();

        return [
            'month' => round($spend->sum(), 2),
            'last_month' => round($last->sum(), 2),
            'rows' => Organisation::whereIn('id', $ids)->get(['id', 'name', 'personal'])
                ->map(fn (Organisation $o) => ['organisation' => $o, 'cost' => (float) ($spend[$o->id] ?? 0), 'last' => (float) ($last[$o->id] ?? 0)])
                ->sortByDesc('cost')->values(),
        ];
    }

    /**
     * Income, and every team a super admin has given a free plan or a discount, so grants are reviewed in one place.
     *
     * @return array{income: mixed, grants: Collection<int, Organisation>}
     */
    public function billing(): array
    {
        return [
            'income' => $this->income->summary(),
            'grants' => Organisation::query()->whereNotNull('free_plan_granted_at')->orWhereNotNull('discount_percent')->orderBy('name')->get(),
        ];
    }

    /** Of the pull requests that ended, how many were merged rather than closed, as a whole percentage. */
    private function mergeRate(): ?int
    {
        $ended = Task::whereIn('status', Task::FINISHED)->count();

        return $ended > 0 ? (int) round(Task::where('status', Task::STATUS_MERGED)->count() / $ended * 100) : null;
    }

    /** @return array<string, mixed> Counts only: what people wrote stays in the operator's inbox. */
    private function support(): array
    {
        $month = SupportRequest::where('created_at', '>=', now()->startOfMonth());

        return [
            'month' => (clone $month)->count(),
            'last_month' => SupportRequest::whereBetween('created_at', [now()->subMonthNoOverflow()->startOfMonth(), now()->subMonthNoOverflow()->endOfMonth()])->count(),
            'total' => SupportRequest::count(),
            'topics' => (clone $month)->selectRaw('topic, count(*) as total')->groupBy('topic')->pluck('total', 'topic')
                ->map(fn ($total, $topic) => ['label' => SupportRequest::TOPICS[$topic] ?? 'Other', 'total' => (int) $total])
                ->sortByDesc('total')
                ->values(),
            'not_emailed' => SupportRequest::whereNull('emailed_at')->count(),
        ];
    }

    /** @return array{labels: list<string>, tasks: list<int>, users: list<int>, support: list<int>} One value per day, oldest first. */
    private function activity(int $days): array
    {
        $from = now()->subDays($days - 1)->startOfDay();
        // Grouped here rather than in SQL, because SQLite and MySQL name their date functions differently.
        $perDay = fn ($query) => $query->where('created_at', '>=', $from)->pluck('created_at')
            ->countBy(fn ($at) => Carbon::parse($at)->toDateString());

        $tasks = $perDay(Task::query());
        $users = $perDay(User::query());
        $support = $perDay(SupportRequest::query());

        $series = ['labels' => [], 'tasks' => [], 'users' => [], 'support' => []];
        for ($day = $from->copy(); $day <= now(); $day->addDay()) {
            $key = $day->toDateString();
            $series['labels'][] = $day->format('j M');
            $series['tasks'][] = $tasks[$key] ?? 0;
            $series['users'][] = $users[$key] ?? 0;
            $series['support'][] = $support[$key] ?? 0;
        }

        return $series;
    }

    /** @return array{teams: int, workspaces: int} */
    public function teamCounts(): array
    {
        $counts = Organisation::query()->selectRaw('personal, count(*) as total')->groupBy('personal')->pluck('total', 'personal');

        return ['teams' => (int) ($counts[0] ?? 0), 'workspaces' => (int) ($counts[1] ?? 0)];
    }

    /** Real teams, or with $personal the one-person workspaces, which would otherwise crowd the list. */
    public function teams(?string $search, bool $personal = false): LengthAwarePaginator
    {
        $spend = $this->spend->perOrganisation(now()->startOfMonth(), now());

        $teams = Organisation::query()
            ->withCount('members')
            ->addSelect(['repositories_count' => ProjectRepository::selectRaw('count(*)')
                ->join('projects', 'projects.id', '=', 'project_repositories.project_id')
                ->whereColumn('projects.organisation_id', 'organisations.id'),
                'tasks_count' => Task::selectRaw('count(*)')
                    ->join('projects', 'projects.id', '=', 'tasks.project_id')
                    ->whereColumn('projects.organisation_id', 'organisations.id')])
            ->where('personal', $personal)
            // Workspaces are named after their owner, so two people with the same name look alike without an email.
            ->when($personal, fn ($q) => $q->with('members:users.id,users.email'))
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
            'members' => $organisation->members()->orderBy('name')->get(['users.id', 'users.name', 'users.email', 'users.github_user_id']),
            // Counts, not names: a repository's name can say who a team's client is.
            'repositories' => ProjectRepository::query()->whereRelation('project', 'organisation_id', $organisation->id)->count(),
            'tasks' => Task::query()->whereRelation('project', 'organisation_id', $organisation->id)->count(),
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
            ->when(filled($search), fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', $term)->orWhere('email', 'like', $term)))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString();
    }

    /** @return Collection<int, Organisation> */
    public function teamsOf(User $user): Collection
    {
        return $user->organisations()->withCount('members')->orderBy('name')->get();
    }
}
