<?php

namespace App\Models\Concerns;

use App\Models\ProjectRepository;
use App\Models\Scopes\RepositoryAccessScope;
use App\Models\Task;
use App\Models\TaskRepository;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A task that works on several repositories has one conversation and one plan, and a "leg" in each
 * repository: its branch, pull request, reviews and checks there.
 *
 * A leg is the task seen from one repository. It is a Task whose repository, branch, pull request
 * and checks are that repository's, so everything that already works on a task's pull request
 * (writing the change, reading checks, following reviews, noticing a merge) works on each leg
 * without knowing there are others. Saving a leg writes its own fields to its row and the rest to
 * the task. A task with one repository is its own only leg and behaves exactly as before.
 */
trait WorksAcrossRepositories
{
    /** Set when this instance stands for one repository of a multi-repository task. */
    public ?TaskRepository $leg = null;

    /**
     * Set while Pilot builds one repository of several: a pull request opening there must not move the
     * whole task to review while later repositories are still being written.
     */
    public bool $buildingAcross = false;

    /**
     * The task once per repository, in merge order. A single-repository task returns itself.
     *
     * @return Collection<int, Task>
     */
    public function legs(): Collection
    {
        if ($this->leg !== null || ! $this->exists) {
            return new Collection([$this]);
        }

        $rows = $this->legRows();

        return $rows->count() < 2 ? new Collection([$this]) : $rows->map(fn (TaskRepository $row) => $this->legFor($row))->values();
    }

    /** The leg in one repository, or null when the task has a single repository or doesn't work there. */
    public function legIn(int $repositoryId): ?Task
    {
        return $this->legs()->first(fn (Task $leg) => $leg->leg !== null && $leg->project_repository_id === $repositoryId);
    }

    /**
     * For a task with several repositories, the one its latest merge-conflict notice is about, or
     * failing that the first with an open pull request. A single-repository task returns itself.
     */
    public function conflictedLeg(): Task
    {
        if ($this->leg !== null || $this->legs()->count() < 2) {
            return $this;
        }

        $notice = $this->messages()->where('external_id', 'like', 'conflicts:%')->reorder('id', 'desc')->value('external_id');
        $named = $notice !== null && preg_match('/#(\d+)$/', $notice, $match) ? $this->legIn((int) $match[1]) : null;

        return $named?->hasOpenPullRequest() ? $named : ($this->openLegs()->first() ?? $this);
    }

    /** @return Collection<int, Task> the legs whose pull request is open */
    public function openLegs(): Collection
    {
        return $this->legs()->filter(fn (Task $leg) => $leg->hasOpenPullRequest())->values();
    }

    /**
     * Tasks, or legs of tasks, whose open pull request is this one on GitHub.
     *
     * @return Collection<int, Task>
     */
    public static function forGitHubPullRequest(int $githubRepositoryId, int $number): Collection
    {
        return static::forPullRequests(fn ($query) => $query->where('pull_request_number', $number), $githubRepositoryId);
    }

    /** @return Collection<int, Task> */
    public static function forGitHubBranch(int $githubRepositoryId, string $branch): Collection
    {
        return static::forPullRequests(fn ($query) => $query->where('branch', $branch)->whereNotNull('pull_request_number'), $githubRepositoryId);
    }

    /** @return Collection<int, Task> */
    private static function forPullRequests(callable $match, int $githubRepositoryId): Collection
    {
        $inRepository = fn ($query) => $query->where('github_repository_id', $githubRepositoryId);

        $found = static::query()->whereNotIn('status', Task::FINISHED)->where($match)->whereHas('repository', $inRepository)->get()
            // The main repository's leg, when the task has others.
            ->map(fn (Task $task) => $task->legIn($task->project_repository_id) ?? $task);

        $rows = TaskRepository::query()->where('primary', false)->where($match)->whereHas('repository', $inRepository)
            ->whereHas('task', fn ($query) => $query->whereNotIn('status', Task::FINISHED))->with('task')->get();

        foreach ($rows as $row) {
            if ($leg = $row->task?->legIn($row->project_repository_id)) {
                $found->push($leg);
            }
        }

        return $found->filter(fn (Task $task) => ! in_array($task->status, Task::FINISHED, true))->values();
    }

    /** @return \Illuminate\Support\Collection<int, TaskRepository> */
    private function legRows(): \Illuminate\Support\Collection
    {
        return TaskRepository::query()->where('task_id', $this->id)
            ->with(['repository' => fn ($query) => $query->withoutGlobalScope(RepositoryAccessScope::class)->with('installation')])
            ->orderByRaw('merge_order is null')->orderBy('merge_order')->orderByDesc('primary')->orderBy('id')->get()
            ->filter(fn (TaskRepository $row) => $row->repository !== null)->values();
    }

