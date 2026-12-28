<?php

use App\Enums\OrganisationRole;
use App\Jobs\GenerateAgentReply;
use App\Jobs\NameTask;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\User;
use App\Services\Tasks\IgnoredChecks;
use App\Services\Tasks\MergeReadiness;
use App\Services\Tasks\PlanService;
use App\Services\Tasks\PullRequestFeedback;
use App\Services\Tasks\TaskAttention;
use App\Services\Tasks\TaskRepositories;
use App\Services\Tasks\TaskTesting;
use App\Services\Workflows\WorkflowService;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

/** @param  array<string, string>  $runs  each check's name and conclusion */
function ignoredRuns(array $runs): void
{
    config()->set('testing.ignored_runs', collect($runs)->map(fn (string $conclusion, string $name) => [
        'id' => crc32($name), 'name' => $name, 'status' => $conclusion === 'running' ? 'in_progress' : 'completed', 'conclusion' => $conclusion === 'running' ? null : $conclusion,
        'app' => ['slug' => 'other'], 'output' => ['title' => 'Security advisory in acme/unrelated', 'summary' => '', 'text' => null],
    ])->values()->all());
}

/** A task whose open pull request #7 fails "audit" on commit head456, already reported in the conversation. */
function ignoredTeam(OrganisationRole $role = OrganisationRole::Developer, bool $approves = true): array
{
    $user = User::factory()->create(['name' => 'Sam']);
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role, 'approves_plans' => $approves]);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop', 'github_repository_id' => 555]);
    $task = Task::factory()->for($project)->create([
        'project_repository_id' => $repository->id, 'created_by' => $user->id, 'title' => 'Add docs',
        'status' => Task::STATUS_PR_OPEN, 'branch' => 'pilot/task-1-docs', 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7',
    ]);
    ignoredRuns(['audit' => 'failure', 'lint' => 'success']);
    app(PullRequestFeedback::class)->checkHead($task, 'head456');
    // The run that answered the report has ended.
    $task->messages()->where('role', TaskMessage::ROLE_ASSISTANT)->update(['status' => TaskMessage::STATUS_COMPLETE, 'body' => 'It is a security advisory.']);

    return [$user, $project, $task->fresh(), $repository];
}

function ignoreChecks(User $user, Task $task, array $data = [], ?int $repository = null)
{
    return test()->actingAs($user)->post(route('projects.tasks.checks.ignore', [$task->project_id, $task, $repository ?? $task->project_repository_id]),
        [...['sha' => 'head456', 'reason' => 'Not caused by this change'], ...$data]);
}

beforeEach(function () {
    Bus::fake([GenerateAgentReply::class, NameTask::class]);
    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $pem);
    config()->set('services.github', [...config('services.github'),
        'app_id' => '12345', 'app_slug' => 'pilot', 'client_id' => 'Iv1', 'client_secret' => 'x',
        'private_key' => base64_encode($pem), 'api_url' => 'https://api.github.com', 'web_url' => 'https://github.com',
    ]);
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/repos/*/check-runs/*/annotations*' => Http::response([]),
        'api.github.com/repos/*/commits/*/check-runs*' => fn () => Http::response(['check_runs' => config('testing.ignored_runs')]),
        'api.github.com/*' => Http::response([], 500),
    ]);
});

