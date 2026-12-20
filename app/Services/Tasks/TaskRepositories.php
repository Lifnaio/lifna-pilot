<?php

namespace App\Services\Tasks;

use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * The repositories a task works on beyond its main one. A task only ever spans repositories of its
 * own team, and adding one is audited because it widens what the task's people can read.
 */
class TaskRepositories
{
    /** More than this and a task is too wide to plan or review as one piece of work. */
    public const LIMIT = 5;

    public function __construct(private readonly AuditLogger $audit) {}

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

        $this->audit->record($task->project->organisation, $actor, 'task.repository_added', $task, ['repository' => $repository->full_name]);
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
