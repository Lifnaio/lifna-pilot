<?php

namespace App\Services\Tasks;

use App\Models\AuditEvent;
use App\Models\Task;
use App\Models\TaskPlan;
use App\Models\TaskTestRun;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Hand-overs between people, shown as short lines in the conversation so it reads as one story: who was asked to review a
 * plan or to test, who reviewed the pull request, and what the tester recorded. Read from the records those actions already keep; nothing new is stored.
 * A test result also carries what its card in the conversation shows.
 */
class TaskActivity
{
    public function __construct(private readonly MergeReadiness $readiness) {}

    /** @return Collection<int, array{at: Carbon, text: string, result?: array{passed: bool, note: ?string, steps: array<int, string>, stepCount: int, next: ?string}}> oldest first */
    public function for(Task $task, User $viewer): Collection
    {
        $name = fn (?User $user) => $user === null ? 'A former member' : ($user->is($viewer) ? 'You' : $user->name);
        $object = fn (?User $user) => $user === null ? 'a former member' : ($user->is($viewer) ? 'you' : $user->name);

        $standing = $task->testResult();

        $tests = $task->testRuns()->with('tester:id,name', 'requester:id,name')->get()->flatMap(function (TaskTestRun $run) use ($task, $standing, $name, $object, $viewer) {
            $self = $run->requester !== null && $run->tester !== null && $run->requester->is($run->tester);
            $lines = [['at' => $run->created_at, 'text' => $self
                ? $name($run->tester).($run->tester->is($viewer) ? ' are' : ' is').' testing it.'
                : $name($run->requester).' asked '.$object($run->tester).' to test.']];

            if ($run->recorded_at && $run->hasResult()) {
                $passed = $run->status === TaskTestRun::STATUS_PASSED;
                $lines[] = ['at' => $run->recorded_at, 'text' => $name($run->tester).' recorded a '.($passed ? 'pass' : 'fail').' on '.$run->commitLabel().'.', 'result' => [
                    'passed' => $passed,
                    // A fail's note is the tester's own message in the conversation, straight after this.
                    'note' => $passed ? $run->note : null,
                    'steps' => $run->stepsDone(),
                    'stepCount' => count($run->steps ?? []),
                    'next' => $run->is($standing) ? $this->afterTesting($task, $passed) : null,
                ]];
            }

            return $lines;
        });

        $reviews = AuditEvent::query()
            ->where('organisation_id', $task->project->organisation_id)
            ->where('action', 'task.plan_review_requested')
            ->where('subject_type', (new TaskPlan)->getMorphClass())
            ->whereIn('subject_id', $task->plans()->pluck('id'))
            ->oldest('id')->get();
        $people = User::whereIn('id', $reviews->map(fn ($event) => $event->metadata['reviewer_id'] ?? null)->merge($reviews->pluck('actor_id'))->filter()->unique())->get(['id', 'name'])->keyBy('id');
        $reviews = $reviews->map(fn (AuditEvent $event) => ['at' => $event->created_at, 'text' => $name($people->get($event->actor_id)).' asked '.$object($people->get($event->metadata['reviewer_id'] ?? 0)).' to review plan v'.($event->metadata['version'] ?? '').'.']);

        $reviewed = AuditEvent::query()->where('subject_type', $task->getMorphClass())->where('subject_id', $task->id)
            ->where('action', 'task.reviewed')->with('actor:id,name')->oldest('id')->get()
            ->map(fn (AuditEvent $event) => ['at' => $event->created_at, 'text' => $name($event->actor).' reviewed the change at '.PullRequestReview::commitLabel($event->metadata['commits'] ?? []).'.']);

        $rest = AuditEvent::query()->where('subject_type', (new TaskPlan)->getMorphClass())->whereIn('subject_id', $task->plans()->pluck('id'))
            ->whereIn('action', ['task.plan_rest_requested', 'task.plan_accepted_part_built'])->with('actor:id,name')->oldest('id')->get()
            ->map(fn (AuditEvent $event) => ['at' => $event->created_at, 'text' => $name($event->actor).($event->action === 'task.plan_rest_requested' ? ' asked Pilot to build the rest of plan v' : ' chose to go on without the rest of plan v').($event->metadata['version'] ?? '').'.']);

        $posted = AuditEvent::query()->where('subject_type', $task->getMorphClass())->where('subject_id', $task->id)
            ->where('action', 'jira.test_steps_commented')->oldest('id')->get()
            ->map(fn (AuditEvent $event) => ['at' => $event->created_at, 'text' => 'The testing notes were posted to '.($event->metadata['key'] ?? 'Jira').'.']);

        $results = AuditEvent::query()->where('subject_type', $task->getMorphClass())->where('subject_id', $task->id)
            ->where('action', 'jira.test_result_commented')->oldest('id')->get()
            ->map(fn (AuditEvent $event) => ['at' => $event->created_at, 'text' => 'The testing result was posted to '.($event->metadata['key'] ?? 'Jira').'.']);

        return $tests->merge($reviews)->merge($reviewed)->merge($rest)->merge($posted)->merge($results)->sortBy('at')->values();
    }

    /** What happens after the result that counts now, or null when something else on the page already says. */
    private function afterTesting(Task $task, bool $passed): ?string
    {
        if (! $passed) {
            return 'The note has gone to Pilot to fix.';
        }

        $gitlab = $task->repository?->isGitLab() ?? false;
        $host = $gitlab ? 'GitLab' : 'GitHub';

        return match ($this->readiness->of($task)) {
            MergeReadiness::READY => "Next: merge it on {$host}. It's approved too.",
            MergeReadiness::REVIEW => 'Next: someone reviews the '.($gitlab ? 'merge' : 'pull')." request, then merges it on {$host}.",
            default => null,
        };
    }
}
