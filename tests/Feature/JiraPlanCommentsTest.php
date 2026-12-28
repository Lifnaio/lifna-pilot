<?php

use App\Enums\OrganisationRole;
use App\Jobs\ImplementApprovedPlan;
use App\Jobs\MoveJiraTicket;
use App\Models\AuditEvent;
use App\Models\JiraProjectLink;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\TaskTestRun;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Jira\JiraClient;
use App\Services\Jira\JiraFollowThrough;
use App\Services\Tasks\PlanService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

/** A team with a Jira site, a linked SHOP project and a task picked up from SHOP-12 by Sam. */
function planCommentsTeam(array $link = [], bool $uatBeforeMerge = true, bool $uat = true): array
{
    $user = User::factory()->create(['name' => 'Sam Picker']);
    $organisation = Organisation::factory()->create(['jira_cloud_id' => 'cloud-1', 'jira_site_url' => 'https://acme.atlassian.net', 'jira_site_name' => 'Acme']);
    $organisation->members()->attach($user->id, ['role' => OrganisationRole::Owner]);
    $organisation->jiraConnections()->create(['user_id' => $user->id, 'access_token' => 'at-live', 'refresh_token' => 'rt-1', 'expires_at' => now()->addHour()]);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop', 'github_repository_id' => 555]);
    changeWorkflow($repository, $user, ['uat' => ['enabled' => $uat, 'before_merge' => $uatBeforeMerge], 'tickets' => ['updates' => 'automatic']]);
    $link = $project->jiraLinks()->create(['jira_project_key' => 'SHOP', 'purpose' => JiraProjectLink::PURPOSE_WORK, ...$link]);
    $task = Task::factory()->for($project)->create([
        'project_repository_id' => $repository->id, 'created_by' => $user->id, 'title' => 'Fix VAT',
        'source' => Task::SOURCE_JIRA, 'external_id' => 'SHOP-12', 'external_url' => 'https://acme.atlassian.net/browse/SHOP-12',
        'mode' => Task::MODE_CHANGE,
    ]);

    return [$user, $organisation, $project, $task, $link];
}

function fakeJiraComments(): void
{
    Http::fake(['api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/SHOP-12/comment' => Http::response(['id' => '901'], 201)]);
}

/** @return list<string> the text of each comment sent to Jira */
function jiraCommentsSent(): array
{
    return Http::recorded(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/comment'))
        ->map(fn ($pair) => app(JiraClient::class)->adfToText($pair[0]->data()['body']))
        ->values()->all();
}

function approvedPlan(Task $task, ?string $steps = "1. Open the basket.\n2. Check the VAT line shows 20%.", int $version = 1): TaskPlan
{
    $reply = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => 'Here is the plan.']);

    return $task->plans()->create(['task_message_id' => $reply->id, 'version' => $version, 'body' => "Change the VAT rate in the basket.\n\n- Update the rate", 'test_steps' => $steps, 'status' => TaskPlan::STATUS_APPROVED, 'decided_by' => $task->created_by, 'decided_at' => now()]);
}

test('owners can turn on plan and test step comments for a Jira project, and the change is audited', function () {
    config()->set('services.atlassian.client_id', 'client');
    config()->set('services.atlassian.client_secret', 'secret');
    [$owner, , $project] = planCommentsTeam();
    Http::fake([
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/project/search*' => Http::response(['values' => [['key' => 'SHOP', 'name' => 'Shop']], 'isLast' => true]),
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/project/SHOP/statuses' => Http::response([]),
    ]);

    $this->actingAs($owner)->get(route('projects.settings', $project))
        ->assertSeeInOrder(['The plan', 'Once someone approves it', 'Test steps in plain English', 'When someone reviews the pull request or moves the ticket to UAT']);

    $this->put(route('projects.jira', $project), ['links' => [$project->id => [[
        'key' => 'SHOP', 'purpose' => 'work', 'comment_on_plan' => '1', 'comment_test_steps' => '1',
    ]]]])->assertRedirect(route('projects.settings', $project).'#jira');

    $link = $project->jiraLinks()->sole();
    expect($link->commentsOnPlanApproved())->toBeTrue()
        ->and($link->commentsTestSteps())->toBeTrue()
        ->and($link->followsThrough())->toBeTrue()
        ->and(AuditEvent::where('action', 'project.jira_links_changed')->latest('id')->first()->metadata['to'])
        ->toBe(['SHOP work comment-plan comment-test-steps']);
});