    private function legFor(TaskRepository $row): Task
    {
        $attributes = $this->getAttributes();
        $attributes['project_repository_id'] = $row->project_repository_id;

        // The main repository's pull request is also on the task, where single-repository code reads it.
        if (! $row->primary) {
            foreach (TaskRepository::OWN as $field) {
                $attributes[$field] = $row->getAttributes()[$field] ?? null;
            }
        }

        // Merged or closed here, while the task itself may still be waiting on other repositories.
        if (in_array($row->status, Task::FINISHED, true) && ! in_array($this->status, Task::FINISHED, true)) {
            $attributes['status'] = $row->status;
        }

        $leg = $this->newFromBuilder($attributes);
        $leg->leg = $row;
        $leg->setRelations(array_diff_key($this->getRelations(), ['repository' => true, 'repositories' => true]));
        $leg->setRelation('repository', $row->repository);

        return $leg;
    }

    public function save(array $options = []): bool
    {
        return $this->leg === null ? parent::save($options) : $this->saveLeg();
    }

    /** A leg read again from the database is still that repository's leg. */
    public function fresh($with = [])
    {
        if ($this->leg === null) {
            return parent::fresh($with);
        }

        $fresh = Task::query()->withoutGlobalScope(RepositoryAccessScope::class)->find($this->id)?->legIn($this->leg->project_repository_id);

        // The repository is the leg's own, so it is never loaded again from the task's.
        return $fresh?->loadMissing(array_values(array_diff((array) $with, ['repository', 'repository.installation'])));
    }

    public function refresh()
    {
        if ($this->leg === null) {
            return parent::refresh();
        }

        if ($fresh = $this->fresh()) {
            $this->setRawAttributes($fresh->getAttributes(), true);
            $this->leg = $fresh->leg;
            $this->setRelations(['repository' => $fresh->repository]);
        }

        return $this;
    }

    private function saveLeg(): bool
    {
        $dirty = $this->getDirty();
        unset($dirty['project_repository_id']);

        if ($dirty === []) {
            return true;
        }

        $own = array_intersect_key($dirty, array_flip(TaskRepository::OWN));
        $rest = array_diff_key($dirty, $own);

        if (in_array($rest['status'] ?? null, Task::FINISHED, true)) {
            // One repository's pull request merging or closing doesn't finish or archive the task: settle() decides that.
            $own['status'] = $rest['status'];
            unset($rest['status'], $rest['archived_at']);
        } elseif (($rest['status'] ?? null) === Task::STATUS_PR_OPEN && ($own['pull_request_number'] ?? $this->pull_request_number) !== null) {
            $own['status'] = Task::STATUS_PR_OPEN;

            if ($this->buildingAcross) {
                unset($rest['status']);
            }
        }

        DB::transaction(function () use ($own, $rest) {
            $row = TaskRepository::query()->lockForUpdate()->findOrFail($this->leg->id);
            $row->setRawAttributes([...$row->getAttributes(), ...$own])->save();
            $this->leg = $row->setRelation('repository', $this->leg->repository);

            $task = Task::query()->withoutGlobalScope(RepositoryAccessScope::class)->lockForUpdate()->findOrFail($this->id);
            $task->setRawAttributes([...$task->getAttributes(), ...$rest, ...($row->primary ? array_diff_key($own, ['status' => true]) : [])]);
            $task->settle();
        });

        $this->syncOriginal();

        return true;
    }

    /**
     * Brings a multi-repository task's own state in line with its repositories: how many pull
     * requests are open, and whether the task is finished. It is done only when every pull request
     * Pilot opened for it has merged; a repository the plan left unchanged doesn't hold it up.
     */
    public function settle(): void
    {
        $rows = TaskRepository::query()->where('task_id', $this->id)->get();

        if ($rows->count() > 1) {
            $opened = $rows->whereNotNull('pull_request_number');
            $open = $opened->filter(fn (TaskRepository $row) => $row->isOpen());
            // A repository the plan hasn't reached yet may still get a pull request.
            $waiting = $rows->contains(fn (TaskRepository $row) => $row->pull_request_number === null && $row->status !== TaskRepository::STATUS_UNCHANGED);
            $this->open_pull_requests = $open->count();

            if ($opened->isNotEmpty() && $open->isEmpty() && ! $waiting && ! in_array($this->status, Task::FINISHED, true)) {
                if ($opened->every(fn (TaskRepository $row) => $row->status === Task::STATUS_MERGED)) {
                    $this->status = Task::STATUS_MERGED;
                    $this->merged_at = $opened->max('merged_at');
                    $this->archived_at ??= now();
                } elseif ($opened->every(fn (TaskRepository $row) => $row->status === Task::STATUS_PR_CLOSED)) {
                    $this->status = Task::STATUS_PR_CLOSED;
                }
            }
        }

        parent::save();
    }

    /** The repository a later one in the merge order is still waiting for, if any. */
    public function waitsForMerge(): ?ProjectRepository
    {
        if ($this->leg === null) {
            return null;
        }

        return Task::query()->withoutGlobalScope(RepositoryAccessScope::class)->find($this->id)?->legs()
            ->takeUntil(fn (Task $leg) => $leg->leg->id === $this->leg->id)
            ->first(fn (Task $leg) => $leg->leg->isOpen())?->repository;
    }
}