test('a plan approver can ignore a failing check with a reason, and the task can move on', function () {
    [$user, $project, $task] = ignoredTeam();
    expect(app(MergeReadiness::class)->of($task))->toBe(MergeReadiness::CHECKS);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('audit is failing')->assertSee('data-ignore-checks', false)->assertSee('Follow up in new task');

    ignoreChecks($user, $task)->assertRedirect()->assertSessionMissing('error');

    $task->refresh();
    expect($task->checks_state)->toBe(Task::CHECKS_IGNORED)
        ->and($task->hasFailingChecks())->toBeFalse()
        ->and($task->checks_ignored)->toMatchArray(['sha' => 'head456', 'names' => ['audit'], 'by' => $user->id])
        ->and(app(MergeReadiness::class)->of($task))->toBe(MergeReadiness::REVIEW)
        ->and($task->messages()->get()->last()->body)->toContain('Sam chose to ignore the failing checks on `head456`')->toContain('Not caused by this change')
        ->and(AuditEvent::where('action', 'task.checks_ignored')->sole()->metadata)->toMatchArray(['commit' => 'head456', 'checks' => ['audit'], 'reason' => 'Not caused by this change']);

    // Reading the same commit again keeps the choice and starts nothing.
    $messages = $task->messages()->count();
    app(PullRequestFeedback::class)->checkHead($task, 'head456');
    expect($task->fresh()->checks_state)->toBe(Task::CHECKS_IGNORED)->and($task->messages()->count())->toBe($messages);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertDontSee('data-check-failing', false)
        ->assertSee('1 failing check ignored')->assertSee('Ignored by Sam')->assertSee('Stop ignoring');
});

test('an approved pull request with its failure ignored is ready to merge, or to test first where the workflow says so', function () {
    [$user, , $task] = ignoredTeam();
    $task->update(['pull_request_reviews' => ['chris' => ['state' => Task::REVIEW_APPROVED, 'at' => now()->toIso8601String()]]]);
    ignoreChecks($user, $task);
    expect(app(MergeReadiness::class)->of($task->fresh()))->toBe(MergeReadiness::READY);

    changeWorkflow($task->repository, $user, ['uat' => ['enabled' => true, 'before_merge' => true]]);
    $task->update(['workflow_version_id' => app(WorkflowService::class)->currentVersionFor($task->repository)->id]);
    expect(app(TaskTesting::class)->readiness($task->fresh()))->toBe('before_merge');

    // Ignoring stopped, it waits on the checks again.
    app(IgnoredChecks::class)->stopIgnoring($task->fresh(), $user);
    expect(app(TaskTesting::class)->readiness($task->fresh()))->toBeNull();
});

test('ignoring needs a reason and someone who can approve plans', function () {
    [$user, , $task] = ignoredTeam();
    ignoreChecks($user, $task, ['reason' => ' '])->assertSessionHasErrors('reason');

    [$developer, $project, $other] = ignoredTeam(approves: false);
    $this->actingAs($developer)->get(route('projects.tasks.show', [$project, $other]))
        ->assertDontSee('data-ignore-checks', false)->assertSee('Follow up in new task');
    ignoreChecks($developer, $other)->assertForbidden();

    expect($task->fresh()->checks_state)->toBe(Task::CHECKS_FAILING)->and($other->fresh()->checks_state)->toBe(Task::CHECKS_FAILING);
});

test('people from another team can neither ignore, stop ignoring nor follow up', function () {
    [, , $task] = ignoredTeam();
    [$outsider] = ignoredTeam();

    ignoreChecks($outsider, $task)->assertNotFound();
    $this->delete(route('projects.tasks.checks.stop-ignoring', [$task->project_id, $task, $task->project_repository_id]))->assertNotFound();
    $this->post(route('projects.tasks.checks.follow-up', [$task->project_id, $task, $task->project_repository_id]))->assertNotFound();

    expect($task->fresh()->checks_state)->toBe(Task::CHECKS_FAILING)->and(Task::where('title', 'like', 'Follow up%')->exists())->toBeFalse();
});

