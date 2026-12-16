<?php

namespace App\Services\Tasks;

use App\Models\Task;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Workflows\WorkflowService;

/**
 * Whether the agent may look at the live site on a task: search its error logs and read site watching's
 * numbers. The repository supplies the connection and filters; each task is switched on or off, starting
 * from its workflow, so the agent only reaches the live site when someone wants it to.
 */
class TaskLiveSite
{
    public function __construct(
        private readonly WorkflowService $workflows,
        private readonly AuditLogger $audit,
    ) {}

    public function isOn(Task $task): bool
    {
        return $task->live_site ?? $this->workflows->settingsFor($task)->liveSite;
    }

    /** Whether the task's repository has anything set up for the switch to turn on. */
    public function available(Task $task): bool
    {
        $repository = $task->repository;

        return $repository !== null && ($repository->log_scope !== null || $repository->watch_site);
    }

    public function set(Task $task, User $actor, bool $on): void
    {
        $from = $this->isOn($task);
        $task->update(['live_site' => $on]);

        if ($from !== $on) {
            $this->audit->record($task->project->organisation, $actor, $on ? 'task.live_site_on' : 'task.live_site_off', $task);
        }
    }
}
