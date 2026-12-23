<?php

namespace App\Services\Tasks;

use App\Models\AuditEvent;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\TaskTestRun;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Jira\JiraFollowThrough;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
        private readonly PullRequestSync $pullRequests,
        private readonly JiraFollowThrough $jira,
        private readonly AuditLogger $audit,
    ) {}

    /** Whether this person can review the open pull request now, from what Pilot last heard about it. */
    public function isDue(Task $task, User $user): bool
    {
        return $this->refusal($task, $user) === null;
    }

    /**
     * Why this person can't record a review now, or null when they can. Asked for the page and again, on the server,
     * when they press Reviewed.
     */
    private function refusal(Task $task, User $user): ?string
    {
        $plan = $task->latestPlan();

        return match (true) {
            ! $user->can('approvePlan', $task->project) => 'Only people who can approve plans can review this.',
            $plan?->status === TaskPlan::STATUS_PROPOSED => "Plan v{$plan->version} is waiting for approval. Approve it or ask for changes first.",
            $task->status !== Task::STATUS_PR_OPEN || $task->isArchived() || $task->isTriage() || $task->isWaitingForPickup() => 'This pull request isn\'t waiting for a review right now.',
            $task->tester_id === $user->id => 'You\'ve been asked to test this change. Record the result of your test instead.',
            default => match ($this->readiness->of($task)) {
                MergeReadiness::UNBUILT => 'Part of the approved plan isn\'t built yet. Build the rest, or choose to review it as it is.',
                MergeReadiness::CHECKS => 'Its checks are failing, so another commit is needed before a review.',
                MergeReadiness::CONFLICTS => 'It has merge conflicts to resolve before a review.',
                MergeReadiness::CHANGES => 'Someone asked for changes on it, so another commit is needed before a review.',
                default => match (true) {
                    $task->messages()->whereIn('status', [TaskMessage::STATUS_PENDING, TaskMessage::STATUS_QUEUED])->exists() => 'Pilot is still working on this task. Review it when Pilot has finished.',
                    $this->isReviewed($task) => 'These commits have already been reviewed.',
                    default => null,
                },
            },
        };
    }

    /** Names the commits on the page someone is reading, so a review can't be recorded for a commit pushed after it loaded. */
    public function fingerprint(Task $task): string
    {
        return hash('sha256', (string) json_encode($this->commits($task)));
    }

    /**
     * Records the review, against the commits GitHub or GitLab says are the latest right now and not the ones Pilot last
     * heard about.
     *
     * @return array{steps: bool, jira: 'sent'|'failed'|'waiting'|null} whether there were testing notes, and how sending them to Jira went, if they asked for that
     *
     * @throws InvalidArgumentException|PullRequestUnavailable when nothing was recorded, with the reason for the reviewer
     */
    public function record(Task $task, User $actor, string $fingerprint, bool $postToJira): array
    {
        $refusal = $this->refusal($task, $actor) ?? $this->pullRequests->verify($task);
        if ($refusal !== null) {
            throw new InvalidArgumentException(Str::ucfirst($refusal));
        }

        $plan = DB::transaction(function () use ($task, $actor, $fingerprint): ?TaskPlan {
            // Two people pressing Reviewed at once record one review: the second waits here, then finds the first.
            $locked = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();

            if (! hash_equals($this->fingerprint($locked), $fingerprint)) {
                throw new InvalidArgumentException('The code has changed since you opened this page. Look at the latest commits, then record your review.');
            }
            if ($refusal = $this->refusal($locked, $actor)) {
                throw new InvalidArgumentException($refusal);
            }

            $plan = $this->jira->testStepsPlan($locked);
            $announced = $plan === null || $this->last($locked, fn (AuditEvent $event) => ($event->metadata['notes_version'] ?? null) === $plan->version) !== null;
            $this->audit->record($locked->project->organisation, $actor, 'task.reviewed', $locked, array_filter([
                'pull_request' => $locked->pull_request_number, 'commits' => $this->commits($locked), 'notes_version' => $plan?->version,
            ]));

            if (! $announced) {
                $locked->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => "**Testing notes**\n\n{$plan->test_steps}"]);
            }
            $locked->touch();

            return $plan;
        });

        // After the review is saved: Jira failing never loses it, and Retry posting to Jira picks up from here.
        $jira = $postToJira && $plan !== null && $this->jira->canPostTestSteps($task) ? match ($this->jira->postTestSteps($task, $actor)) {
            true => 'sent',
            false => 'failed',
            null => 'waiting',
        } : null;

        return ['steps' => $plan !== null, 'jira' => $jira];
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
