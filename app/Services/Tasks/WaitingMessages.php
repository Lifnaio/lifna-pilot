<?php

namespace App\Services\Tasks;

use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Messages written while Pilot is replying or writing a change. They wait outside the conversation and join it together
 * once Pilot has finished, so they get one reply. When the run ended in a way a person has to look at first, they stay
 * waiting until that person acts.
 */
class WaitingMessages
{
    /** Pilot asked something: the messages go with the answers, rather than closing the questions unread. */
    public const HELD_QUESTIONS = 'questions';

    /** The reply failed: Try again sends them. */
    public const HELD_RETRY = 'retry';

    /** Writing the change was stopped or failed: starting anything new is the person's call. */
    public const HELD_CHANGE = 'change';

    public function __construct(private readonly AuditLogger $audit) {}

    /** Why the messages don't go on their own, or null when they will as soon as Pilot is free. */
    public function heldBy(Task $task): ?string
    {
        // Pilot's own last turn: a comment arriving from GitHub or Jira afterwards doesn't undo a stop.
        $last = $task->messages()->where('role', TaskMessage::ROLE_ASSISTANT)->reorder('id', 'desc')->first();

        return match (true) {
            $last === null => null,
            $last->status === TaskMessage::STATUS_FAILED => $this->canRetryReply($task, $last) ? self::HELD_RETRY : self::HELD_CHANGE,
            $last->hasOpenQuestions() => self::HELD_QUESTIONS,
            default => null,
        };
    }

    /**
     * Moves the waiting messages into the conversation, in the order they were written, and says whether there were any.
     * Call it with the task row locked. Each takes a new id: the conversation is ordered by id, and a reply may have
     * been written since. Someone who can no longer chat on the task has theirs left behind.
     */
    public function join(Task $task): bool
    {
        $joined = false;

        foreach ($task->waitingMessages()->with('user')->get() as $waiting) {
            if (! $this->mayStillSend($task, $waiting)) {
                continue;
            }

            $message = $task->messages()->create(['user_id' => $waiting->user_id, 'role' => TaskMessage::ROLE_USER, 'body' => $waiting->body, 'removed_images' => $waiting->removed_images]);
            // Moved before the old row goes, because deleting a message deletes what is attached to it.
            $waiting->images()->update(['task_message_id' => $message->id]);
            $waiting->files()->update(['task_message_id' => $message->id]);
            app(TaskDesigns::class)->settle($waiting, $message);
            $waiting->delete();
            $joined = true;
        }

        return $joined;
    }

    public function mayStillSend(Task $task, TaskMessage $waiting): bool
    {
        return $waiting->user !== null && $waiting->user->can('chat', $task);
    }

    /** @throws InvalidArgumentException when it has gone to Pilot in the meantime */
    public function remove(Task $task, int $messageId, User $actor): void
    {
        DB::transaction(function () use ($task, $messageId, $actor): void {
            $waiting = $this->locked($task, $messageId);
            // Its author, or someone who manages the project clearing it away.
            abort_unless($waiting->user_id === $actor->id || $actor->can('update', $task->project), 403);
            $this->delete($waiting);

            if ($waiting->user_id !== $actor->id) {
                $this->audit->record($task->project->organisation, $actor, 'task.waiting_message_removed', $task, ['written_by' => $waiting->user_id]);
            }
        });
    }

    /**
     * Takes a message back so its author can change it, and returns its text.
     *
     * @throws InvalidArgumentException when it has gone to Pilot in the meantime
     */
    public function takeBack(Task $task, int $messageId, User $actor, bool $keepDesigns = true): string
    {
        return DB::transaction(function () use ($task, $messageId, $actor, $keepDesigns): string {
            $waiting = $this->locked($task, $messageId);
            abort_unless($waiting->user_id === $actor->id, 403);
            // Without scripts the message box can't show a design again, so its link goes back as text.
            $links = $keepDesigns ? [] : $waiting->attachedDesigns()->get()->map->url()->all();
            if ($keepDesigns) {
                app(TaskDesigns::class)->takeBack($waiting);
            }
            $this->delete($waiting);

            return implode("\n", array_filter([(string) $waiting->body, ...$links], filled(...)));
        });
    }

    private function locked(Task $task, int $messageId): TaskMessage
    {
        Task::query()->whereKey($task->id)->lockForUpdate()->first();

        return $task->waitingMessages()->whereKey($messageId)->first()
            ?? throw new InvalidArgumentException('That message has already been sent or removed.');
    }

    private function delete(TaskMessage $waiting): void
    {
        // One by one, so each attachment's stored file goes with its row.
        $waiting->images()->get()->each->delete();
        $waiting->files()->get()->each->delete();
        $waiting->attachedDesigns()->get()->each->delete();
        $waiting->delete();
    }

    /** Whether Try again is offered and asks for a reply. After a failed change it writes the change again instead (TaskService::retry). */
    private function canRetryReply(Task $task, TaskMessage $failed): bool
    {
        return (int) $task->messages()->max('id') === $failed->id
            && ! str_starts_with((string) $failed->external_id, ConflictResolver::PROGRESS_MARKER)
            && ! ($task->status === Task::STATUS_APPROVED && $task->latestPlan()?->status === TaskPlan::STATUS_APPROVED);
    }
}
