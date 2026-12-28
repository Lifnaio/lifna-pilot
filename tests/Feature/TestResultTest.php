<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskPlan;
use App\Models\TaskTestRun;
use App\Models\User;
use App\Services\Jira\JiraClient;
use App\Services\Jira\JiraFollowThrough;
use App\Services\Tasks\TaskProgress;
use App\Services\Tasks\TaskTesting;
use App\Services\Tasks\TestSteps;
use App\Services\Workflows\WorkflowService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/** A Jira task with a green pull request on a workflow that tests before merging, and a tester who can't approve plans. */
function testResultTask(array $extra = [], bool $linked = true): array
{
    $owner = User::factory()->create(['name' => 'Sam Picker']);
    $tester = User::factory()->create(['name' => 'Priya Shah']);
    $organisation = Organisation::factory()->create(['jira_cloud_id' => 'cloud-1', 'jira_site_url' => 'https://acme.atlassian.net', 'jira_site_name' => 'Acme']);
    $organisation->members()->attach($owner->id, ['role' => OrganisationRole::Owner]);
    $organisation->members()->attach($tester->id, ['role' => OrganisationRole::Reviewer, 'signs_off_testing' => true]);
    $organisation->jiraConnections()->create(['user_id' => $owner->id, 'access_token' => 'at-live', 'refresh_token' => 'rt-1', 'expires_at' => now()->addHour()]);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop', 'github_repository_id' => 555]);
    if ($linked) {
        $project->jiraLinks()->create(['jira_project_key' => 'SHOP', 'comment_test_steps' => true]);
    }
    $workflow = app(WorkflowService::class)->createFromTemplate($organisation, $owner, 'Testing', 'uat-before');
    $task = Task::factory()->for($project)->create([
        'project_repository_id' => $repository->id, 'created_by' => $owner->id, 'title' => 'Gift wrap',
        'source' => Task::SOURCE_JIRA, 'external_id' => 'SHOP-12', 'external_url' => 'https://acme.atlassian.net/browse/SHOP-12',
        'status' => Task::STATUS_PR_OPEN, 'branch' => 'pilot/task-gift-wrap', 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7',
        'checks_state' => Task::CHECKS_PASSING, 'checks_sha' => str_repeat('a', 40),
        'workflow_version_id' => $workflow->latestVersion()->first()->id, ...$extra,
    ]);

    return [$owner, $tester, $project, $task];
}

function recordResult(User $tester, Project $project, Task $task, array $data)
{
    $run = $task->testRuns()->where('status', TaskTestRun::STATUS_REQUESTED)->first()
        ?? app(TaskTesting::class)->request($task->fresh(), $task->creator, $tester, false);

    return test()->actingAs($tester)->post(route('projects.tasks.testing.record', [$project, $task, $run]), $data);
}

/** @return list<string> */
function resultComments(): array
{
    return Http::recorded(fn (Request $request) => $request->method() === 'POST' && str_contains($request->url(), '/issue/SHOP-12/comment'))
        ->map(fn ($pair) => app(JiraClient::class)->adfToText($pair[0]->data()['body']))->values()->all();
}

beforeEach(function () {
    Queue::fake();
    config()->set('testing.jira_status', 201);
    Http::fake([
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/SHOP-12/comment*' => fn () => Http::response(['id' => '900'], config('testing.jira_status')),
        '*' => Http::response([], 404),
    ]);
});

test('a pass stands out in the conversation, the task\'s status and Pilot state, with the note and what comes next', function () {
    [$owner, $tester, $project, $task] = testResultTask();
    recordResult($tester, $project, $task, ['result' => 'passed', 'note' => 'Works on <b>phones</b> too.']);

    $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))->assertOk()
        ->assertSee('data-test-result="passed"', false)->assertSee('data-test-verdict', false)
        ->assertSee('Priya Shah recorded a pass on aaaaaaa.')
        ->assertSee('Works on <b>phones</b> too.')
        ->assertSee('Next: someone reviews the pull request, then merges it on GitHub.')
        ->assertSeeText('testing passed, in review')
        ->assertSee('#7, testing passed, waiting for review in GitHub');
    expect(collect(app(TaskProgress::class)->steps($task->fresh()))->firstWhere('key', 'uat')['label'])->toBe('Testing passed');
});

test('a pass stops being shown as the task\'s result once Pilot pushes again', function () {
    [$owner, $tester, $project, $task] = testResultTask();
    recordResult($tester, $project, $task, ['result' => 'passed']);
    $task->fresh()->update(['checks_sha' => str_repeat('b', 40)]);

    $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))->assertOk()
        ->assertSee('Priya Shah recorded a pass on aaaaaaa.')
        ->assertDontSee('data-test-verdict', false)->assertDontSee('data-test-next', false)
        ->assertDontSeeText('testing passed, in review');
    expect(collect(app(TaskProgress::class)->steps($task->fresh()))->firstWhere('key', 'uat')['label'])->toBe('Test again');
});