test('support projects never post plans or test steps, whatever was saved', function () {
    [, , , , $link] = planCommentsTeam(['purpose' => JiraProjectLink::PURPOSE_SUPPORT, 'comment_on_plan_approved' => true, 'comment_test_steps' => true]);

    expect($link->commentsOnPlanApproved())->toBeFalse()->and($link->commentsTestSteps())->toBeFalse();
});

test('an owner of one team cannot turn on plan comments for another team\'s Jira project', function () {
    [, , $theirProject] = planCommentsTeam();
    [$owner] = planCommentsTeam();

    $this->actingAs($owner)->put(route('projects.jira', $theirProject), ['links' => [$theirProject->id => [['key' => 'SHOP', 'comment_on_plan' => '1', 'comment_test_steps' => '1']]]]);

    $link = $theirProject->jiraLinks()->sole();
    expect($link->comment_on_plan_approved)->toBeFalse()->and($link->comment_test_steps)->toBeFalse();
});

test('the agent\'s test steps are kept apart from the plan and shown with it for approval', function () {
    [$user, , $project, $task] = planCommentsTeam();
    $reply = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE,
        'body' => "Here is the plan.\n<plan>\nChange the VAT rate.\n\n<test_steps>\n1. Open the basket.\n2. Check the VAT line shows 20%.\n</test_steps>\n</plan>"]);

    $plan = app(PlanService::class)->recordFromReply($task, $reply);

    expect($plan->body)->toBe('Change the VAT rate.')
        ->and($plan->test_steps)->toBe("1. Open the basket.\n2. Check the VAT line shows 20%.")
        ->and($reply->fresh()->body)->toBe('Here is the plan.');

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()
        ->assertSee('Test steps for a tester')
        ->assertSee('Check the VAT line shows 20%.');
});

test('approving a plan posts it to the ticket as the person who picked the ticket up', function () {
    [$picker, $organisation, $project, $task] = planCommentsTeam(['comment_on_plan_approved' => true]);
    $approver = User::factory()->create(['name' => 'Alex Approver']);
    $organisation->members()->attach($approver->id, ['role' => OrganisationRole::Developer, 'approves_plans' => true]);
    $plan = $task->plans()->create(['version' => 1, 'body' => 'Change the VAT rate in the basket.', 'test_steps' => '1. Open the basket.']);
    $task->update(['status' => Task::STATUS_PLAN_READY]);
    Bus::fake([ImplementApprovedPlan::class, MoveJiraTicket::class]);

    $this->actingAs($approver)->post(route('projects.tasks.plans.approve', [$project, $task, $plan]));

    Bus::assertDispatched(MoveJiraTicket::class, fn (MoveJiraTicket $job) => $job->task->is($task) && $job->stage === 'plan_approved');

    fakeJiraComments();
    app(JiraFollowThrough::class)->move($task, 'plan_approved');

    expect(jiraCommentsSent())->toBe(["Plan v1 was approved in Pilot by Alex Approver.\n\nChange the VAT rate in the basket."]);
    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer at-live'));
    $event = AuditEvent::where('action', 'jira.plan_commented')->sole();
    expect($event->actor_id)->toBe($picker->id)
        ->and($event->metadata)->toEqualCanonicalizing(['key' => 'SHOP-12', 'jira_comment_id' => '901', 'version' => 1]);
});

test('plans Pilot approved itself to fix failing checks are not posted', function () {
    [, , , $task] = planCommentsTeam(['comment_on_plan_approved' => true]);
    $task->plans()->create(['version' => 2, 'body' => 'Fix the lint error.', 'status' => TaskPlan::STATUS_APPROVED, 'decision_note' => TaskPlan::AUTOMATIC_CHECKS_NOTE, 'decided_at' => now()]);
    Bus::fake([MoveJiraTicket::class]);
    fakeJiraComments();

    app(JiraFollowThrough::class)->reached($task, 'plan_approved');
    app(JiraFollowThrough::class)->move($task, 'plan_approved');

    Bus::assertNotDispatched(MoveJiraTicket::class);
    expect(jiraCommentsSent())->toBe([]);
});

/** Fakes the ticket in To do (10001), with Jira's workflow offering a move to UAT (10003). */
function fakeUatTicket(): void
{
    Http::fake([
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/SHOP-12/comment' => Http::response(['id' => '901'], 201),
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/SHOP-12/transitions' => fn (Request $request) => $request->method() === 'GET'
            ? Http::response(['transitions' => [['id' => '31', 'name' => 'To UAT', 'to' => ['id' => '10003', 'name' => 'UAT']]]])
            : Http::response(null, 204),
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/SHOP-12*' => Http::response(['fields' => ['status' => ['id' => '10001']]]),
    ]);
}