test('a check nobody has seen fail is never ignored', function () {
    [$user, , $task] = ignoredTeam();

    ignoreChecks($user, $task, ['sha' => 'older12'])->assertSessionHas('error');

    // Another check failed after the page loaded.
    ignoredRuns(['audit' => 'failure', 'tests' => 'failure']);
    ignoreChecks($user, $task)->assertSessionHas('error');
    expect($task->fresh()->checks_state)->toBe(Task::CHECKS_FAILING);

    // And one that fails after the first was ignored counts as failing.
    ignoredRuns(['audit' => 'failure', 'tests' => 'running']);
    app(PullRequestFeedback::class)->checkHead($task->fresh(), 'head456');
    ignoreChecks($user, $task)->assertSessionMissing('error');
    app(PullRequestFeedback::class)->checkHead($task->fresh(), 'head456');
    expect($task->fresh()->checks_state)->toBe(Task::CHECKS_PENDING);

    ignoredRuns(['audit' => 'failure', 'tests' => 'failure']);
    app(PullRequestFeedback::class)->checkHead($task->fresh(), 'head456');
    expect($task->fresh()->checks_state)->toBe(Task::CHECKS_FAILING);
});

test('checks can\'t be ignored while Pilot is working, or when GitHub can\'t be read', function () {
    [$user, , $task] = ignoredTeam();
    $reply = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_PENDING, 'body' => '']);
    ignoreChecks($user, $task)->assertSessionHas('error', 'Wait for Pilot to finish what it\'s doing first.');
    $reply->delete();

    config()->set('testing.ignored_runs', null);
    Http::swap(new Factory);
    Http::fake(['*' => Http::response([], 500)]);
    ignoreChecks($user, $task)->assertSessionHas('error', 'Pilot couldn\'t read the checks from GitHub just now. Try again in a minute.');
    expect($task->fresh()->checks_state)->toBe(Task::CHECKS_FAILING);
});

test('a new commit brings the failure back to people, without Pilot fixing it on its own', function () {
    [$user, $project, $task] = ignoredTeam();
    ignoreChecks($user, $task);
    Bus::fake([GenerateAgentReply::class]);

    app(PullRequestFeedback::class)->checkHead($task->fresh(), 'next789');

    $task->refresh();
    expect($task->checks_state)->toBe(Task::CHECKS_FAILING)
        ->and($task->hasChecksLeftToPeople())->toBeTrue()
        ->and($task->messages()->where('external_id', 'checks:next789')->sole()->body)->toContain('Sam ignored the same failure on an earlier commit')
        ->and(app(TaskAttention::class)->forUser($user, collect([$task]))->first()['state'])->toMatchArray(['reason' => 'checks', 'label' => 'Checks failing, fix needed']);
    app(PullRequestFeedback::class)->answerWaiting($task);
    Bus::assertNotDispatchedAfterResponse(GenerateAgentReply::class);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertSee('Sam ignored this on an earlier commit');

    // A different failure is Pilot's to fix, as before.
    ignoredRuns(['audit' => 'failure', 'tests' => 'failure']);
    app(PullRequestFeedback::class)->checkHead($task->fresh(), 'more000');
    expect($task->fresh()->hasChecksLeftToPeople())->toBeFalse();
    Bus::assertDispatchedAfterResponse(GenerateAgentReply::class);
});

test('a plan approver can stop ignoring', function () {
    [$user, , $task] = ignoredTeam();
    ignoreChecks($user, $task);

    $this->delete(route('projects.tasks.checks.stop-ignoring', [$task->project_id, $task, $task->project_repository_id]))->assertSessionMissing('error');

    expect($task->fresh())->checks_state->toBe(Task::CHECKS_FAILING)->checks_ignored->toBeNull()
        ->and(AuditEvent::where('action', 'task.checks_ignore_removed')->count())->toBe(1);
});

