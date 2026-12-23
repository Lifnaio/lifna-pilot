<?php

namespace App\Services\Tasks;

use App\Models\Task;

/**
 * Pilot's own four states for a task: Plan, Implement, Awaiting feedback and Done. They are read
 * from the task's status and never from a ticket, so a Jira or GitHub status can say something
 * different without the two disagreeing.
 */
class TaskLifecycle
{
    public const PLAN = 'plan';

    public const IMPLEMENT = 'implement';

    public const FEEDBACK = 'feedback';

    public const DONE = 'done';

    public const LABELS = [
        self::PLAN => 'Plan',
        self::IMPLEMENT => 'Implement',
        self::FEEDBACK => 'Awaiting feedback',
        self::DONE => 'Done',
    ];

    public function stateOf(Task $task): string
    {
        // Merged, but its workflow tests after merging: the task waits on the tester before it is done.
        if ($task->awaitsTestingAfterMerge()) {
            return self::FEEDBACK;
        }

        return match ($task->status) {
            Task::STATUS_MERGED, Task::STATUS_PR_CLOSED, Task::STATUS_COMMENT_POSTED, Task::STATUS_INVESTIGATED, Task::STATUS_NOT_NEEDED => self::DONE,
            Task::STATUS_PR_OPEN, Task::STATUS_COMMENT_READY => self::FEEDBACK,
            Task::STATUS_IMPLEMENTING => self::IMPLEMENT,
            // A follow-up plan on an open pull request is still feedback on work that exists.
            default => $task->hasOpenPullRequest() ? self::FEEDBACK : self::PLAN,
        };
    }

    /**
     * The four states in order, each marked done, current or upcoming.
     *
     * @return list<array{key: string, label: string, state: string}>
     */
    public function stages(Task $task): array
    {
        $keys = array_keys(self::LABELS);
        $at = array_search($this->stateOf($task), $keys, true);
        $finished = in_array($task->status, [Task::STATUS_MERGED, ...Task::DONE_WITHOUT_CHANGE], true) && ! $task->awaitsTestingAfterMerge();

        return array_map(fn (string $key, int $i) => [
            'key' => $key,
            'label' => self::LABELS[$key],
            'state' => match (true) {
                $i < $at || ($i === $at && $finished) => 'done',
                $i === $at => 'current',
                default => 'upcoming',
            },
        ], $keys, array_keys($keys));
    }
}
