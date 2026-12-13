<?php

namespace App\Services\Tasks;

use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use Illuminate\Support\Carbon;

/**
 * Where a task is in its lifecycle, as a list of steps for the task page. Derived from the task,
 * its plans and its messages, so it can never disagree with them.
 */
class TaskProgress
{
    public const DONE = 'done';

    public const CURRENT = 'current';

    public const FAILED = 'failed';

    public const UPCOMING = 'upcoming';

    /**
     * @return list<array{key: string, label: string, state: string, detail: ?string, at: ?Carbon}>
     */
    public function steps(Task $task): array
    {
        $plans = $task->plans()->with('decider:id,name')->get();
        $latest = $plans->last();
        $approved = $latest?->status === TaskPlan::STATUS_APPROVED ? $latest : null;
        $revising = $task->status === Task::STATUS_PLANNING && $latest?->status === TaskPlan::STATUS_CHANGES_REQUESTED;

        $steps = [];

        $steps[] = match (true) {
            $revising => $this->step('planning', 'Revising the plan', self::CURRENT, "Changes requested on v{$latest->version}", $latest->decided_at),
            $latest !== null => $this->step('planning', 'Planning', self::DONE, $plans->count() > 1 ? $plans->count().' versions' : null, $task->created_at),
            default => $this->step('planning', 'Planning', self::CURRENT, 'The agent is clarifying the request', $task->created_at),
        };

        $steps[] = match (true) {
            $approved !== null => $this->step('review', 'Plan approved', self::DONE, "v{$approved->version} by ".($approved->decider?->name ?? 'a former member'), $approved->decided_at),
            $latest?->status === TaskPlan::STATUS_PROPOSED => $this->step('review', 'Plan review', self::CURRENT, "v{$latest->version} is waiting for approval", $latest->created_at),
            default => $this->step('review', 'Plan review', self::UPCOMING, null, null),
        };

        $steps[] = $this->buildStep($task, $approved);

        $steps[] = $task->status === Task::STATUS_PR_OPEN
            ? $this->step('pull_request', 'Pull request open', self::CURRENT, "#{$task->pull_request_number}, waiting for review in GitHub", null)
            : $this->step('pull_request', 'Pull request', self::UPCOMING, null, null);

        $steps[] = $this->step('uat', 'UAT sign-off', self::UPCOMING, 'Coming soon to Pilot', null);
        $steps[] = $this->step('done', 'Merged', self::UPCOMING, 'Merging stays with people in GitHub', null);

        return $steps;
    }

    /** @return array{key: string, label: string, state: string, detail: ?string, at: ?Carbon} */
    private function buildStep(Task $task, ?TaskPlan $approved): array
    {
        if ($task->status === Task::STATUS_PR_OPEN) {
            return $this->step('build', 'Change written', self::DONE, $task->branch, null);
        }

        if ($task->status === Task::STATUS_IMPLEMENTING) {
            return $this->step('build', 'Building', self::CURRENT, 'Writing the change and opening a pull request', $approved?->decided_at);
        }

        // Approved but not building means the last attempt failed and can be retried.
        if ($task->status === Task::STATUS_APPROVED && $approved) {
            $failure = $task->messages()->where('role', TaskMessage::ROLE_ASSISTANT)->where('status', TaskMessage::STATUS_FAILED)
                ->where('created_at', '>=', $approved->decided_at)->reorder('id', 'desc')->first();

            return $this->step('build', 'Building failed', self::FAILED, $failure?->error ?? 'The change was not written.', $failure?->updated_at);
        }

        return $this->step('build', 'Building', self::UPCOMING, null, null);
    }

    /** @return array{key: string, label: string, state: string, detail: ?string, at: ?Carbon} */
    private function step(string $key, string $label, string $state, ?string $detail, ?Carbon $at): array
    {
        return compact('key', 'label', 'state', 'detail', 'at');
    }
}
