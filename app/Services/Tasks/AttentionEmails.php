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

    /**
     * Approved pull requests are flagged in Pilot only; GitHub already emails about reviews. A stop was
     * somebody's own choice, so it isn't news either.
     */
    private const NOT_EMAILED = ['merge', 'stopped'];

    public function __construct(private readonly TaskAttention $attention, private readonly RepositoryAccess $access) {}

    public function run(): int
    {
        $sent = 0;

        Task::query()->pickedUp()->notArchived()
            ->openWork()
            ->with('latestMessage:id,task_id,role,status,error', 'planReviewer:id,name', 'tester:id,name', 'project.organisation', 'creator', 'collaborators')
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

        $preference = $this->preferenceFor($task, $state['reason']);
        if ($preference === null) {
            return false;
        }

        // Failures go to whoever picked the task up; the rest to everyone on it. Never people who have
        // left the team (involves() checks), turned this kind of email off, or can't act on this reason.
        $people = collect($preference === 'email_failures' ? [$task->creator] : [$task->creator, ...$task->collaborators])->filter()->unique('id')
            ->filter(fn (User $person) => $person->{$preference} && $task->involves($person)
                // A failure is news for the owner even when someone else has to approve the way forward.
                && ($preference === 'email_failures' || $this->attention->canAct($person, $task, $state['reason']))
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

    /**
     * Which email switch covers this reason, or null when someone was already emailed about it
     * directly, so nobody gets the same news twice: the reviewer and tester got their request the
     * moment they were asked, and while the task is with them it isn't anyone else's to act on.
     */
    private function preferenceFor(Task $task, string $reason): ?string
    {
        return match (true) {
            $reason === 'testing' => null,
            $reason === 'plan' && $task->plan_reviewer_id !== null => null,
            in_array($reason, ['failed', 'checks'], true) => 'email_failures',
            // Pilot used up its automatic fixes for failing checks and is waiting with a plan (A45).
            $reason === 'plan' && $task->hasOpenPullRequest() && $task->hasFailingChecks() => 'email_failures',
            $reason === 'test_ready' => 'email_testing_requests',
            default => 'email_when_needed',
        };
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
