<?php

namespace App\Services\Tasks;

use App\Models\Organisation;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * The task lists a person works from: the sidebar and the All tasks page. Every list is read
 * through the team's own repositories, so nothing from another team can appear in it.
 */
class TaskWorkspace
{
    public const MINE = 'mine';

    public const FEEDBACK = 'feedback';

    public const ALL = 'all';

    public const COMPLETED = 'completed';

    public const SCOPES = [
        self::MINE => 'My tasks',
        self::FEEDBACK => 'Awaiting my feedback',
        self::ALL => 'All accessible tasks',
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

        if (is_string($asked) && isset(self::SCOPES[$asked])) {
            $request->session()->put('task_scope', $asked);

            return $asked;
        }

        $kept = $request->hasSession() ? $request->session()->get('task_scope') : null;

        return is_string($kept) && isset(self::SCOPES[$kept]) ? $kept : self::MINE;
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

        $tasks = Task::query()->pickedUp()->notArchived()
            ->whereIn('project_id', $projects->pluck('id'))
            ->accessibleTo($user)
            ->when($scope === self::COMPLETED,
                fn (Builder $query) => $query->whereIn('status', [...Task::FINISHED, ...Task::DONE_WITHOUT_CHANGE]),
                fn (Builder $query) => $query->whereNotIn('status', [...Task::FINISHED, ...Task::DONE_WITHOUT_CHANGE]))
            ->when($scope === self::MINE, fn (Builder $query) => $query->where(fn (Builder $mine) => $mine
                ->where('created_by', $user->id)
                ->orWhere('ticket_assignee_user_id', $user->id)
                ->orWhereHas('collaborators', fn (Builder $people) => $people->whereKey($user->id))))
            ->when($repositoryId, fn (Builder $query) => $query->onRepository($repositoryId))
            ->when(filled($search), fn (Builder $query) => $query->where(fn (Builder $match) => $match
                ->where('title', 'like', '%'.addcslashes((string) $search, '%_\\').'%')
                ->orWhere('external_id', 'like', '%'.addcslashes((string) $search, '%_\\').'%')))
            ->with('latestMessage:id,task_id,role,status', 'planReviewer:id,name', 'tester:id,name', 'repository:id,project_id,full_name,provider')
            ->withSharedCount()
            ->latest('updated_at')
            ->limit($limit)
            ->get()
            ->each(fn (Task $task) => $task->setRelation('project', $projects->firstWhere('id', $task->project_id)));

        $items = $this->attention->forUser($user, $tasks);

        return $scope === self::FEEDBACK ? $items->where('mine', true)->values() : $items;
    }

    /**
     * The sidebar's list: grouped by who holds the task, with everything that needs this person
     * kept visible however long the rest is.
     *
     * @return array{groups: list<array{key: string, title: string, items: Collection<int, array<string, mixed>>}>, more: int, needsYou: int, waiting: Collection<int, array<string, mixed>>}
     */
    public function sidebar(User $user, Organisation $organisation, string $scope): array
    {
        $items = $this->items($user, $organisation, $scope);
        // The bell counts everything waiting on this person, whichever list the sidebar is showing.
        $waiting = in_array($scope, [self::ALL, self::FEEDBACK], true)
            ? $items->where('mine', true)->values()
            : $this->items($user, $organisation, self::FEEDBACK);
        $shown = $items->take(max(self::SIDEBAR_LIMIT, $items->where('mine', true)->count()));

        if ($scope === self::COMPLETED) {
            $groups = [['key' => 'done', 'title' => 'Completed', 'items' => $shown->values()]];
        } else {
            // Three holders, as designed: this person, Pilot, or anyone else (a teammate, a tester, a reviewer on GitHub).
            // Each row's own label says what it is waiting for, so the group heading doesn't have to.
            [$mine, $rest] = $shown->partition(fn (array $item) => $item['mine'] && $item['state']['reason'] !== 'someone_else');
            [$working, $others] = $rest->partition(fn (array $item) => $item['state']['reason'] !== 'someone_else' && $item['state']['group'] === TaskAttention::WORKING);
            $groups = [
                ['key' => 'you', 'title' => 'Needs you', 'items' => $mine->values()],
                ['key' => 'pilot', 'title' => 'Pilot is working', 'items' => $working->values()],
                ['key' => 'others', 'title' => 'With someone else', 'items' => $others->values()],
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
