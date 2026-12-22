<?php

namespace App\Services\Tasks;

use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Stop while Pilot writes a change. Writing happens off the request, so the stop is a promise the
 * implementer keeps: it looks before pushing anything and gives up once the change is marked
 * stopped. Nothing pushed before the stop is undone, and Try again starts the change afresh.
 */
class TaskStopper
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function stop(Task $task, User $actor): void
    {
        $stopped = DB::transaction(function () use ($task, $actor): bool {
            // Only the build's own progress message, and only while it is still running.
            $progress = $task->messages()->where('role', TaskMessage::ROLE_ASSISTANT)
                ->where('status', TaskMessage::STATUS_PENDING)->reorder('id', 'desc')->lockForUpdate()->first();

            if ($task->status !== Task::STATUS_IMPLEMENTING || ! $progress) {
                return false;
            }

            $progress->update(['status' => TaskMessage::STATUS_FAILED,
                'error' => TaskMessage::STOPPED_BY."{$actor->name}. Nothing more is pushed. Try again to write the change afresh, or reply to adjust the plan."]);
            Task::whereKey($task->id)->where('status', Task::STATUS_IMPLEMENTING)->update(['status' => Task::STATUS_APPROVED]);

            return true;
        });

        if (! $stopped) {
            throw new InvalidArgumentException('Pilot isn\'t writing a change for this task right now.');
        }

        $this->audit->record($task->project->organisation, $actor, 'task.stopped', $task, ['title' => $task->title]);
    }

    /** True once someone has stopped this run: its progress message is no longer pending. */
    public static function wasStopped(TaskMessage $progress): bool
    {
        return TaskMessage::whereKey($progress->id)->value('status') !== TaskMessage::STATUS_PENDING;
    }
}
