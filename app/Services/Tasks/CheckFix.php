<?php

namespace App\Services\Tasks;

use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Services\Workflows\WorkflowService;
use Illuminate\Support\Str;

/**
 * Whether Pilot is fixing a task's failed checks right now, by itself or because someone pressed Fix with Pilot, so every
 * part of the page says the same. Worked out from the conversation: the run under way answers a report of failed checks.
 */
class CheckFix
{
    /** Opens the message Fix with Pilot sends. */
    public const REQUEST = 'Fix the failing checks on the pull request';

    public function __construct(private readonly WorkflowService $workflows, private readonly PlanService $plans) {}

    public static function request(?string $repository = null): string
    {
        return self::REQUEST.($repository === null ? '' : " in {$repository}").' and push the fix.';
    }

    /** The message the run under way answers, when that is about failed checks. Null when Pilot is idle or doing something else. */
    public function underWay(Task $task): ?TaskMessage
    {
        $run = $task->messages()->where('role', TaskMessage::ROLE_ASSISTANT)->where('status', TaskMessage::STATUS_PENDING)->reorder('id', 'desc')->first();

        if (! $run || str_starts_with((string) $run->external_id, ConflictResolver::PROGRESS_MARKER)) {
            return null;
        }

        $asked = $task->messages()->where('id', '<', $run->id)->where('role', TaskMessage::ROLE_USER)->reorder('id', 'desc')->first();

        return $asked && ($this->isReport($asked) || ($asked->fix_and_push && str_starts_with((string) $asked->body, self::REQUEST))) ? $asked : null;
    }

    /** Whether that fix is for this repository's checks. The report names the commit that failed; the button names the repository. */
    public function covers(TaskMessage $asked, string $repository, ?string $sha): bool
    {
        return $this->isReport($asked)
            ? $asked->external_id === 'checks:'.$sha
            : in_array($asked->body, [self::request(), self::request($repository)], true);
    }

    /** Whether the fix goes to the pull request without a person approving its plan first, as PlanService decides once it is written. */
    public function pushesByItself(Task $task, TaskMessage $asked): bool
    {
        if ($asked->fix_and_push) {
            return true;
        }

        return $this->workflows->settingsFor($task)->fixFailedChecks
            && $this->plans->checkFixPause($task) === null
            && $task->partBuiltPlan() === null
            && ! in_array($task->latestPlan()?->status, [TaskPlan::STATUS_PROPOSED, TaskPlan::STATUS_CHANGES_REQUESTED, TaskPlan::STATUS_REJECTED], true);
    }

    private function isReport(TaskMessage $message): bool
    {
        return $message->isFromGitHub() && Str::startsWith((string) $message->external_id, 'checks:');
    }
}
