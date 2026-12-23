<?php

namespace App\Services\Tasks;

use App\Models\Task;
use App\Models\User;
use App\Services\AuditLogger;
use InvalidArgumentException;

/**
 * Tidies a task out of sight without losing anything: its chat, plans, screenshots and spend stay,
 * and nothing on GitHub, GitLab or Jira is touched, so it can be restored as it was.
 */
class TaskArchive
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function archive(Task $task, User $actor): void
    {
        // The agent would carry on pushing to a pull request nobody can see in their lists.
        if ($task->status === Task::STATUS_IMPLEMENTING) {
            throw new InvalidArgumentException('Pilot is writing a change for this task. Archive it once that has finished.');
        }

        // The workflow makes testing after merging a gate, so the task isn't done until someone records a pass.
        if ($task->awaitsTestingAfterMerge()) {
            throw new InvalidArgumentException('This task\'s workflow needs testing to pass after merging before the task is done. Record a pass, or hand it to a tester, first.');
        }

        if ($task->isArchived()) {
            return;
        }

        $task->update(['archived_at' => now()]);
        if ($task->status === Task::STATUS_MERGED) {
            // Putting a finished task away deals with the ticket comment it was waiting on too.
            $task->jiraCommentRead();
        }
        $this->audit->record($task->project->organisation, $actor, 'task.archived', $task, ['title' => $task->title]);
    }

    public function restore(Task $task, User $actor): void
    {
        if (! $task->isArchived()) {
            return;
        }

        $task->update(['archived_at' => null]);
        $this->audit->record($task->project->organisation, $actor, 'task.restored', $task, ['title' => $task->title]);
    }
}
