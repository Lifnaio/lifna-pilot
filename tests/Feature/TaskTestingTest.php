<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskTestRun;
use App\Models\User;
use App\Services\Tasks\MergeReadiness;
use App\Services\Tasks\PullRequestSync;
use App\Services\Tasks\TaskAttention;
use App\Services\Tasks\TaskProgress;
use App\Services\Tasks\TaskTesting;
use App\Services\Workflows\WorkflowService;
use App\Services\Workflows\WorkflowSettings;
use Illuminate\Support\Facades\Queue;

/** A team, its owner (an approver, so a valid tester) and a task with an open pull request under the given workflow template. */
function uatTask(string $template, array $extra = []): array
{
    $owner = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($owner->id, ['role' => OrganisationRole::Owner]);
    $project = Project::factory()->for($organisation)->create(['name' => 'Shop']);
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop', 'github_repository_id' => 555]);
    $workflow = app(WorkflowService::class)->createFromTemplate($organisation, $owner, 'Testing', $template);

    $task = Task::factory()->for($project)->create([
        'project_repository_id' => $repository->id,
        'created_by' => $owner->id,
        'title' => 'Gift wrap',
        'status' => Task::STATUS_PR_OPEN,
        'branch' => 'pilot/task-gift-wrap',
        'pull_request_number' => 7,
        'checks_state' => Task::CHECKS_PASSING,
        'checks_sha' => str_repeat('a', 40),
        'workflow_version_id' => $workflow->latestVersion()->first()->id,
        ...$extra,
    ]);

    return [$owner, $project, $task, $workflow];
}

function uatStep(Task $task): array
{
    return collect(app(TaskProgress::class)->steps($task->fresh()))->firstWhere('key', 'uat');
}

test('testing before merge: a pass ticks the step and testing isn\'t offered again on the same commit', function () {
    [$owner, $project, $task] = uatTask('uat-before');
    $testing = app(TaskTesting::class);

    expect($testing->readiness($task->fresh()))->toBe('before_merge');

    $run = $testing->request($task->fresh(), $owner, $owner, false);
    expect(uatStep($task)['state'])->toBe(TaskProgress::CURRENT)
        ->and($testing->readiness($task->fresh()))->toBeNull();

    $testing->record($run->fresh(), $owner, true, null);

    expect($run->fresh()->status)->toBe(TaskTestRun::STATUS_PASSED)
        ->and($task->fresh()->testing_passed_at)->not->toBeNull()
        ->and($task->fresh()->archived_at)->toBeNull()
        ->and(uatStep($task)['state'])->toBe(TaskProgress::DONE)
        ->and($testing->readiness($task->fresh()))->toBeNull();
});

test('testing before merge: a later commit undoes the pass, so the step asks for a retest and testing is offered again', function () {
    [$owner, $project, $task] = uatTask('uat-before');
    $testing = app(TaskTesting::class);
    $run = $testing->request($task->fresh(), $owner, $owner, false);
    $testing->record($run->fresh(), $owner, true, null);

    // Pilot pushes a fix for a review comment: the preview the tester passed no longer exists.
    $task->update(['checks_sha' => str_repeat('b', 40)]);

    $step = uatStep($task);
    expect($step['state'])->toBe(TaskProgress::CURRENT)
        ->and($step['detail'])->toContain('test again on the latest commit')
        ->and($testing->readiness($task->fresh()))->toBe('before_merge');

    $again = $testing->request($task->fresh(), $owner, $owner, false);
    expect($again->commits)->toBe(['acme/shop' => str_repeat('b', 40)]);
    $testing->record($again->fresh(), $owner, true, null);

    expect(uatStep($task)['state'])->toBe(TaskProgress::DONE)
        ->and(uatStep($task)['detail'])->toContain('bbbbbbb');
});

test('a result recorded after Pilot pushed again is refused and the request is marked out of date', function () {
    [$owner, $project, $task] = uatTask('uat-before');
    $testing = app(TaskTesting::class);
    $run = $testing->request($task->fresh(), $owner, $owner, false);

    $task->update(['checks_sha' => str_repeat('c', 40)]);

    expect(fn () => $testing->record($run->fresh(), $owner, true, null))
        ->toThrow(InvalidArgumentException::class, 'Ask for testing again on the latest commit');
    expect($run->fresh()->status)->toBe(TaskTestRun::STATUS_OUTDATED)
        ->and($task->fresh()->tester_id)->toBeNull()
        ->and($task->fresh()->testing_passed_at)->toBeNull()
        ->and($testing->readiness($task->fresh()))->toBe('before_merge');
});

