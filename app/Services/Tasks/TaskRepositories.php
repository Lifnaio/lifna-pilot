<?php

namespace App\Services\Tasks;

use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Scopes\RepositoryAccessScope;
use App\Models\Task;
use App\Models\TaskPlan;
use App\Models\TaskRepository;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Repositories\RepositoryAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The repositories a task works on beyond its main one. A task only ever spans repositories of its
 * own team, and adding one is audited because it widens what the task's people can read.
 */
class TaskRepositories
{
    /** More than this and a task is too wide to plan or review as one piece of work. */
    public const LIMIT = 5;

    /** Says nothing about which one or why: a removed repository, a hidden one and another team's must read the same. */
    public const UNAVAILABLE = 'One or more of the repositories you chose can\'t be used any more. They may have been removed, or your access may have changed. Check the repositories below, then try again.';

    public function __construct(private readonly AuditLogger $audit, private readonly RepositoryAccess $access) {}

    /**
     * The repositories someone chose for a new task, in the order they chose them. All of them or none: a task never starts
     * on part of what was asked for. The host is asked again when Pilot's answer is old, since the form may have been open a while.
     *
     * @param  iterable<int|string>  $ids
     * @return Collection<int, ProjectRepository>
     *
     * @throws InvalidArgumentException
     */
    public function chosen(Organisation $organisation, User $user, iterable $ids): Collection
    {
        $ids = collect($ids)->map(fn ($id) => (int) $id)->unique()->values();
        $found = ProjectRepository::query()->whereIn('project_id', $organisation->projects()->select('id'))->whereKey($ids->all())
            ->with('project', 'installation')->get()
            ->each(fn (ProjectRepository $repository) => $repository->project->setRelation('organisation', $organisation))
            ->keyBy('id');

        if ($found->count() !== $ids->count() || ! $found->every(fn (ProjectRepository $repository) => $this->access->verify($user, $repository))) {
            throw new InvalidArgumentException(self::UNAVAILABLE);
        }

        if ($ids->count() > self::LIMIT) {
            throw new InvalidArgumentException('A task can work on up to '.self::LIMIT.' repositories.');
        }

        return $ids->map(fn (int $id) => $found->get($id));
    }

    /**
     * @param  iterable<ProjectRepository>  $repositories
     *
     * @throws InvalidArgumentException when one belongs to another team
     */
    public function assertSameTeam(Project $project, iterable $repositories): void
    {
        $ids = collect($repositories)->pluck('project_id')->unique();
        $inTeam = Project::query()->where('organisation_id', $project->organisation_id)->whereIn('id', $ids)->count();

        if ($inTeam !== $ids->count()) {
            throw new InvalidArgumentException('A task can only work on repositories of its own team.');
        }
    }

    public function add(Task $task, ProjectRepository $repository, User $actor): void
    {
        $this->assertSameTeam($task->project, [$repository]);

        if ($task->project_repository_id === null) {
            throw new InvalidArgumentException('Choose the main repository before adding others.');
        }

        if ($task->repositories()->whereKey($repository->id)->exists()) {
            return;
        }

        if ($task->repositories()->count() >= self::LIMIT) {
            throw new InvalidArgumentException('A task can work on up to '.self::LIMIT.' repositories. Split the work into another task for more.');
        }

        $task->repositories()->attach($repository->id, ['primary' => false, 'added_by' => $actor->id]);
        DB::table('task_removed_repositories')->where('task_id', $task->id)->where('project_repository_id', $repository->id)->delete();

        $this->audit->record($task->project->organisation, $actor, 'task.repository_added', $task, ['repository' => $repository->full_name]);
    }

