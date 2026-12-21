<?php

namespace App\Services\Tasks;

use App\Models\Task;
use App\Models\User;
use App\Notifications\TaskNeedsYouNotification;
use App\Services\Repositories\RepositoryAccess;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Emails the people on a task (whoever picked it up and anyone added to it) when it starts needing them. Pilot notices a new state
 * on one run and emails on a later one, so anything a person deals with straight away (or that
 * only lasts a moment) never sends mail, and each state is emailed at most once.
 */
class AttentionEmails
{
    /** How long a task must keep needing someone before Pilot emails about it. */
    public const DELAY_MINUTES = 10;

    /** Approved pull requests are flagged in Pilot only; GitHub already emails about reviews. */
    private const NOT_EMAILED = ['merge'];

    public function __construct(private readonly TaskAttention $attention, private readonly RepositoryAccess $access) {}

    public function run(): int
    {
        $sent = 0;

        Task::query()->pickedUp()->notArchived()
            ->whereNotIn('status', [...Task::FINISHED, ...Task::DONE_WITHOUT_CHANGE])
            ->with('latestMessage:id,task_id,role,status', 'planReviewer:id,name', 'tester:id,name', 'project.organisation', 'creator', 'collaborators')
            ->chunkById(200, function ($tasks) use (&$sent) {
                foreach ($tasks as $task) {
                    $sent += (int) $this->check($task);
                }
            });

        return $sent;
    }

    private function check(Task $task): bool
    {
        $state = $this->attention->of($task);
        $key = $state['key'];

        if ($key !== $task->attention_key) {
            $this->quietly($task, ['attention_key' => $key, 'attention_since' => $key ? now() : null]);

            return false;
        }

        if ($key === null || $key === $task->attention_emailed_key || $task->attention_since?->gt(now()->subMinutes(self::DELAY_MINUTES))) {
            return false;
        }

        // Marked first so a mail failure can't turn into an email on every run.
        $this->quietly($task, ['attention_emailed_key' => $key]);

        // Work that was already waiting a day when Pilot first looked (such as on the first run after
        // an upgrade) isn't news.
        if (in_array($state['reason'], self::NOT_EMAILED, true) || $task->updated_at->lt(now()->subDay())) {
            return false;
        }

        // Everyone on the task, except people who have left the team (involves() checks), turned these
        // emails off, or can't act on this reason.
        $people = collect([$task->creator, ...$task->collaborators])->filter()->unique('id')
            ->filter(fn (User $person) => $person->email_when_needed && $task->involves($person) && $this->attention->canAct($person, $task, $state['reason'])
                // The email names the task, so it only goes to people who can still see all its repositories.
                && $this->access->canSeeTask($person, $task));

        $sent = false;
        foreach ($people as $person) {
            try {
                $person->notify(new TaskNeedsYouNotification($task, $state['label']));
                $sent = true;
            } catch (Throwable $e) {
                Log::warning('Could not email about a task that needs someone', ['task_id' => $task->id, 'user_id' => $person->id, 'error' => $e->getMessage()]);
            }
        }

        return $sent;
    }

    /** @param array<string, mixed> $attributes */
    private function quietly(Task $task, array $attributes): void
    {
        // Bookkeeping only: the task's "updated" time is what people see, so it must not move.
        $task->timestamps = false;
        $task->forceFill($attributes)->saveQuietly();
        $task->timestamps = true;
    }
}
