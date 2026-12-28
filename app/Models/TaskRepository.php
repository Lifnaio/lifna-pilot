<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * One repository a task works on. A task with a single repository keeps its branch, pull request
 * and checks on the task itself. A task with several keeps each repository's here, the main one
 * included, and reads them through Task::legs().
 */
#[Fillable(['task_id', 'project_repository_id', 'primary', 'merge_order', 'added_by', 'status', 'branch', 'pull_request_number', 'pull_request_url', 'pull_request_draft', 'pull_request_reviews', 'pull_request_author', 'pull_request_followed_at', 'checks_state', 'checks_sha', 'checks_failing', 'checks_ignored', 'merged_at', 'implemented_plan_id'])]
class TaskRepository extends Pivot
{
    /** The approved plan needed no change in this repository, so no pull request is expected from it. */
    public const STATUS_UNCHANGED = 'unchanged';

    /** What each repository of a multi-repository task holds for itself, under the same names as on the task. */
    public const OWN = ['branch', 'pull_request_number', 'pull_request_url', 'pull_request_draft', 'pull_request_reviews', 'pull_request_author', 'pull_request_followed_at', 'checks_state', 'checks_sha', 'checks_failing', 'checks_ignored', 'merged_at'];

    protected $table = 'task_repositories';

    public $incrementing = true;

    protected function casts(): array
    {
        return ['primary' => 'boolean', 'merged_at' => 'datetime', 'pull_request_draft' => 'boolean', 'pull_request_reviews' => 'array', 'checks_ignored' => 'array', 'pull_request_followed_at' => 'datetime'];
    }

    /** Pilot opened, or took over, a pull request here and nobody has merged or closed it. */
    public function isOpen(): bool
    {
        return $this->pull_request_number !== null && ! in_array($this->status, Task::FINISHED, true);
    }

    /** @return BelongsTo<Task, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** @return BelongsTo<ProjectRepository, $this> */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(ProjectRepository::class, 'project_repository_id');
    }
}