test('a failed test needs a note, goes back to Pilot as the tester\'s message and shows as back with Pilot', function () {
    Queue::fake();
    [$owner, $project, $task] = uatTask('uat-before');
    $testing = app(TaskTesting::class);
    $run = $testing->request($task->fresh(), $owner, $owner, false);

    expect(fn () => $testing->record($run->fresh(), $owner, false, '  '))->toThrow(InvalidArgumentException::class, 'Say what went wrong');

    $testing->record($run->fresh(), $owner, false, 'The gift note is cut off on phones.');

    $message = $task->messages()->where('role', TaskMessage::ROLE_USER)->reorder('id', 'desc')->first();
    expect($run->fresh()->status)->toBe(TaskTestRun::STATUS_FAILED)
        ->and($task->fresh()->testing_passed_at)->toBeNull()
        ->and($message->body)->toContain('Testing failed on aaaaaaa')->toContain('The gift note is cut off on phones.')
        ->and(uatStep($task)['detail'])->toContain('Back with Pilot to fix');

    // Pilot's fix is a new commit, and only then can the retest pass.
    $task->update(['checks_sha' => str_repeat('d', 40)]);
    $retest = $testing->request($task->fresh(), $owner, $owner, false);
    $testing->record($retest->fresh(), $owner, true, null);
    expect(uatStep($task)['state'])->toBe(TaskProgress::DONE);
});

test('testing after merge: merging keeps the task open, a fail keeps it open, and the retest pass archives it', function () {
    Queue::fake();
    [$owner, $project, $task] = uatTask('uat-after');
    $testing = app(TaskTesting::class);

    // Not offered on the preview: this workflow tests on the live site.
    expect($testing->readiness($task->fresh()))->toBeNull();

    app(PullRequestSync::class)->closed(555, 7, true, now()->toIso8601String(), 'chris');
    expect($task->fresh()->archived_at)->toBeNull()
        ->and($testing->readiness($task->fresh()))->toBe('after_merge')
        ->and(uatStep($task)['state'])->toBe(TaskProgress::WAITING);

    $run = $testing->request($task->fresh(), $owner, $owner, false);
    $testing->record($run->fresh(), $owner, false, 'Checkout totals are wrong on the live site.');

    expect($task->fresh()->archived_at)->toBeNull()
        ->and(Task::query()->openWork()->whereKey($task->id)->exists())->toBeTrue()
        ->and(uatStep($task)['detail'])->toContain('Back with Pilot to fix');

    $retest = $testing->request($task->fresh(), $owner, $owner, false);
    $testing->record($retest->fresh(), $owner, true, null);

    expect($task->fresh()->archived_at)->not->toBeNull()
        ->and(Task::query()->finishedWork()->whereKey($task->id)->exists())->toBeTrue()
        ->and(uatStep($task)['state'])->toBe(TaskProgress::DONE);
});

test('a task stays on the workflow version it started with when a new version is published', function () {
    [$owner, $project, $task, $workflow] = uatTask('uat-before');
    $pinned = $task->workflow_version_id;
    $service = app(WorkflowService::class);

    $service->saveDraft($workflow, $owner, new WorkflowSettings(uat: true, uatBeforeMerge: false));
    $service->publish($workflow->fresh(), $owner);

    expect($workflow->fresh()->latestVersion()->first()->id)->not->toBe($pinned)
        ->and($task->fresh()->workflow_version_id)->toBe($pinned)
        ->and($service->settingsFor($task->fresh())->uatBeforeMerge)->toBeTrue()
        ->and(app(TaskTesting::class)->readiness($task->fresh()))->toBe('before_merge');

    // A task started now follows the new version.
    $later = Task::factory()->for($project)->create([
        'project_repository_id' => $task->project_repository_id, 'created_by' => $owner->id, 'status' => Task::STATUS_PR_OPEN,
        'workflow_version_id' => $workflow->fresh()->latestVersion()->first()->id,
    ]);
    expect($service->settingsFor($later)->uatBeforeMerge)->toBeFalse();
});

test('someone without access to the task\'s repository can\'t be asked to test it', function () {
    [$owner, $project, $task] = uatTask('uat-before');
    $outsider = User::factory()->create();

    expect(fn () => app(TaskTesting::class)->request($task->fresh(), $owner, $outsider, false))
        ->toThrow(InvalidArgumentException::class, 'can\'t sign off testing on this team');
    expect($task->fresh()->tester_id)->toBeNull();
});

