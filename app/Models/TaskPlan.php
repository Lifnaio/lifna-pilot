<?php

namespace App\Models;

use App\Services\Tasks\PlanSections;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable(['task_id', 'task_message_id', 'version', 'body', 'test_steps', 'test_steps_posted_at', 'status', 'decided_by', 'decided_at', 'decision_note', 'target', 'builds_on', 'build', 'designs'])]
class TaskPlan extends Model
{
    public const STATUS_PROPOSED = 'proposed';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_CHANGES_REQUESTED = 'changes_requested';

    /** Decided not to be needed: nothing is built, and a comment on the ticket may stand in for it (A65). */
    public const STATUS_REJECTED = 'rejected';

    public const STATUS_SUPERSEDED = 'superseded';

    /** Recorded on a follow-up plan Pilot approved itself to fix failing checks (A17). */
    public const AUTOMATIC_CHECKS_NOTE = 'Approved automatically to fix failing checks';

    public const FIX_AND_PUSH_NOTE = 'Approved with Fix and push in the chat';

    protected function casts(): array
    {
        return ['decided_at' => 'datetime', 'test_steps_posted_at' => 'datetime', 'version' => 'integer', 'target' => 'array', 'builds_on' => 'array', 'build' => 'array', 'designs' => 'array'];
    }

    /**
     * People who have approved this version so far, for workflows that ask for more than one (A47).
     *
     * @return BelongsToMany<User, $this>
     */
    public function approvers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'task_plan_approvals')->withPivot('created_at')->orderByPivot('id');
    }

    public function wasApprovedAutomatically(): bool
    {
        return $this->status === self::STATUS_APPROVED && $this->decided_by === null && $this->decision_note === self::AUTOMATIC_CHECKS_NOTE;
    }

    /**
     * What the build has done of this plan in one repository. `parts` counts the finished parts of a plan built in
     * parts, and `rest` is set once a person has asked for the unbuilt files.
     *
     * @return array{repository: int, parts: int, written: list<string>, unbuilt: list<string>, rest: bool}
     */
    public function buildIn(int $repositoryId): array
    {
        return collect($this->build['repositories'] ?? [])->firstWhere('repository', $repositoryId)
            ?? ['repository' => $repositoryId, 'parts' => 0, 'written' => [], 'unbuilt' => [], 'rest' => false];
    }

    /** @param  array{repository: int, parts: int, written: list<string>, unbuilt: list<string>, rest: bool}  $build */
    public function recordBuild(array $build): void
    {
        $others = collect($this->build['repositories'] ?? [])->reject(fn (array $each) => $each['repository'] === $build['repository']);

        $this->update(['build' => [...$this->build ?? [], 'repositories' => [...$others->values()->all(), $build]]]);
    }

    /**
     * How many of the files the plan needs are written, out of how many. Files the build found needed no change count
     * in neither, and nor do tests it added on its own.
     *
     * @return array{0: int, 1: int}
     */
    public function builtFiles(int $unbuilt): array
    {
        $written = collect($this->build['repositories'] ?? [])->pluck('written')->flatten()->all();
        $built = count(array_filter(PlanSections::toWrite($this->body), fn (string $file) => PlanSections::covered($file, $written)));

        return [$built, $built + $unbuilt];
    }

    /** The pull request somebody else opened that this plan adds to, as people write it, such as #12. */
    public function targetLabel(): ?string
    {
        return $this->label($this->target);
    }

    /** The open pull request whose code this plan needs. */
    public function buildsOnLabel(): ?string
    {
        return $this->label($this->builds_on);
    }

    /** @param  array<string, mixed>|null  $named */
    private function label(?array $named): ?string
    {
        if ($named === null) {
            return null;
        }

        if ($named['number'] === null) {
            return 'that pull request';
        }

        $repository = $this->task->legs()->first(fn (Task $leg) => $leg->project_repository_id === $named['repository_id'])?->repository;

        return ($repository?->isGitLab() ? '!' : '#').$named['number'];
    }

    /** Who approved it, in words, for the task page and pull request comments. */
    public function approverName(): string
    {
        if ($this->wasApprovedAutomatically()) {
            return 'Pilot, to fix failing checks';
        }

        $name = $this->decider?->name ?? 'a former member';

        return $this->decision_note === self::FIX_AND_PUSH_NOTE ? "{$name} with Fix and push" : $name;
    }

    /** @return BelongsTo<Task, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
