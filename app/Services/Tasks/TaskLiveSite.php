<?php

namespace App\Services\Tasks;

use App\Models\Task;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Logs\LogProviders;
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
        private readonly LogProviders $logProviders,
    ) {}

    public function isOn(Task $task): bool
    {
        return $task->live_site ?? $this->workflows->settingsFor($task)->liveSite;
    }

    /** Whether the task's repository has anything set up for the switch to turn on. */
    public function available(Task $task): bool
    {
        $repository = $task->repository;

        return $repository !== null && ($repository->log_provider !== null || $repository->watch_site);
    }

    /**
     * The log service's name when the team has connected one but the task's repository has no filters
     * linked to it, so the sidebar can say where to set it up instead of showing nothing.
     */
    public function logsNotSetUp(Task $task): ?string
    {
        $repository = $task->repository;

        if ($repository === null || $repository->log_provider !== null) {
            return null;
        }

        $connected = $task->project->organisation->logConnections()->pluck('provider');

        return collect($this->logProviders->all())->first(fn ($provider) => $connected->contains($provider->key()))?->name();
    }

    /** What the switch is called on this task, naming only what its repository has set up. */
    public function label(Task $task): string
    {
        $repository = $task->repository;
        $logs = $repository?->log_provider !== null;

        return match (true) {
            $logs && $repository->watch_site => 'Live server logs and monitoring',
            $logs => 'Live server logs ('.($this->logProviders->find($repository->log_provider)?->name() ?? 'logs').')',
            default => 'Live site monitoring',
        };
    }

    /** The label for a sentence or a button, such as "live server logs" in "Turn on live server logs". */
    public function shortLabel(Task $task): string
    {
        return lcfirst(preg_replace('/ \(.*\)$/', '', $this->label($task)));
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