function uatMovesSent(): int
{
    return Http::recorded(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/transitions'))->count();
}

test('opening a pull request or merging never moves the ticket to UAT or posts the test steps on its own', function () {
    [, , , $task] = planCommentsTeam(['comment_test_steps' => true, 'status_moves' => ['uat' => '10003']]);
    approvedPlan($task);
    $task->update(['status' => Task::STATUS_PR_OPEN, 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7']);
    Bus::fake([MoveJiraTicket::class]);
    fakeUatTicket();

    app(JiraFollowThrough::class)->reached($task, 'pr_opened');
    app(JiraFollowThrough::class)->reached($task, 'merged');
    app(JiraFollowThrough::class)->move($task, 'pr_opened');
    app(JiraFollowThrough::class)->move($task, 'merged');

    Bus::assertNotDispatched(MoveJiraTicket::class);
    expect(jiraCommentsSent())->toBe([])->and(uatMovesSent())->toBe(0);
});

test('Move to UAT moves the ticket and posts the test steps once, as the person who picked it up', function () {
    [$user, $organisation, $project, $task] = planCommentsTeam(['comment_test_steps' => true, 'status_moves' => ['picked_up' => '10002', 'uat' => '10003']]);
    $plan = approvedPlan($task);
    $task->update(['status' => Task::STATUS_PR_OPEN, 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7']);
    $approver = User::factory()->create();
    $organisation->members()->attach($approver->id, ['role' => OrganisationRole::Developer, 'approves_plans' => true]);
    fakeUatTicket();

    $this->actingAs($approver)->get(route('projects.tasks.show', [$project, $task]))->assertSee('Move to UAT');
    $this->post(route('projects.tasks.jira.uat', [$project, $task]))
        ->assertRedirect(route('projects.tasks.show', [$project, $task]))
        ->assertSessionHas('status', fn ($status) => str_starts_with($status, 'Sent to UAT.'));
    $this->post(route('projects.tasks.jira.uat', [$project, $task]));

    expect(jiraCommentsSent())->toBe(["Ready for testing. Steps to check this change:\n\n- Open the basket.\n- Check the VAT line shows 20%."])
        ->and(uatMovesSent())->toBe(2)
        ->and($plan->fresh()->test_steps_posted_at)->not->toBeNull()
        ->and(AuditEvent::where('action', 'jira.uat_requested')->count())->toBe(2)
        ->and(AuditEvent::where('action', 'jira.uat_requested')->first()->actor_id)->toBe($approver->id)
        ->and(AuditEvent::where('action', 'jira.status_moved')->first())
        ->actor_id->toBe($user->id)
        ->metadata->toMatchArray(['stage' => 'uat', 'to' => '10003'])
        ->and(AuditEvent::where('action', 'jira.test_steps_commented')->sole()->metadata)->toMatchArray(['key' => 'SHOP-12', 'version' => 1]);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertSee('Posted to SHOP-12 for testers');
});

test('Move to UAT is offered only with a pull request, a UAT status or test steps, and a workflow with UAT', function () {
    [$owner, , $project, $task] = planCommentsTeam(['status_moves' => ['uat' => '10003']]);
    $followThrough = app(JiraFollowThrough::class);
    expect($followThrough->canMoveToUat($task))->toBeFalse();
    $this->actingAs($owner)->post(route('projects.tasks.jira.uat', [$project, $task]))->assertForbidden();

    $task->update(['status' => Task::STATUS_PR_OPEN, 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7']);
    expect($followThrough->canMoveToUat($task->fresh()))->toBeTrue();

    [, , , $quiet] = planCommentsTeam();
    $quiet->update(['pull_request_url' => 'https://github.com/acme/shop/pull/8']);
    expect($followThrough->canMoveToUat($quiet))->toBeFalse();

    [, , , $noUat] = planCommentsTeam(['comment_test_steps' => true], uat: false);
    $noUat->update(['pull_request_url' => 'https://github.com/acme/shop/pull/9']);
    expect($followThrough->canMoveToUat($noUat))->toBeFalse();

    [$supportOwner, , $supportProject, $support] = planCommentsTeam(['purpose' => JiraProjectLink::PURPOSE_SUPPORT, 'status_moves' => ['uat' => '10003']]);
    $support->update(['pull_request_url' => 'https://github.com/acme/shop/pull/10']);
    expect($followThrough->canMoveToUat($support))->toBeFalse();
    $this->actingAs($supportOwner)->get(route('projects.tasks.show', [$supportProject, $support]))->assertDontSee('data-move-to-uat', false);
});

test('only people who can approve plans can move a ticket to UAT, and never another team\'s', function () {
    [, $organisation, $project, $task] = planCommentsTeam(['status_moves' => ['uat' => '10003']]);
    $task->update(['status' => Task::STATUS_PR_OPEN, 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7']);
    $developer = User::factory()->create();
    $organisation->members()->attach($developer->id, ['role' => OrganisationRole::Developer]);
    [$outsider] = planCommentsTeam();
    Http::fake();

    $this->actingAs($developer)->get(route('projects.tasks.show', [$project, $task]))->assertDontSee('data-move-to-uat', false);
    $this->post(route('projects.tasks.jira.uat', [$project, $task]))->assertForbidden();
    $this->actingAs($outsider)->post(route('projects.tasks.jira.uat', [$project, $task]))->assertNotFound();

    Http::assertNothingSent();
    expect(AuditEvent::where('action', 'jira.uat_requested')->count())->toBe(0);
});

test('the latest approved plan with test steps is used, and nothing is posted without steps', function () {
    [$owner, , $project, $task] = planCommentsTeam(['comment_test_steps' => true]);
    approvedPlan($task, '1. Old steps.', 1);
    approvedPlan($task, '1. New steps.', 2);
    approvedPlan($task, null, 3);
    $task->update(['status' => Task::STATUS_PR_OPEN, 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7']);
    fakeJiraComments();

    $this->actingAs($owner)->post(route('projects.tasks.jira.uat', [$project, $task]));
    expect(jiraCommentsSent())->toBe(["Ready for testing. Steps to check this change:\n\n- New steps."]);

    [$quietOwner, , $quietProject, $quiet] = planCommentsTeam(['comment_test_steps' => true]);
    approvedPlan($quiet, null);
    $quiet->update(['status' => Task::STATUS_PR_OPEN, 'pull_request_number' => 8, 'pull_request_url' => 'https://github.com/acme/shop/pull/8']);
    $this->actingAs($quietOwner)->post(route('projects.tasks.jira.uat', [$quietProject, $quiet]));
    expect(jiraCommentsSent())->toHaveCount(1);
});

test('another team\'s comment settings for the same Jira project key never post this team\'s plans', function () {
    planCommentsTeam(['comment_on_plan_approved' => true, 'comment_test_steps' => true]);
    [, , , $task] = planCommentsTeam();
    approvedPlan($task);
    fakeJiraComments();

    app(JiraFollowThrough::class)->move($task, 'plan_approved');
    app(JiraFollowThrough::class)->moveToUat($task, $task->creator);

    expect(jiraCommentsSent())->toBe([]);
});

test('a refused comment is explained in the task without stopping it', function () {
    [, , , $task] = planCommentsTeam(['comment_on_plan_approved' => true]);
    approvedPlan($task);
    Http::fake(['api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/SHOP-12/comment' => Http::response(null, 403)]);

    app(JiraFollowThrough::class)->move($task, 'plan_approved');

    expect($task->messages()->reorder('id', 'desc')->first()->body)->toContain("I couldn't update SHOP-12 in Jira for \"plan approved\"")
        ->and(AuditEvent::where('action', 'jira.status_move_failed')->sole()->metadata['stage'])->toBe('plan_approved');
});

test('approving a plan updates Jira before the build starts, so a long or cut-off build never holds it up', function () {
    [$picker, , $project, $task] = planCommentsTeam(['comment_on_plan_approved' => true]);
    $plan = $task->plans()->create(['version' => 1, 'body' => 'Change the VAT rate in the basket.']);
    $task->update(['status' => Task::STATUS_PLAN_READY]);
    Bus::fake([ImplementApprovedPlan::class]);
    fakeJiraComments();
    $commentsWhenAfterResponseWorkStarted = null;
    // Registered first, so it runs ahead of every after-response job, including the build.
    app()->terminating(function () use (&$commentsWhenAfterResponseWorkStarted) {
        $commentsWhenAfterResponseWorkStarted = count(jiraCommentsSent());
    });

    $this->actingAs($picker)->post(route('projects.tasks.plans.approve', [$project, $task, $plan]));

    expect($commentsWhenAfterResponseWorkStarted)->toBe(1)
        ->and(jiraCommentsSent())->toHaveCount(1);
    Bus::assertDispatchedAfterResponse(ImplementApprovedPlan::class);
});

test('an unexpected error while updating Jira is explained in the task and audited', function () {
    [, , , $task] = planCommentsTeam(['comment_on_plan_approved' => true]);
    approvedPlan($task);
    $this->mock(JiraClient::class, fn ($mock) => $mock->shouldReceive('addComment')->andThrow(new RuntimeException('Unexpected reply')));

    app(JiraFollowThrough::class)->move($task, 'plan_approved');

    expect($task->messages()->reorder('id', 'desc')->first()->body)->toContain('Something went wrong while updating Jira.')
        ->and(AuditEvent::where('action', 'jira.status_move_failed')->sole()->metadata['reason'])->toBe('Something went wrong while updating Jira.');
});

test('the task page says when Pilot won\'t change the ticket, and points owners to Settings', function () {
    [$owner, $organisation, $project, $task] = planCommentsTeam();
    $developer = User::factory()->create();
    $organisation->members()->attach($developer->id, ['role' => OrganisationRole::Developer]);

    $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('data-jira-update="off"', false)
        ->assertSee('no status moves or comments are chosen for SHOP')
        ->assertSee('Choose Jira updates in Settings');

    $this->actingAs($developer)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('no status moves or comments are chosen for SHOP')
        ->assertDontSee('Choose Jira updates in Settings');

    $project->jiraLinks()->delete();

    $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('data-jira-update="unlinked"', false)
        ->assertSee('the SHOP Jira project isn\'t linked in your team\'s repository defaults', false);
});

test('the task page shows the last Jira update, or why it failed', function () {
    [$owner, , $project, $task] = planCommentsTeam(['comment_on_plan_approved' => true]);
    approvedPlan($task);

    $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))->assertSee('Nothing sent to Jira yet.');

    Http::fake(['api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/SHOP-12/comment' => Http::sequence()->push(['id' => '901'], 201)->push(null, 403)]);
    app(JiraFollowThrough::class)->move($task, 'plan_approved');

    $this->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('data-jira-update="done"', false)
        ->assertSee('Commented with plan v1.');

    approvedPlan($task, version: 2);
    app(JiraFollowThrough::class)->move($task, 'plan_approved');

    $this->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('data-jira-update="failed"', false)
        ->assertSee('Couldn&#039;t update the ticket for &quot;plan approved&quot;.', false)
        ->assertSee('isn&#039;t allowed to change this ticket', false);
});

test('tasks not from Jira show no Jira updates', function () {
    [$owner, , $project, $task] = planCommentsTeam();
    $task->update(['source' => Task::SOURCE_MANUAL, 'external_id' => null, 'external_url' => null]);

    $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))->assertDontSee('data-jira-update', false);
});

test('another team cannot see a task\'s Jira updates', function () {
    [, , $project, $task] = planCommentsTeam(['comment_on_plan_approved' => true]);
    [$outsider] = planCommentsTeam();

    $this->actingAs($outsider)->get(route('projects.tasks.show', [$project, $task]))->assertNotFound();
});

test('a stage reached inside an after-response job, such as a plan approved by Fix and push, still updates Jira', function () {
    [$picker, , $project, $task] = planCommentsTeam(['comment_on_plan_approved' => true]);
    approvedPlan($task);
    fakeJiraComments();
    // Stands in for the agent's reply or the build, which run after the response, when deferred callbacks have already run.
    app()->terminating(fn () => app(JiraFollowThrough::class)->reached($task, 'plan_approved'));

    $this->actingAs($picker)->get(route('dashboard'));

    expect(jiraCommentsSent())->toHaveCount(1)
        ->and(AuditEvent::where('action', 'jira.plan_commented')->count())->toBe(1);
});

test('a stage reached inside an after-response job of a console command still updates Jira', function () {
    [, , , $task] = planCommentsTeam(['comment_on_plan_approved' => true]);
    approvedPlan($task);
    fakeJiraComments();
    app()->terminating(fn () => app(JiraFollowThrough::class)->reached($task, 'plan_approved'));

    $this->artisan('list')->assertSuccessful();
    app(Kernel::class)->terminate(null, 0);

    expect(jiraCommentsSent())->toHaveCount(1);
});

test('send to Jira posts the plan and the pull request once, and never moves the ticket', function () {
    [$owner, , $project, $task, $link] = planCommentsTeam(['comment_on_plan_approved' => true, 'comment_on_pull_request' => true]);
    $link->update(['status_moves' => ['picked_up' => '10001', 'uat' => '10003']]);
    approvedPlan($task);
    // Even once someone has asked for UAT: the ticket may have moved on in Jira since.
    app(AuditLogger::class)->record($task->project->organisation, $owner, 'jira.uat_requested', $task, ['key' => 'SHOP-12']);
    $task->update(['status' => Task::STATUS_PR_OPEN, 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7']);
    Http::fake([
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/SHOP-12/comment' => Http::response(['id' => '901'], 201),
    ]);

    $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))->assertSee('Send to Jira');
    $this->post(route('projects.tasks.jira', [$project, $task]))->assertRedirect(route('projects.tasks.show', [$project, $task]));
    $this->post(route('projects.tasks.jira', [$project, $task]));

    expect(jiraCommentsSent())->toBe([
        "Plan v1 was approved in Pilot by Sam Picker.\n\nChange the VAT rate in the basket.\n\n- Update the rate",
        'Pilot opened a pull request for this ticket: https://github.com/acme/shop/pull/7',
    ])
        ->and(uatMovesSent())->toBe(0)
        ->and(AuditEvent::where('action', 'jira.status_moved')->exists())->toBeFalse()
        ->and(AuditEvent::where('action', 'jira.caught_up')->count())->toBe(2);
});

test('only people who can approve plans can send a task to Jira, and never another team\'s', function () {
    [, $organisation, $project, $task] = planCommentsTeam(['comment_on_plan_approved' => true]);
    approvedPlan($task);
    $viewer = User::factory()->create();
    $organisation->members()->attach($viewer->id, ['role' => OrganisationRole::Viewer]);
    [$outsider] = planCommentsTeam();
    Http::fake();

    $this->actingAs($viewer)->get(route('projects.tasks.show', [$project, $task]))->assertDontSee('Send to Jira');
    $this->post(route('projects.tasks.jira', [$project, $task]))->assertForbidden();
    $this->actingAs($outsider)->post(route('projects.tasks.jira', [$project, $task]))->assertNotFound();

    Http::assertNothingSent();
});

test('a plan already posted is not posted again when the stage is reached again', function () {
    [, , , $task] = planCommentsTeam(['comment_on_plan_approved' => true]);
    approvedPlan($task);
    fakeJiraComments();

    app(JiraFollowThrough::class)->move($task, 'plan_approved');
    app(JiraFollowThrough::class)->move($task, 'plan_approved');

    expect(jiraCommentsSent())->toHaveCount(1);
});

test('send to Jira posts the plan that was built even after a follow-up plan replaced it', function () {
    [$owner, , $project, $task] = planCommentsTeam(['comment_on_plan_approved' => true]);
    approvedPlan($task);
    $task->update(['status' => Task::STATUS_PR_OPEN, 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7']);
    $reply = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => "Follow-up.\n<plan>\nFix the review comment.\n</plan>"]);
    app(PlanService::class)->recordFromReply($task, $reply);
    fakeJiraComments();

    $this->actingAs($owner)->post(route('projects.tasks.jira', [$project, $task]));

    expect(jiraCommentsSent())->toBe(["Plan v1 was approved in Pilot by Sam Picker.\n\nChange the VAT rate in the basket.\n\n- Update the rate"]);
});

test('send to Jira says when plan comments are off, and plans Pilot approved itself are never posted', function () {
    [$owner, , $project, $task] = planCommentsTeam();
    approvedPlan($task)->update(['decided_by' => null, 'decision_note' => TaskPlan::AUTOMATIC_CHECKS_NOTE]);
    Http::fake();

    $this->actingAs($owner)->post(route('projects.tasks.jira', [$project, $task]))
        ->assertSessionMissing('status')
        ->assertSessionHas('warning', fn ($text) => str_contains($text, 'turned off for SHOP') && str_contains($text, 'the test steps'));

    $task->project->jiraLinks()->update(['comment_on_plan_approved' => true]);
    $this->post(route('projects.tasks.jira', [$project, $task]));

    expect(jiraCommentsSent())->toBe([]);
});

test('the task page says why an approved plan is not on the ticket', function () {
    [$owner, $organisation, $project, $task, $link] = planCommentsTeam(['comment_on_pull_request' => true]);
    $page = fn () => $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))->assertOk();
    $page()->assertDontSee('data-plan-not-posted', false);

    approvedPlan($task);
    $page()->assertSee('Plan v1 wasn&#039;t posted: plan comments are off for SHOP.', false)->assertSee('Choose Jira updates in Settings');
    $developer = User::factory()->create();
    $organisation->members()->attach($developer->id, ['role' => OrganisationRole::Developer]);
    $this->actingAs($developer)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('data-plan-not-posted', false)->assertDontSee('Choose Jira updates in Settings');

    $link->update(['comment_on_plan_approved' => true]);
    $page()->assertSee('Plan v1 hasn&#039;t been posted to the ticket yet.', false)->assertDontSee('Choose Jira updates in Settings');

    fakeJiraComments();
    app(JiraFollowThrough::class)->move($task, 'plan_approved');
    $page()->assertDontSee('data-plan-not-posted', false)->assertSee('Commented with plan v1.');
});

test('an approved plan is posted to Jira formatted, not as raw markdown', function () {
    [, , , $task] = planCommentsTeam(['comment_on_plan_approved' => true]);
    $plan = approvedPlan($task);
    $plan->update(['body' => "**Summary**\nAdd a filter.\n\n- `src/Report.php`"]);
    fakeJiraComments();

    app(JiraFollowThrough::class)->move($task, 'plan_approved');

    $body = Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/comment'))->first()[0]->data()['body'];
    expect(json_encode($body))->not->toContain('**')
        ->and(collect($body['content'])->pluck('type')->all())->toBe(['paragraph', 'paragraph', 'bulletList']);
});

test('handing testing to someone can move the ticket to UAT in the same step, and can skip the email', function () {
    Notification::fake();
    [$user, $organisation, $project, $task] = planCommentsTeam(['comment_test_steps' => true, 'status_moves' => ['uat' => '10003']]);
    approvedPlan($task);
    $task->update(['status' => Task::STATUS_PR_OPEN, 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7', 'checks_state' => Task::CHECKS_PASSING, 'checks_sha' => str_repeat('a', 40)]);
    $tester = User::factory()->create(['name' => 'Priya Tester']);
    $organisation->members()->attach($tester->id, ['role' => OrganisationRole::Developer, 'approves_plans' => true]);
    $organisation->members()->updateExistingPivot($user->id, ['approves_plans' => true]);
    fakeUatTicket();

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('Also email the tester')
        ->assertSee('Move SHOP-12 to UAT in Jira');

    $this->post(route('projects.tasks.testing.store', [$project, $task]), ['tester_id' => $tester->id, 'email' => '0', 'move_to_uat' => '1'])
        ->assertSessionHas('status', 'Priya Tester has been asked to test it. They\'ll see it under Needs you. The ticket is on its way to UAT: the Jira updates line shows how it went.');

    expect(uatMovesSent())->toBe(1)
        ->and(AuditEvent::where('action', 'jira.uat_requested')->sole()->actor_id)->toBe($user->id)
        ->and(AuditEvent::where('action', 'task.testing_requested')->sole()->metadata)->toMatchArray(['email' => false]);
    Notification::assertNothingSent();
});

test('send to Jira reports the plan and test steps, and posts both once the settings are on', function () {
    [$owner, , $project, $task, $link] = planCommentsTeam(['status_moves' => ['uat' => '10003']]);
    $plan = approvedPlan($task);
    $task->update(['status' => Task::STATUS_MERGED, 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7', 'merged_at' => now()]);
    // Tested by the person themselves, without Move to UAT.
    $task->testRuns()->create(['tester_id' => $owner->id, 'requested_by' => $owner->id, 'commits' => [], 'status' => TaskTestRun::STATUS_PASSED, 'recorded_at' => now()]);
    fakeJiraComments();
    $url = route('projects.tasks.jira', [$project, $task]);

    $this->actingAs($owner)->followingRedirects()->post($url)
        ->assertSee('Not posted: the plan, the test steps and the testing result, because those comments are turned off for SHOP.')
        ->assertSee(route('projects.settings', $project).'#jira', false)->assertDontSee('Sent to Jira.');
    expect(jiraCommentsSent())->toBe([]);

    $link->update(['comment_on_plan_approved' => true, 'comment_test_steps' => true]);
    $this->followingRedirects()->post($url)->assertSee('On SHOP-12: plan v1, the test steps and the testing result.');

    expect(jiraCommentsSent())->toHaveCount(3)
        ->and($plan->fresh()->test_steps_posted_at)->not->toBeNull()
        // Its status is the team's to move: testing it yourself never asked for UAT.
        ->and(uatMovesSent())->toBe(0);

    $this->post($url);
    expect(jiraCommentsSent())->toHaveCount(3);
});

test('send to Jira says a refused plan isn\'t on the ticket, and keeps test steps back until testing starts', function () {
    [$owner, , $project, $task] = planCommentsTeam(['comment_on_plan_approved' => true, 'comment_test_steps' => true]);
    approvedPlan($task);
    Http::fake(['api.atlassian.com/*' => Http::response(null, 400)]);

    $this->actingAs($owner)->post(route('projects.tasks.jira', [$project, $task]))
        ->assertSessionMissing('status')
        ->assertSessionHas('warning', fn ($text) => str_contains($text, 'Not posted: plan v1') && str_contains($text, 'once testing starts') && ! str_contains($text, 'On SHOP-12'));
});

test('someone who can\'t change the settings is told who can', function () {
    [, $organisation, $project, $task] = planCommentsTeam();
    approvedPlan($task);
    $reviewer = User::factory()->create();
    $organisation->members()->attach($reviewer->id, ['role' => OrganisationRole::Reviewer, 'approves_plans' => true]);
    Http::fake();

    $this->actingAs($reviewer)->post(route('projects.tasks.jira', [$project, $task]))
        ->assertSessionHas('warning', fn ($text) => str_contains($text, 'An owner or admin can change that'))->assertSessionMissing('warning_link');
});

test('plan and test step comments start ticked for a new Jira project and leave linked ones alone', function () {
    [$owner, , $project] = planCommentsTeam();
    config()->set('services.atlassian.client_id', 'client');
    config()->set('services.atlassian.client_secret', 'secret');
    Http::fake(['api.atlassian.com/*' => Http::response(['values' => [], 'isLast' => true])]);

    $page = new DOMXPath(tap(new DOMDocument, fn ($dom) => @$dom->loadHTML($this->actingAs($owner)->get(route('projects.settings', $project))->assertOk()->getContent())));
    $checked = fn (int $row, string $name) => $page->query("//input[@type='checkbox' and @name='links[{$project->id}][{$row}][{$name}]']")->item(0)->hasAttribute('checked');

    expect($checked(0, 'comment_on_plan'))->toBeFalse()->and($checked(0, 'comment_test_steps'))->toBeFalse()
        ->and($checked(1, 'comment_on_plan'))->toBeTrue()->and($checked(1, 'comment_test_steps'))->toBeTrue()
        ->and($checked(1, 'comment_on_pr'))->toBeFalse();
});

test('send to Jira leaves a merged, tested and archived task\'s ticket where the team put it', function () {
    [$owner, , $project, $task] = planCommentsTeam(['comment_on_plan_approved' => true, 'status_moves' => ['picked_up' => '10001', 'uat' => '10003']]);
    approvedPlan($task);
    $task->update(['status' => Task::STATUS_MERGED, 'pull_request_number' => 337, 'pull_request_url' => 'https://github.com/acme/shop/pull/337', 'merged_at' => now(), 'testing_passed_at' => now(), 'archived_at' => now()]);
    // "Ready to release" is a status Pilot was never told about, and Jira would allow the way back.
    Http::fake([
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/SHOP-12/comment' => Http::response(['id' => '901'], 201),
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/SHOP-12/transitions*' => Http::response(['transitions' => [['id' => '11', 'name' => 'Back', 'to' => ['id' => '10001', 'name' => 'In Progress']]]]),
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/SHOP-12*' => Http::response(['fields' => ['status' => ['id' => '10007', 'name' => 'Ready to Release', 'statusCategory' => ['key' => 'indeterminate']]]]),
    ]);

    $this->actingAs($owner)->post(route('projects.tasks.jira', [$project, $task]));

    expect(jiraCommentsSent())->toHaveCount(1)->and(uatMovesSent())->toBe(0);
});

test('send to Jira doesn\'t count an earlier plan\'s test steps as the ones for the change now', function () {
    [$owner, , $project, $task] = planCommentsTeam(['comment_on_plan_approved' => true, 'comment_test_steps' => true]);
    approvedPlan($task)->update(['status' => TaskPlan::STATUS_SUPERSEDED, 'test_steps_posted_at' => now()]);
    $latest = approvedPlan($task, '1. Open the refund page.', 2);
    fakeJiraComments();
    $url = route('projects.tasks.jira', [$project, $task]);

    $this->actingAs($owner)->post($url)
        ->assertSessionHas('status', fn ($text) => str_contains($text, 'plan v2') && ! str_contains($text, 'and the test steps') && str_contains($text, 'once testing starts'));

    $task->testRuns()->create(['tester_id' => $owner->id, 'requested_by' => $owner->id, 'commits' => [], 'status' => TaskTestRun::STATUS_PASSED, 'recorded_at' => now()]);
    $this->post($url)->assertSessionHas('status', 'On SHOP-12: plan v2, the test steps and the testing result.');

    expect(jiraCommentsSent())->toHaveCount(3)->and(jiraCommentsSent()[1])->toContain('Open the refund page.')
        ->and($latest->fresh()->test_steps_posted_at)->not->toBeNull();
});

test('send to Jira posts test steps that Reviewed could not', function () {
    [$owner, , $project, $task] = planCommentsTeam(['comment_test_steps' => true]);
    $plan = approvedPlan($task);
    $task->update(['status' => Task::STATUS_PR_OPEN, 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7']);
    Http::fake(['api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/SHOP-12/comment' => Http::sequence()->push(null, 400)->push(['id' => '901'], 201)]);

    expect(app(JiraFollowThrough::class)->postTestSteps($task, $owner))->toBeFalse();
    $this->actingAs($owner)->post(route('projects.tasks.jira', [$project, $task]));

    expect($plan->fresh()->test_steps_posted_at)->not->toBeNull();
});