    /**
     * Takes a repository off a task. When it was the main one, the next in merge order takes its place. The workflow stays
     * as it is, so removing a repository never loosens what the task has to pass, and the people who could not open the
     * task because of this repository still can't: the conversation may quote its code. PlanService::removeRepository()
     * decides whether it may go and what happens to the plan.
     */
    public function remove(Task $task, ProjectRepository $repository, User $actor): void
    {
        $rows = TaskRepository::query()->where('task_id', $task->id)->with(['repository' => fn ($query) => $query->withoutGlobalScope(RepositoryAccessScope::class)])
            ->orderByRaw('merge_order is null')->orderBy('merge_order')->orderByDesc('primary')->orderBy('id')->get();
        $row = $rows->firstWhere('project_repository_id', $repository->id);
        $rest = $rows->reject(fn (TaskRepository $other) => $other->project_repository_id === $repository->id);
        $main = null;

        if ($task->project_repository_id === $repository->id) {
            $main = $rest->first(fn (TaskRepository $other) => $other->repository?->project_id === $task->project_id)
                ?? throw new InvalidArgumentException('Add the right repository first, then remove this one.');
            $main->update(['primary' => true]);
            // The main repository's branch and pull request are also on the task (see WorksAcrossRepositories).
            $task->update(['project_repository_id' => $main->project_repository_id, ...$main->only(TaskRepository::OWN)]);
        }

        $row->delete();
        // A task with one repository keeps its pull request on itself, and this count at nought.
        $task->update(['open_pull_requests' => $rest->count() > 1 ? $rest->filter(fn (TaskRepository $other) => $other->isOpen())->count() : 0]);

        DB::table('task_removed_repositories')->insertOrIgnore(['task_id' => $task->id, 'project_repository_id' => $repository->id, 'removed_by' => $actor->id, 'created_at' => now()]);

        $this->audit->record($task->project->organisation, $actor, 'task.repository_removed', $task, array_filter([
            'repository' => $repository->full_name, 'pull_request' => $row->pull_request_number, 'main_is_now' => $main?->repository?->full_name,
        ]));
    }

    /**
     * The repositories a plan changes where Pilot already knows it can't open a pull request, so people hear it before they
     * approve and not after.
     *
     * @return Collection<int, ProjectRepository>
     */
    public function cannotWrite(Task $task, TaskPlan $plan): Collection
    {
        $repositories = $task->repositories()->with('gitlabConnection.user')->get();

        return $repositories->filter(fn (ProjectRepository $repository) => $repository->isGitLab() && $repository->gitlabConnection?->onlyReads()
            && ($repositories->count() === 1 || PlanSections::expectsChange($plan->body, $repository->full_name)))->values();
    }

    /**
     * Sets the order people are asked to merge a task's pull requests in, from repository names. Names
     * the task doesn't work on are ignored, and repositories left out keep their place after the named
     * ones. The agent proposes an order with its plan, which is model output: it can only reorder the
     * task's own repositories. A repository whose pull request is already open or merged is not moved.
     *
     * @param  list<string>  $names
     */
    public function order(Task $task, array $names, ?User $actor = null): void
    {
        $rows = TaskRepository::query()->where('task_id', $task->id)->with('repository')->orderByRaw('merge_order is null')->orderBy('merge_order')->orderByDesc('primary')->orderBy('id')->get();
        $names = array_values(array_unique(array_filter(array_map(fn ($name) => trim((string) $name, " \t-*`"), $names))));

        if ($rows->count() < 2 || $names === [] || $rows->contains(fn (TaskRepository $row) => $row->pull_request_number !== null)) {
            return;
        }

        $named = collect($names)->map(fn (string $name) => $rows->first(fn (TaskRepository $row) => $row->repository?->full_name === $name))->filter();
        $ordered = $named->concat($rows->reject(fn (TaskRepository $row) => $named->contains('id', $row->id)))->values();

        if ($ordered->pluck('id')->all() === $rows->pluck('id')->all() && $rows->every(fn (TaskRepository $row) => $row->merge_order !== null)) {
            return;
        }

        $ordered->each(fn (TaskRepository $row, int $index) => $row->update(['merge_order' => $index + 1]));

        $this->audit->record($task->project->organisation, $actor, 'task.merge_order_set', $task, ['order' => $ordered->map(fn (TaskRepository $row) => $row->repository?->full_name)->all()]);
    }

    /** Moves one of the task's repositories a place earlier or later in the merge order. */
    public function move(Task $task, ProjectRepository $repository, bool $earlier, User $actor): void
    {
        $names = $task->legs()->map(fn (Task $leg) => $leg->repository->full_name)->values();
        $at = $names->search($repository->full_name);
        $to = $at === false ? false : $at + ($earlier ? -1 : 1);

        if ($at === false || ! $names->has($to)) {
            return;
        }

        if (TaskRepository::query()->where('task_id', $task->id)->whereNotNull('pull_request_number')->exists()) {
            throw new InvalidArgumentException('The merge order is set once pull requests are open, because each one says which to merge first.');
        }

        $names = $names->all();
        [$names[$at], $names[$to]] = [$names[$to], $names[$at]];
        $this->order($task, $names, $actor);
    }

    /**
     * The team's repositories a task could also work on.
     *
     * @return Collection<int, ProjectRepository>
     */
    public function candidates(Task $task): Collection
    {
        return ProjectRepository::query()
            ->whereIn('project_id', Project::query()->where('organisation_id', $task->project->organisation_id)->select('id'))
            ->whereNotIn('id', $task->repositories()->select('project_repositories.id'))
            ->orderBy('full_name')
            ->get();
    }
}