test('a fail stands out the same way and doesn\'t repeat the note Pilot was sent', function () {
    [$owner, $tester, $project, $task] = testResultTask();
    recordResult($tester, $project, $task, ['result' => 'failed', 'note' => 'The gift note is cut off.']);

    $page = $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))->assertOk()
        ->assertSee('data-test-result="failed"', false)->assertSee('data-test-verdict', false)
        ->assertSee('The note has gone to Pilot to fix.')->assertDontSee('Tester\'s note');
    expect(substr_count($page->getContent(), 'The gift note is cut off.'))->toBe(1);
});

test('a ticket still in the tester\'s name after a pass no longer holds the task up', function () {
    [$owner, $tester, $project, $task] = testResultTask(['ticket_status' => 'UAT', 'ticket_in_uat' => true, 'ticket_assignee' => 'Priya Shah']);
    $task->update(['ticket_assignee_user_id' => $tester->id]);
    expect($task->fresh()->ticketHolder($owner))->toBe('Priya Shah');

    recordResult($tester, $project, $task, ['result' => 'passed']);
    expect($task->fresh()->ticketHolder($owner))->toBeNull();

    $task->fresh()->update(['checks_sha' => str_repeat('b', 40)]);
    expect($task->fresh()->ticketHolder($owner))->toBe('Priya Shah');
});

test('a tester who can\'t approve plans posts their result and note to the ticket with the ticked box', function (string $result, string $text) {
    [$owner, $tester, $project, $task] = testResultTask();
    app(TaskTesting::class)->request($task->fresh(), $owner, $tester, false);
    $this->actingAs($tester)->get(route('projects.tasks.show', [$project, $task]))->assertSee('Post the result to SHOP-12 in Jira');

    recordResult($tester, $project, $task, ['result' => $result, 'note' => 'Checked on a phone.', 'post_result' => '1'])
        ->assertSessionHas('status', fn (string $status) => str_contains($status, 'The result is on SHOP-12 too.'));

    expect(resultComments())->toHaveCount(1)
        ->and(resultComments()[0])->toContain($text)->toContain('Priya Shah tested aaaaaaa')->toContain('Checked on a phone.')
        ->and(AuditEvent::where('action', 'jira.test_result_requested')->sole()->actor_id)->toBe($tester->id)
        ->and(AuditEvent::where('action', 'jira.test_result_commented')->sole()->metadata)->toMatchArray(['key' => 'SHOP-12', 'test_run_id' => $task->testRuns()->first()->id]);
    $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('The testing result was posted to SHOP-12.')->assertDontSee('data-test-result-not-posted', false);
})->with([['passed', 'Testing passed.'], ['failed', 'Testing failed.']]);

test('an unticked box keeps the result and note off the ticket, from Send to Jira as well', function () {
    [$owner, $tester, $project, $task] = testResultTask();
    recordResult($tester, $project, $task, ['result' => 'passed', 'note' => 'Internal remark.', 'post_result' => '0'])->assertSessionHas('status');

    $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))->assertSee('the tester chose to keep it in Pilot');
    $this->post(route('projects.tasks.jira', [$project, $task]))->assertSessionHas('status', fn (string $text) => str_contains($text, 'The tester chose to keep the testing result in Pilot.'));
    expect(resultComments())->toBe([]);
});

test('Send to Jira posts a result recorded before the box existed, once', function () {
    [$owner, $tester, $project, $task] = testResultTask();
    recordResult($tester, $project, $task, ['result' => 'passed']);
    expect(resultComments())->toBe([]);

    $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))->assertSee('The testing result hasn\'t been posted to the ticket yet.');
    $this->post(route('projects.tasks.jira', [$project, $task]))->assertSessionHas('status', 'On SHOP-12: the testing result.');
    $this->post(route('projects.tasks.jira', [$project, $task]))->assertSessionHas('status', 'On SHOP-12: the testing result.');

    expect(resultComments())->toHaveCount(1);
});

test('Send to Jira posts a result nobody ticked only where the ticket takes testing comments or already has the test steps', function () {
    [$owner, $tester, $project, $task] = testResultTask();
    $project->jiraLinks()->update(['comment_test_steps' => false]);
    recordResult($tester, $project, $task, ['result' => 'passed']);

    $this->actingAs($owner)->post(route('projects.tasks.jira', [$project, $task]))->assertSessionHas('warning', fn (string $text) => str_contains($text, 'Not posted: the testing result, because that comment is turned off for SHOP.'));
    expect(resultComments())->toBe([]);

    $reply = $task->messages()->create(['role' => 'assistant', 'status' => 'complete', 'body' => 'Here is the plan.']);
    $task->plans()->create(['task_message_id' => $reply->id, 'version' => 1, 'body' => 'Add it.', 'test_steps' => '1. Open the basket.', 'status' => TaskPlan::STATUS_APPROVED, 'decided_by' => $owner->id, 'decided_at' => now(), 'test_steps_posted_at' => now()]);
    $this->post(route('projects.tasks.jira', [$project, $task]));
    expect(resultComments())->toHaveCount(1)->and(resultComments()[0])->toContain('Testing passed.');
});

