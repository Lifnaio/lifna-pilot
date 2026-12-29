<?php

namespace App\Services\Tasks;

use App\Models\Organisation;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * The task lists a person works from: the sidebar, the All tasks page and the bell. Every list is read
 * through one team's own repositories, so nothing from another team can appear in it.
 */
class TaskWorkspace
{
    public const MINE = 'mine';

    public const FEEDBACK = 'feedback';

    public const ALL = 'all';

    public const COMPLETED = 'completed';

    /** Only on the All tasks page: every archived task, finished or tidied away by hand, so none is lost. */
    public const ARCHIVED = 'archived';

    public const SCOPES = [
        self::MINE => 'My tasks',
        self::FEEDBACK => 'Needs you',
        self::ALL => 'All open tasks',
        self::COMPLETED => 'Completed tasks',
    ];

    /** The sidebar never grows past this; the All tasks page pages through the rest. */
    private const SIDEBAR_LIMIT = 40;

    public function __construct(private readonly TaskAttention $attention) {}

    /**
     * The list a person last chose stays chosen as they move between pages, so the sidebar doesn't
     * snap back to My tasks on every click.
     */
    public function scope(Request $request): string
    {
        $asked = $request->query('scope');

        // Archived is a page tab, not a sidebar list, so it isn't remembered for the sidebar.
        if ($asked === self::ARCHIVED) {
            return self::ARCHIVED;
        }

        if (is_string($asked) && isset(self::SCOPES[$asked])) {
            // The All tasks page has its own tabs, and Needs you opens one of them. Neither changes what the sidebar lists elsewhere.
            if ($request->routeIs('tasks.index')) {
                return $asked;
            }

            $request->session()->put('task_scope', $asked);

            return $asked;
        }

        $kept = $request->hasSession() ? $request->session()->get('task_scope') : null;

        return is_string($kept) && isset(self::SCOPES[$kept]) ? $kept : self::MINE;
    }

    /**
     * The repositories the sidebar can narrow to: the team's own, minus any the person can't read
     * (the access scope on repositories hides those), so the menu never names one they can't open.
     *
     * @return Collection<int, ProjectRepository>
     */
    public function repositories(Organisation $organisation): Collection
    {
        return ProjectRepository::query()->whereIn('project_id', $organisation->projects()->select('id'))->orderBy('full_name')->get(['id', 'full_name', 'provider']);
    }

    /**
     * The repository the sidebar is narrowed to. Like the list, it stays chosen between pages until
     * the person picks "Every repository"; an id from another team, or one they lost access to, is dropped.
     *
     * @param  Collection<int, ProjectRepository>  $repositories
     */
    public function repository(Request $request, Collection $repositories): ?ProjectRepository
    {
        // "Every repository" arrives as an empty value, which Laravel turns into null, so presence is what counts.
        if ($request->query->has('repo') && $request->hasSession()) {
            $asked = $request->query('repo');
            $chosen = filled($asked) ? $repositories->firstWhere('id', (int) $asked) : null;
            $chosen ? $request->session()->put('task_repository', $chosen->id) : $request->session()->forget('task_repository');

            return $chosen;
        }

        $kept = $request->hasSession() ? $request->session()->get('task_repository') : null;

        return $kept ? $repositories->firstWhere('id', (int) $kept) : null;
    }

    /**
     * Tasks in one of the four lists, each with its state and whether it needs this person, the
     * ones that need them first.
     *
     * @return Collection<int, array{task: Task, state: array<string, mixed>, mine: bool}>
     */
    public function items(User $user, Organisation $organisation, string $scope, ?string $search = null, ?int $repositoryId = null, int $limit = 500): Collection
    {
        $projects = $organisation->projects()->get(['id', 'organisation_id', 'name'])->each->setRelation('organisation', $organisation);

        if ($projects->isEmpty()) {
            return collect();
        }

        $tasks = $this->query($user, $projects->pluck('id')->all(), $scope, filled($search))
            ->when($repositoryId, fn (Builder $query) => $query->onRepository($repositoryId))
            ->when(filled($search), fn (Builder $query) => $this->search($query, (string) $search))
            ->with('latestMessage:id,task_id,role,status,error,questions', 'planReviewer:id,name', 'tester:id,name', 'creator:id,name', 'repository:id,project_id,full_name,provider', 'repositories:project_repositories.id,project_repositories.full_name')
            ->withSharedCount()
            ->latest('updated_at')
            ->limit($limit)
            ->get()
            ->each(fn (Task $task) => $task->setRelation('project', $projects->firstWhere('id', $task->project_id)));

        $items = $this->attention->forUser($user, $tasks);

        return $scope === self::FEEDBACK ? $items->where('mine', true)->values() : $items;
    }

