<?php

namespace App\Services\Search;

use App\Models\Organisation;
use App\Models\Task;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** The tasks someone opened last, for the search's opening list. Kept in the session, so it ends when they sign out. */
class RecentTasks
{
    private const KEY = 'pilot.recent_tasks';

    /** More than are shown, because the open task and the ones that need this person are left out. */
    private const KEPT = 12;

    public function remember(Request $request, Task $task): void
    {
        if ($request->hasSession()) {
            $request->session()->put(self::KEY, collect([$task->id, ...$this->ids($request)])->unique()->take(self::KEPT)->values()->all());
        }
    }

    /**
     * Newest first. Each is checked again, so a task they have lost access to, or one in another team, is left out.
     *
     * @return Collection<int, Task>
     */
    public function for(Request $request, User $user, Organisation $organisation): Collection
    {
        $ids = $this->ids($request);

        return $ids === [] ? collect() : Task::query()->pickedUp()->accessibleTo($user)
            ->whereIn('project_id', $organisation->projects()->select('id'))
            ->whereKey($ids)
            ->get(['id', 'project_id', 'title', 'source', 'external_id'])
            ->sortBy(fn (Task $task) => array_search($task->id, $ids, true))->values();
    }

    /** @return list<int> */
    private function ids(Request $request): array
    {
        return $request->hasSession() ? (array) $request->session()->get(self::KEY, []) : [];
    }
}