test('a result Jira refuses still counts in Pilot, says so, and can be sent again', function () {
    [$owner, $tester, $project, $task] = testResultTask();
    config()->set('testing.jira_status', 400);
    recordResult($tester, $project, $task, ['result' => 'passed', 'post_result' => '1'])
        ->assertSessionHas('warning', fn (string $text) => str_contains($text, 'It didn\'t reach SHOP-12.'));

    expect($task->fresh()->testing_passed_at)->not->toBeNull()
        ->and($task->messages()->where('body', 'like', '%couldn\'t update SHOP-12%')->count())->toBe(1);

    config()->set('testing.jira_status', 201);
    $this->actingAs($owner)->post(route('projects.tasks.jira', [$project, $task]))->assertSessionHas('status', 'On SHOP-12: the testing result.');
});

test('the box isn\'t offered, and nothing is sent, when the Jira project isn\'t linked', function () {
    [$owner, $tester, $project, $task] = testResultTask(linked: false);
    app(TaskTesting::class)->request($task->fresh(), $owner, $tester, false);
    $this->actingAs($tester)->get(route('projects.tasks.show', [$project, $task]))->assertDontSee('data-test-post-result', false);

    recordResult($tester, $project, $task, ['result' => 'passed', 'post_result' => '1'])->assertSessionHas('status');
    expect(resultComments())->toBe([])->and(app(JiraFollowThrough::class)->testResultNotPosted($task->fresh()))->toBeNull();
});

test('someone from another team can\'t record a result or have it posted', function () {
    [$owner, $tester, $project, $task] = testResultTask();
    $run = app(TaskTesting::class)->request($task->fresh(), $owner, $tester, false);
    $outsider = User::factory()->create();
    Organisation::factory()->create()->members()->attach($outsider->id, ['role' => OrganisationRole::Owner]);

    expect($this->actingAs($outsider)->post(route('projects.tasks.testing.record', [$project, $task, $run]), ['result' => 'passed', 'post_result' => '1'])->status())->toBeIn([403, 404]);
    expect(resultComments())->toBe([])->and($run->fresh()->status)->toBe(TaskTestRun::STATUS_REQUESTED);
});

test('the steps a tester ticked are kept with the result, shown in Pilot and posted to the ticket with their own numbers', function () {
    [$owner, $tester, $project, $task] = testResultTask();
    $reply = $task->messages()->create(['role' => 'assistant', 'status' => 'complete', 'body' => 'Here is the plan.']);
    $plan = $task->plans()->create(['task_message_id' => $reply->id, 'version' => 1, 'body' => 'Add it.', 'test_steps' => "Use the preview.\n\n1. Open the basket.\n2. Add gift wrap.\n3. Pay for it.", 'status' => TaskPlan::STATUS_APPROVED, 'decided_by' => $owner->id, 'decided_at' => now()]);
    app(TaskTesting::class)->request($task->fresh(), $owner, $tester, false);
    $this->actingAs($tester)->get(route('projects.tasks.show', [$project, $task]))->assertSee('Use the preview.')->assertSee('2. Add gift wrap.')->assertSee('name="steps[]"', false);

    recordResult($tester, $project, $task, ['result' => 'passed', 'post_result' => '1', 'steps_plan' => $plan->id, 'steps' => ['0', '2', '9']]);

    expect($task->testRuns()->first()->stepsDone())->toBe([1 => 'Open the basket.', 3 => 'Pay for it.'])
        ->and(resultComments()[0])->toContain('Steps done (2 of 3):')->toContain('Step 1: Open the basket.')->toContain('Step 3: Pay for it.')->not->toContain('Add gift wrap');
    $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))->assertSee('Steps done (2 of 3)')->assertSee('3. Pay for it.');
});

test('nothing is said about steps when none are ticked, and another task\'s plan can\'t be named', function () {
    [$owner, $tester, $project, $task] = testResultTask();
    [, , , $other] = testResultTask();
    $reply = $other->messages()->create(['role' => 'assistant', 'status' => 'complete', 'body' => 'Here is the plan.']);
    $foreign = $other->plans()->create(['task_message_id' => $reply->id, 'version' => 1, 'body' => 'Add it.', 'test_steps' => '1. Secret step.', 'status' => TaskPlan::STATUS_APPROVED, 'decided_at' => now()]);

    recordResult($tester, $project, $task, ['result' => 'passed', 'post_result' => '1', 'steps_plan' => $foreign->id, 'steps' => ['0']]);

    expect($task->testRuns()->first()->steps)->toBeNull()
        ->and(resultComments()[0])->not->toContain('Steps done')->not->toContain('Secret step');
});

test('test steps are split into the ones to tick, keeping what belongs to each', function () {
    expect(TestSteps::split("Before 2pm.\n1. Open it.\n   - on a phone\n2) Close it."))->toBe(['intro' => 'Before 2pm.', 'steps' => ["Open it.\n- on a phone", 'Close it.']])
        ->and(TestSteps::split("- One\n- Two")['steps'])->toBe(['One', 'Two'])
        ->and(TestSteps::split('Just look at it.'))->toBe(['intro' => 'Just look at it.', 'steps' => []]);
});