test('a failing check can be followed up in a task of its own', function () {
    [$user, $project, $task, $repository] = ignoredTeam();
    $url = route('projects.tasks.checks.follow-up', [$project, $task, $repository->id]);

    $response = $this->actingAs($user)->post($url);

    $next = Task::where('title', 'Follow up failing checks: Add docs')->sole();
    $response->assertRedirect(route('projects.tasks.show', [$project, $next]));
    $activity = $next->messages()->where('source', TaskMessage::SOURCE_GITHUB)->sole();
    expect($next->project_repository_id)->toBe($repository->id)
        ->and($next->pull_request_number)->toBeNull()
        // What the check said is GitHub's word, never part of the request.
        ->and($next->description)->toContain('pull request #7')->not->toContain('advisory')
        ->and($activity->body)->toContain('Security advisory in acme/unrelated')
        ->and($activity->external_id)->toBe('failed-checks:head456')
        ->and($task->fresh()->checks_state)->toBe(Task::CHECKS_FAILING)
        ->and($task->messages()->get()->last()->body)->toContain('Sam started a follow-up task')
        ->and(AuditEvent::where('action', 'task.follow_up_started')->sole()->metadata)->toMatchArray(['task_id' => $next->id]);

    // Once: the button leads to the task instead, and still does once the check is ignored.
    $this->post($url)->assertSessionHas('error');
    expect(Task::where('title', 'like', 'Follow up%')->count())->toBe(1);
    $this->get(route('projects.tasks.show', [$project, $task]))->assertSee('See follow-up task')->assertDontSee('data-follow-up-checks', false);
    ignoreChecks($user, $task);
    $this->get(route('projects.tasks.show', [$project, $task]))->assertSee('See follow-up task');
});

test('the follow-up task\'s plan waits for approval, though it answers failed checks', function () {
    [$user, $project, $task, $repository] = ignoredTeam();
    $this->actingAs($user)->post(route('projects.tasks.checks.follow-up', [$project, $task, $repository->id]));
    $next = Task::where('title', 'like', 'Follow up%')->sole();
    $next->update(['pull_request_number' => 8, 'branch' => 'pilot/next', 'pull_request_url' => 'https://github.com/acme/shop/pull/8']);
    $reply = $next->messages()->where('role', TaskMessage::ROLE_ASSISTANT)->sole();
    $reply->update(['status' => TaskMessage::STATUS_COMPLETE, 'body' => "<plan>\nUpdate the package.\n</plan>"]);

    expect(app(PlanService::class)->recordFromReply($next, $reply)->fresh()->status)->toBe(TaskPlan::STATUS_PROPOSED);
});

test('a viewer can\'t follow up or ignore', function () {
    [$viewer, $project, $task, $repository] = ignoredTeam(OrganisationRole::Viewer, approves: false);

    $this->actingAs($viewer)->post(route('projects.tasks.checks.follow-up', [$project, $task, $repository->id]))->assertForbidden();
    ignoreChecks($viewer, $task)->assertForbidden();
});

test('on a task with several repositories, only the one named is ignored', function () {
    [$user, $project, $task, $shop] = ignoredTeam();
    $api = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/api', 'github_repository_id' => 556]);
    app(TaskRepositories::class)->add($task, $api, $user);
    $task->legIn($shop->id)->update(['status' => Task::STATUS_PR_OPEN]);
    $task->fresh()->legIn($api->id)->update(['status' => Task::STATUS_PR_OPEN, 'branch' => 'pilot/x', 'pull_request_number' => 12, 'pull_request_url' => 'https://github.com/acme/api/pull/12',
        'checks_state' => Task::CHECKS_FAILING, 'checks_sha' => 'head456', 'checks_failing' => 'audit']);
    $task->fresh()->update(['status' => Task::STATUS_PR_OPEN]);
    $task->messages()->where('status', TaskMessage::STATUS_PENDING)->delete();

    ignoreChecks($user, $task, repository: $api->id)->assertSessionMissing('error');

    $task = $task->fresh();
    expect($task->legIn($api->id)->checks_state)->toBe(Task::CHECKS_IGNORED)
        ->and($task->legIn($shop->id)->checks_state)->toBe(Task::CHECKS_FAILING)
        ->and($task->hasFailingChecks())->toBeTrue();

    ignoreChecks($user, $task, repository: $shop->id)->assertSessionMissing('error');
    expect($task->fresh()->hasFailingChecks())->toBeFalse();

    ignoreChecks($user, $task, repository: 999999)->assertNotFound();
});
