<?php

namespace App\Services\Tasks;

use App\Models\AuditEvent;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskTestRun;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Jira\JiraFollowThrough;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A person's review of the pull request Pilot opened, recorded in Pilot against the commits they looked at. Recording it
 * brings the testing notes, the test steps approved with the plan, into the conversation and, if they choose, on to the
 * Jira ticket. It doesn't approve anything on GitHub or GitLab, and merging stays with people there.
 */
class PullRequestReview
{
    public function __construct(
        private readonly MergeReadiness $readiness,
        private readonly JiraFollowThrough $jira,
        private readonly AuditLogger $audit,
    ) {}

    /** Whether the open pull request waits for a review: not while another commit is on its way, nor once these commits were reviewed. */
    public function isDue(Task $task): bool
    {
        return $task->status === Task::STATUS_PR_OPEN && ! $task->isArchived() && ! $task->isTriage()
            && ! in_array($this->readiness->of($task), [MergeReadiness::CHECKS, MergeReadiness::CONFLICTS, MergeReadiness::CHANGES], true)
            && ! $this->isReviewed($task);
    }

    /** Names the commits on the page someone is reading, so a review can't be recorded for a commit pushed after it loaded. */
    public function fingerprint(Task $task): string
    {
        return hash('sha256', (string) json_encode($this->commits($task)));
    }

    /**
     * @return array{steps: bool, posted: bool, failed: bool} whether there were testing notes, and how sending them to Jira went
     */
    public function record(Task $task, User $actor, string $fingerprint, bool $postToJira): array
    {
        $plan = $this->jira->testStepsPlan($task);

        $announce = DB::transaction(function () use ($task, $actor, $fingerprint, $plan): bool {
            // Two people pressing Reviewed at once record one review and send the notes once.
            $locked = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();

            if (! hash_equals($this->fingerprint($locked), $fingerprint)) {
                throw new InvalidArgumentException('A newer commit was pushed after you opened this page. Look at the latest changes, then record your review.');
            }
            if (! $this->isDue($locked)) {
                throw new InvalidArgumentException('This pull request isn\'t waiting for a review right now.');
            }

            $announced = $this->last($locked, fn (AuditEvent $event) => ($event->metadata['notes_version'] ?? null) === $plan?->version) !== null;
            $this->audit->record($locked->project->organisation, $actor, 'task.reviewed', $locked, array_filter([
                'pull_request' => $locked->pull_request_number, 'commits' => $this->commits($locked), 'notes_version' => $plan?->version,
            ]));

            return $plan !== null && ! $announced;
        });

        $wanted = $postToJira && $this->jira->canPostTestSteps($task);
        $posted = $wanted && $this->jira->postTestSteps($task, $actor);

        if ($announce) {
            $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE,
                'body' => "**Testing notes**\n\n{$plan->test_steps}".($posted ? "\n\nPosted to {$task->external_id} in Jira." : '')]);
        }
        $task->touch();

        return ['steps' => $plan !== null, 'posted' => $posted, 'failed' => $wanted && ! $posted];
    }

    private function isReviewed(Task $task): bool
    {
        $commits = $this->commits($task);

        return $this->last($task, function (AuditEvent $event) use ($commits) {
            $reviewed = $event->metadata['commits'] ?? [];
            // MySQL doesn't keep the order of JSON keys.
            ksort($reviewed);

            return $reviewed === $commits;
        }) !== null;
    }

    /** @param  callable(AuditEvent): bool  $match */
    private function last(Task $task, callable $match): ?AuditEvent
    {
        return AuditEvent::query()->where('subject_type', $task->getMorphClass())->where('subject_id', $task->id)
            ->where('action', 'task.reviewed')->latest('id')->get()->first($match);
    }

    /** @return array<string, string> */
    private function commits(Task $task): array
    {
        $commits = array_filter($task->latestCommits());
        ksort($commits);

        return $commits;
    }

    /** @param  array<string, string>  $commits */
    public static function commitLabel(array $commits): string
    {
        return (new TaskTestRun(['commits' => $commits]))->commitLabel();
    }
}