test('an approved pull request whose workflow tests first is not ready to merge until a pass on the latest commit, everywhere', function () {
    [$owner, $project, $task] = uatTask('uat-before', ['pull_request_reviews' => ['sam' => ['state' => Task::REVIEW_APPROVED, 'at' => null]]]);
    $attention = app(TaskAttention::class);
    $readiness = app(MergeReadiness::class);
    $pullRequest = fn () => collect(app(TaskProgress::class)->steps($task->fresh()))->firstWhere('key', 'pull_request');

    expect($readiness->of($task->fresh()))->toBe(MergeReadiness::NEEDS_TESTING)
        ->and($attention->of($task->fresh())['reason'])->toBe('test_needed')
        ->and($task->fresh()->statusLabel())->toBe('Approved, test before merging')
        ->and($pullRequest()['label'])->toBe('Approved')
        ->and($pullRequest()['detail'])->toContain('Testing has to pass on the latest commit');
    $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))->assertOk()->assertDontSee('ready to merge');

    $run = app(TaskTesting::class)->request($task->fresh(), $owner, $owner, false);
    expect($readiness->of($task->fresh()))->toBe(MergeReadiness::TESTING);
    app(TaskTesting::class)->record($run->fresh(), $owner, true, null);

    expect($readiness->of($task->fresh()))->toBe(MergeReadiness::READY)
        ->and($attention->of($task->fresh())['reason'])->toBe('merge')
        ->and($task->fresh()->statusLabel())->toBe('Approved, ready to merge')
        ->and($pullRequest()['label'])->toBe('Approved, ready to merge');

    // A later push undoes it, in every place at once.
    $task->update(['checks_sha' => str_repeat('e', 40)]);
    expect($readiness->of($task->fresh()))->toBe(MergeReadiness::NEEDS_TESTING)
        ->and($attention->of($task->fresh())['reason'])->toBe('test_needed');
});

test('a standard workflow without testing is ready to merge once approved and green', function () {
    [$owner, $project, $task, $workflow] = uatTask('uat-before', ['pull_request_reviews' => ['sam' => ['state' => Task::REVIEW_APPROVED, 'at' => null]]]);
    app(WorkflowService::class)->saveDraft($workflow, $owner, new WorkflowSettings(uat: false));
    app(WorkflowService::class)->publish($workflow->fresh(), $owner);
    $task->update(['workflow_version_id' => $workflow->fresh()->latestVersion()->first()->id]);

    expect(app(MergeReadiness::class)->of($task->fresh()))->toBe(MergeReadiness::READY);
    $task->update(['checks_state' => Task::CHECKS_FAILING]);
    expect(app(MergeReadiness::class)->of($task->fresh()))->toBe(MergeReadiness::CHECKS);
});

test('a pull request merged outside Pilot before required testing passed keeps the task open, says so and is audited', function () {
    Queue::fake();
    [$owner, $project, $task] = uatTask('uat-before');

    app(PullRequestSync::class)->closed(555, 7, true, now()->toIso8601String(), 'sam');

    $task->refresh();
    expect($task->status)->toBe(Task::STATUS_MERGED)
        ->and($task->archived_at)->toBeNull()
        ->and($task->merged_before_testing_at)->not->toBeNull()
        ->and($task->awaitsTestingAfterMerge())->toBeTrue()
        ->and(Task::query()->openWork()->whereKey($task->id)->exists())->toBeTrue()
        ->and(Task::query()->finishedWork()->whereKey($task->id)->exists())->toBeFalse()
        ->and($task->messages()->reorder('id', 'desc')->first()->body)->toContain('before testing passed on the latest commit')
        ->and(AuditEvent::where('action', 'task.merged_before_testing')->where('subject_id', $task->id)->exists())->toBeTrue()
        ->and(app(TaskTesting::class)->readiness($task))->toBe('after_merge')
        ->and(app(TaskAttention::class)->of($task)['reason'])->toBe('test_ready');

    $run = app(TaskTesting::class)->request($task->fresh(), $owner, $owner, false);
    app(TaskTesting::class)->record($run->fresh(), $owner, true, null);
    expect($task->fresh()->archived_at)->not->toBeNull();
});

test('a merge after a pass on the latest commit finishes the task as usual', function () {
    [$owner, $project, $task] = uatTask('uat-before');
    $run = app(TaskTesting::class)->request($task->fresh(), $owner, $owner, false);
    app(TaskTesting::class)->record($run->fresh(), $owner, true, null);

    app(PullRequestSync::class)->closed(555, 7, true, now()->toIso8601String(), 'sam');

    expect($task->fresh()->archived_at)->not->toBeNull()
        ->and($task->fresh()->merged_before_testing_at)->toBeNull();
});

test('merge conflicts on the head commit block merging and need someone, until the head moves on', function () {
    [$owner, $project, $task] = uatTask('uat-before', ['pull_request_reviews' => ['sam' => ['state' => Task::REVIEW_APPROVED, 'at' => null]]]);
    $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'external_id' => 'conflicts:'.str_repeat('a', 40).':'.str_repeat('f', 40), 'body' => 'Pull request #7 has merge conflicts.']);

    expect(app(MergeReadiness::class)->of($task->fresh()))->toBe(MergeReadiness::CONFLICTS)
        ->and(app(TaskAttention::class)->of($task->fresh())['reason'])->toBe('conflicts')
        ->and($task->fresh()->statusLabel())->toBe('Merge conflicts')
        ->and(collect(app(TaskProgress::class)->steps($task->fresh()))->firstWhere('key', 'pull_request')['state'])->toBe(TaskProgress::FAILED);

    // Resolved on GitHub: a new head commit, so the notice no longer describes the pull request.
    $task->update(['checks_sha' => str_repeat('9', 40)]);
    expect(app(MergeReadiness::class)->of($task->fresh()))->toBe(MergeReadiness::NEEDS_TESTING);
});
