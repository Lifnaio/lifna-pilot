<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * One repository a task works on. The task's main repository keeps its branch, pull request and
 * checks on the task itself; any other repository carries its own here.
 */
#[Fillable(['task_id', 'project_repository_id', 'primary', 'added_by', 'branch', 'pull_request_number', 'pull_request_url', 'checks_state', 'merged_at'])]
class TaskRepository extends Pivot
{
    protected $table = 'task_repositories';

    public $incrementing = true;

    protected function casts(): array
    {
        return ['primary' => 'boolean', 'merged_at' => 'datetime'];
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