    /** How many open tasks on a repository this person can see. */
    public function openOn(User $user, ProjectRepository $repository): int
    {
        return $this->query($user, [$repository->project_id], self::ALL)->onRepository($repository->id)->count();
    }

    /**
     * Every word has to match something about the task: its title, its ticket, or who is testing it or reviewing its plan.
     * The task the text names exactly comes first, so a limit never leaves it out.
     *
     * @param  Builder<Task>  $query
     */
    private function search(Builder $query, string $search): void
    {
        foreach (preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $like = '%'.addcslashes($word, '%_\\').'%';
            $query->where(fn (Builder $match) => $match
                ->where('title', 'like', $like)
                ->orWhere('external_id', 'like', $like)
                ->orWhereHas('tester', fn (Builder $person) => $person->where('name', 'like', $like))
                ->orWhereHas('planReviewer', fn (Builder $person) => $person->where('name', 'like', $like)));
        }

        $exact = mb_strtolower(trim($search));
        $number = TicketReference::number($search);
        $query->orderByRaw(
            'case when lower(external_id) = ? or external_id like ? or external_id like ? then 0 when lower(title) = ? then 1 else 2 end',
            [$exact, $number ? "%#{$number}" : $exact, $number ? "%-{$number}" : $exact, $exact],
        );
    }

    /** Whether the text names this task: its ticket, its ticket's number, or its whole title. */
    public function named(Task $task, string $search): bool
    {
        $number = TicketReference::number($search);
        $ticket = mb_strtolower((string) $task->external_id);

        return in_array(mb_strtolower(trim($search)), array_filter([$ticket, mb_strtolower($task->title)]), true)
            || ($number && preg_match('/[#-]'.$number.'$/', $ticket) === 1);
    }

    /**
     * What waits on this person in the teams they don't have open, for the bell. A muted team is left out, as it is from the
     * number on the app icon, so the two agree.
     *
     * @return Collection<int, array{team: Organisation, items: Collection<int, array{task: Task, state: array<string, mixed>, mine: bool}>}>
     */
    public function waitingElsewhere(User $user, ?Organisation $open): Collection
    {
        return $user->organisations()->wherePivot('push_muted', false)->when($open, fn ($teams) => $teams->whereKeyNot($open->id))->orderBy('name')->get()
            ->map(fn (Organisation $team) => ['team' => $team, 'items' => $this->items($user, $team, self::FEEDBACK)])
            ->filter(fn (array $group) => $group['items']->isNotEmpty())
            ->values();
    }

    /**
     * Who the task waits on now, for the All tasks page's Waiting on column: this person, Pilot, a named
     * teammate, or no one once it is done.
     *
     * @param  array{task: Task, state: array<string, mixed>, mine: bool}  $item
     */
    public function next(array $item, User $user): ?string
    {
        $task = $item['task'];
        $state = $item['state'];
        $owner = $task->created_by === $user->id ? 'You' : ($task->creator?->name ?? 'The task owner');

        return match (true) {
            $state['group'] === TaskAttention::DONE => null,
            $state['group'] === TaskAttention::WORKING => 'Pilot',
            $item['mine'] => 'You',
            $state['reason'] === 'someone_else' => $state['holder'] ?? 'Someone else',
            $state['reason'] === 'review' => 'Reviewers',
            in_array($state['reason'], TaskAttention::APPROVALS, true) => 'An approver',
            default => $owner,
        };
    }

