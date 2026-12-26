<?php

namespace App\Services\Tasks;

use App\Models\Task;
use App\Models\TaskDesign;
use App\Models\TaskDesignSnapshot;
use App\Models\TaskPlan;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Figma\FigmaClient;
use App\Services\Figma\FigmaConnectionService;
use App\Services\Figma\FigmaException;
use App\Services\Figma\FigmaNeedsReconnect;
use App\Services\Figma\FigmaNoAccess;
use App\Services\Figma\FigmaSpec;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Notices when a frame looks different from the one a plan was written from, and leaves what to do about it to a person.
 * Figma's own notices need edit access to the file, so Pilot looks when somebody has the task open instead.
 */
class DesignChanges
{
    // Asking when a file last changed is cheap. Reading it again is not: a viewer has about 20 reads a month.
    private const CHECK_EVERY_MINUTES = 10;

    private const READ_EVERY_MINUTES = 60;

    public function __construct(
        private readonly TaskDesigns $designs,
        private readonly FigmaClient $figma,
        private readonly FigmaConnectionService $connections,
        private readonly PlanService $plans,
        private readonly TaskService $tasks,
        private readonly AuditLogger $audit,
    ) {}

    /** Whether opening this task should ask Figma about its designs. */
    public function isDue(Task $task): bool
    {
        return $this->designs->isAvailable() && ! $this->isFinished($task) && ! $task->isWaitingForPickup() && $this->dueDesigns($task)->isNotEmpty();
    }

    /** Asks Figma whether the task's files have changed, and saves a copy of any frame that looks different now. */
    public function check(Task $task): bool
    {
        if (! $this->isDue($task)) {
            return false;
        }

        $saved = false;

        foreach ($this->dueDesigns($task)->groupBy(fn (TaskDesign $design) => "{$design->user_id} {$design->file_key}") as $designs) {
            // Two people with the task open ask Figma once between them.
            $claimed = TaskDesign::query()->whereKey($designs->modelKeys())->where(fn ($query) => $this->unchecked($query))->update(['checked_at' => now()]);
            $user = $designs->first()->user;
            // Someone who has left the team no longer lends it their account.
            $connection = $claimed > 0 && $user?->can('chat', $task) ? $this->connections->for($user) : null;

            if (! $connection) {
                continue;
            }

            try {
                $meta = $this->figma->meta($connection, $designs->first()->file_key);
                [$changed, $same] = $designs->partition(fn (TaskDesign $design) => $meta['version'] !== null && $design->file_version !== $meta['version']
                    && ! ($design->read_at && $meta['edited_at']?->lte($design->read_at)));
                TaskDesign::query()->whereKey($same->modelKeys())->update(['file_version' => $meta['version']]);

                // The file changed, though not necessarily these frames. Left for the next check when it was read a moment ago.
                $changed = $changed->filter(fn (TaskDesign $design) => $design->read_at === null || $design->read_at->lte(now()->subMinutes(self::READ_EVERY_MINUTES)));

                if ($changed->isNotEmpty() && ! $connection->isPaused()) {
                    $saved = $this->designs->read($changed, $connection, $meta) || $saved;
                }
            } catch (FigmaNeedsReconnect) {
                $this->connections->ended($connection);
            } catch (FigmaNoAccess) {
                TaskDesign::query()->whereKey($designs->modelKeys())->update(['status' => TaskDesign::STATUS_NO_ACCESS]);
            } catch (FigmaException|InvalidArgumentException|RequestException|ConnectionException) {
                // The saved copies still stand, and the next visit asks again.
            }
        }

        return $saved;
    }

    /**
     * The designs that look different from the copies this plan was written from, unless someone has said to keep the plan.
     *
     * @return Collection<int, array{design: TaskDesign, before: ?TaskDesignSnapshot, after: TaskDesignSnapshot, description: string}>
     */
    public function since(TaskPlan $plan): Collection
    {
        if (! $plan->designs || ! in_array($plan->status, [TaskPlan::STATUS_PROPOSED, TaskPlan::STATUS_APPROVED], true)
            || $this->isFinished($plan->task) || $plan->task->status === Task::STATUS_IMPLEMENTING) {
            return collect();
        }

        $designs = $plan->task->designs()->onTask()->with('latestSnapshot')->get()->keyBy('id');

        return collect($plan->designs)->map(function (array $entry) use ($designs): ?array {
            $design = $designs[$entry['design']] ?? null;
            $after = $design?->latestSnapshot;

            if (! $after || $after->id <= max($entry['snapshot'], $entry['kept'] ?? 0)) {
                return null;
            }

            $before = TaskDesignSnapshot::query()->where('task_design_id', $design->id)->find($entry['snapshot']);

            return ['design' => $design, 'before' => $before, 'after' => $after, 'description' => FigmaSpec::describeChange($before?->spec, $after->spec)];
        })->filter()->values();
    }

    /** Someone asked for the plan to follow the design as it is now. The new plan waits for approval like any other. */
    public function update(TaskPlan $plan, User $user): void
    {
        $this->assertChanged($plan);
        // Nothing from the file goes in here: this is said in the person's name, and the agent is shown the new design anyway.
        $note = 'The design changed in Figma after this plan was written. Update the plan to match it as it is now.';

        if ($plan->status === TaskPlan::STATUS_PROPOSED && $user->can('approvePlan', $plan->task->project)) {
            $this->plans->requestChanges($plan, $user, $note);
        } else {
            $this->tasks->sendMessage($plan->task, $user, $note);
        }
    }

    /** Someone looked at the change and the plan is still right. They are asked again only if it changes again. */
    public function keep(TaskPlan $plan, User $user): void
    {
        DB::transaction(function () use ($plan, $user): void {
            Task::lockRow($plan->task_id);
            $plan->refresh();
            $changed = $this->assertChanged($plan)->keyBy(fn (array $change) => $change['design']->id);
            $plan->update(['designs' => collect($plan->designs)->map(fn (array $entry) => isset($changed[$entry['design']])
                ? [...$entry, 'kept' => $changed[$entry['design']]['after']->id] : $entry)->all()]);
            $this->audit->record($plan->task->project->organisation, $user, 'task.design_change_kept', $plan, [
                'task_id' => $plan->task_id, 'version' => $plan->version, 'designs' => $changed->map(fn (array $change) => $change['design']->label())->values()->all(),
            ]);
        });
    }

    /** @return Collection<int, array{design: TaskDesign, before: ?TaskDesignSnapshot, after: TaskDesignSnapshot, description: string}> */
    private function assertChanged(TaskPlan $plan): Collection
    {
        $changes = $plan->task->latestPlan()?->is($plan) ? $this->since($plan) : collect();

        return $changes->isEmpty() ? throw new InvalidArgumentException('This plan has already been updated, or the design has not changed since it was written.') : $changes;
    }

    /** @return Collection<int, TaskDesign> */
    private function dueDesigns(Task $task): Collection
    {
        return $task->designs()->onTask()->where('status', TaskDesign::STATUS_OK)->whereNotNull('user_id')
            ->where(fn ($query) => $this->unchecked($query))->with('user')->get();
    }

    private function isFinished(Task $task): bool
    {
        return in_array($task->status, [...Task::FINISHED, ...Task::DONE_WITHOUT_CHANGE], true);
    }

    /** @param  Builder<TaskDesign>  $query */
    private function unchecked(Builder $query): void
    {
        $query->whereNull('checked_at')->orWhere('checked_at', '<=', now()->subMinutes(self::CHECK_EVERY_MINUTES));
    }
}