    /**
     * How many tasks each of the four lists holds, for the All tasks page's tabs. Needs
     * you depends on each task's state, so it is worked out from the open tasks themselves.
     *
     * @param  Collection<int, array<string, mixed>>|null  $open  the All open list, when already loaded
     * @return array<string, int>
     */
    public function counts(User $user, Organisation $organisation, ?Collection $open = null): array
    {
        $projectIds = $organisation->projects()->pluck('id')->all();

        if ($projectIds === []) {
            return array_fill_keys([...array_keys(self::SCOPES), self::ARCHIVED], 0);
        }

        $open ??= $this->items($user, $organisation, self::ALL);

        return [
            self::MINE => $this->query($user, $projectIds, self::MINE)->count(),
            self::FEEDBACK => $open->where('mine', true)->count(),
            self::ALL => $this->query($user, $projectIds, self::ALL)->count(),
            self::COMPLETED => $this->query($user, $projectIds, self::COMPLETED)->count(),
            self::ARCHIVED => $this->query($user, $projectIds, self::ARCHIVED)->count(),
        ];
    }

    /**
     * The tasks in one list, before search and ordering. Feedback starts from every open task:
     * which of them wait on this person is decided per task afterwards.
     *
     * @param  list<int>  $projectIds
     * @return Builder<Task>
     */
    private function query(User $user, array $projectIds, string $scope, bool $search = false): Builder
    {
        return Task::query()->pickedUp()
            ->whereIn('project_id', $projectIds)
            ->accessibleTo($user)
            // Merged tasks archive themselves, so Completed is the history and keeps them; a search looks everywhere.
            ->when(! in_array($scope, [self::COMPLETED, self::ARCHIVED], true) && ! $search, fn (Builder $query) => $query->notArchived())
            ->when($scope === self::ARCHIVED, fn (Builder $query) => $query->whereNotNull('archived_at'))
            ->when($scope === self::COMPLETED, fn (Builder $query) => $query->finishedWork())
            ->when(! in_array($scope, [self::COMPLETED, self::ARCHIVED], true) && ! $search, fn (Builder $query) => $query->openWork())
            ->when($scope === self::MINE, fn (Builder $query) => $query->where(fn (Builder $mine) => $mine
                ->where('created_by', $user->id)
                ->orWhere('ticket_assignee_user_id', $user->id)
                ->orWhereHas('collaborators', fn (Builder $people) => $people->whereKey($user->id))));
    }

    /**
     * The sidebar's list: grouped by who holds the task, with everything that needs this person
     * kept visible however long the rest is.
     *
     * @return array{groups: list<array{key: string, title: string, items: Collection<int, array<string, mixed>>}>, more: int, needsYou: int, waiting: Collection<int, array<string, mixed>>}
     */
    public function sidebar(User $user, Organisation $organisation, string $scope, ?int $repositoryId = null): array
    {
        $items = $this->items($user, $organisation, $scope, repositoryId: $repositoryId);
        // The bell counts everything waiting on this person, whichever list or repository the sidebar is showing.
        $waiting = in_array($scope, [self::ALL, self::FEEDBACK], true) && ! $repositoryId
            ? $items->where('mine', true)->values()
            : $this->items($user, $organisation, self::FEEDBACK);
        $shown = $items->take(max(self::SIDEBAR_LIMIT, $items->where('mine', true)->count()));

        if (in_array($scope, [self::COMPLETED, self::ARCHIVED], true)) {
            $groups = [['key' => 'done', 'title' => $scope === self::ARCHIVED ? 'Archived' : 'Completed', 'items' => $shown->values()]];
        } else {
            // Three holders, as designed: this person, Pilot, or anyone else (a teammate, a tester, a reviewer on GitHub).
            // Each row's own label says what it is waiting for, so the group heading doesn't have to.
            $held = $shown->groupBy(fn (array $item) => TaskAttention::holder($item));
            $groups = [
                ['key' => 'you', 'title' => TaskAttention::NAMES[TaskAttention::NEEDS_YOU], 'items' => $held->get(TaskAttention::NEEDS_YOU, collect())],
                ['key' => 'pilot', 'title' => TaskAttention::NAMES[TaskAttention::WORKING], 'items' => $held->get(TaskAttention::WORKING, collect())],
                ['key' => 'others', 'title' => TaskAttention::NAMES[TaskAttention::IN_REVIEW], 'items' => $held->get(TaskAttention::IN_REVIEW, collect())],
            ];
        }

        return [
            'groups' => array_values(array_filter($groups, fn (array $group) => $group['items']->isNotEmpty())),
            'more' => max(0, $items->count() - $shown->count()),
            'needsYou' => $waiting->count(),
            'waiting' => $waiting,
        ];
    }
}
