<?php

use App\Enums\OrganisationRole;
use App\Jobs\GenerateAgentReply;
use App\Jobs\ImplementApprovedPlan;
use App\Jobs\MoveJiraTicket;
use App\Models\AuditEvent;
use App\Models\JiraProjectLink;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Services\Jira\JiraFollowThrough;
use App\Services\Tasks\JiraIssueImporter;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

use function Illuminate\Support\defer;

const MOVES_API = 'api.atlassian.com/ex/jira/cloud-1/rest/api/3';

/** A team with a Jira site, a linked SHOP project and a task picked up from SHOP-12 by $user. */
function movesTeam(array $moves = [], bool $comment = false, string $purpose = JiraProjectLink::PURPOSE_WORK): array
{
    $user = User::factory()->create(['name' => 'Sam Picker']);
    $organisation = Organisation::factory()->create(['jira_cloud_id' => 'cloud-1', 'jira_site_url' => 'https://acme.atlassian.net', 'jira_site_name' => 'Acme']);
    $organisation->members()->attach($user->id, ['role' => OrganisationRole::Owner]);
    $organisation->jiraConnections()->create(['user_id' => $user->id, 'access_token' => 'at-live', 'refresh_token' => 'rt-1', 'expires_at' => now()->addHour()]);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop', 'github_repository_id' => 555]);
    $link = $project->jiraLinks()->create(['jira_project_key' => 'SHOP', 'purpose' => $purpose, 'status_moves' => $moves ?: null, 'comment_on_pull_request' => $comment]);
    $task = Task::factory()->for($project)->create([
        'project_repository_id' => $repository->id, 'created_by' => $user->id, 'title' => 'Fix VAT',
        'source' => Task::SOURCE_JIRA, 'external_id' => 'SHOP-12', 'external_url' => 'https://acme.atlassian.net/browse/SHOP-12',
        'mode' => $purpose === JiraProjectLink::PURPOSE_SUPPORT ? Task::MODE_TRIAGE : Task::MODE_CHANGE,
    ]);

    return [$user, $organisation, $project, $task, $link];
}

/** Fakes the ticket sitting in $current, with Jira's workflow offering moves to the given statuses. */
function fakeTicket(string $current = '10001', array $to = ['10002' => 'In review', '10003' => 'Done'], int $moveStatus = 204): void
{
    Http::fake([
        MOVES_API.'/issue/SHOP-12/transitions' => fn (Request $request) => $request->method() === 'GET'
            ? Http::response(['transitions' => collect($to)->map(fn ($name, $id) => ['id' => 't'.$id, 'name' => 'Go', 'to' => ['id' => (string) $id, 'name' => $name]])->values()->all()])
            : Http::response(null, $moveStatus),
        MOVES_API.'/issue/SHOP-12/comment' => Http::response(['id' => '777'], 201),
        MOVES_API.'/issue/SHOP-12*' => Http::response(['key' => 'SHOP-12', 'fields' => ['status' => ['id' => $current, 'name' => 'Whatever']]]),
    ]);
}

function movesSent(): array
{
    return Http::recorded(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/transitions'))
        ->map(fn ($pair) => $pair[0]->data())->values()->all();
}

test('owners map each stage to one of the Jira project\'s statuses, and the change is audited', function () {
    config()->set('services.atlassian.client_id', 'client');
    config()->set('services.atlassian.client_secret', 'secret');
    [$owner, , $project] = movesTeam();
    Http::fake([
        MOVES_API.'/project/search*' => Http::response(['values' => [['key' => 'SHOP', 'name' => 'Shop']], 'isLast' => true]),
        MOVES_API.'/project/SHOP/statuses' => Http::response([['name' => 'Bug', 'statuses' => [
            ['id' => '10001', 'name' => 'To do', 'statusCategory' => ['key' => 'new']],
            ['id' => '10002', 'name' => 'In review', 'statusCategory' => ['key' => 'indeterminate']],
        ]]]),
    ]);

    $this->actingAs($owner)->get(route('projects.settings', $project))
        ->assertSee('Update the Jira ticket as the task moves on')
        ->assertSee('Pull request merged')
        ->assertSee('Move to In review')
        ->assertSee('Comment on the ticket with the pull request link when one opens');

    $this->put(route('projects.jira', $project), ['links' => [$project->id => [[
        'key' => 'SHOP', 'purpose' => 'work',
        'moves' => ['picked_up' => '', 'plan_approved' => '10002', 'merged' => '10003'],
        'comment_on_pr' => '1',
    ]]]])->assertRedirect(route('projects.settings', $project).'#jira');

    $link = $project->jiraLinks()->sole();
    expect($link->statusMoves())->toBe(['plan_approved' => '10002', 'merged' => '10003'])
        ->and($link->comment_on_pull_request)->toBeTrue()
        ->and(AuditEvent::where('action', 'project.jira_links_changed')->latest('id')->first()->metadata['to'])
        ->toBe(['SHOP work plan_approved->10002 merged->10003 comment-on-pr']);

    $this->actingAs($owner)->get(route('projects.settings', $project))->assertSee('<option value="10002" selected>Move to In review</option>', false);
});

test('unknown stages and made-up status ids are refused', function () {
    [$owner, , $project] = movesTeam();

    $this->actingAs($owner)->put(route('projects.jira', $project), ['links' => [$project->id => [['key' => 'SHOP', 'moves' => ['deployed' => '10002']]]]])
        ->assertSessionHasErrors();
    $this->put(route('projects.jira', $project), ['links' => [$project->id => [['key' => 'SHOP', 'moves' => ['merged' => 'Done OR 1=1']]]]])
        ->assertSessionHasErrors();

    expect($project->jiraLinks()->sole()->statusMoves())->toBe([]);
});

test('an owner of one team cannot set status updates on another team\'s Jira project', function () {
    [, , $theirProject] = movesTeam();
    [$owner] = movesTeam();

    $this->actingAs($owner)->put(route('projects.jira', $theirProject), ['links' => [$theirProject->id => [['key' => 'SHOP', 'moves' => ['merged' => '10003']]]]]);

    expect($theirProject->jiraLinks()->sole()->statusMoves())->toBe([]);
});

test('approving a plan moves the ticket as the person who picked it up', function () {
    [$picker, $organisation, $project, $task] = movesTeam(['plan_approved' => '10002']);
    $approver = User::factory()->create();
    $organisation->members()->attach($approver->id, ['role' => OrganisationRole::Developer, 'approves_plans' => true]);
    $plan = $task->plans()->create(['version' => 1, 'body' => 'Plan']);
    $task->update(['status' => Task::STATUS_PLAN_READY]);
    Bus::fake([ImplementApprovedPlan::class, MoveJiraTicket::class]);

    $this->actingAs($approver)->post(route('projects.tasks.plans.approve', [$project, $task, $plan]));

    Bus::assertDispatched(MoveJiraTicket::class, fn (MoveJiraTicket $job) => $job->task->is($task) && $job->stage === 'plan_approved');

    fakeTicket('10001');
    app(JiraFollowThrough::class)->move($task, 'plan_approved');

    expect(movesSent())->toBe([['transition' => ['id' => 't10002']]]);
    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer at-live'));
    $event = AuditEvent::where('action', 'jira.status_moved')->sole();
    expect($event->actor_id)->toBe($picker->id)
        ->and($event->metadata)->toEqualCanonicalizing(['key' => 'SHOP-12', 'stage' => 'plan_approved', 'from' => '10001', 'to' => '10002'])
        ->and($task->messages()->where('body', 'like', '%in Jira%')->count())->toBe(0);
});

test('stages left as they are send nothing to Jira', function () {
    [, , , $task] = movesTeam(['merged' => '10003']);
    Bus::fake([MoveJiraTicket::class]);
    Http::fake();

    app(JiraFollowThrough::class)->reached($task, 'plan_approved');
    app(JiraFollowThrough::class)->move($task, 'plan_approved');

    Bus::assertNotDispatched(MoveJiraTicket::class);
    Http::assertNothingSent();
});

test('tickets not from Jira, or from a Jira project that isn\'t linked, are left alone', function () {
    [, , $project, $task] = movesTeam(['plan_approved' => '10002']);
    $manual = Task::factory()->for($project)->create(['created_by' => $task->created_by]);
    $task->update(['external_id' => 'OTHER-4']);
    Http::fake();

    app(JiraFollowThrough::class)->move($manual, 'plan_approved');
    app(JiraFollowThrough::class)->move($task, 'plan_approved');

    Http::assertNothingSent();
});

test('another team\'s settings for the same Jira project key never move this team\'s tickets', function () {
    movesTeam(['plan_approved' => '10002']);
    [, , $project, $task] = movesTeam();
    $project->jiraLinks()->delete();
    Http::fake();

    app(JiraFollowThrough::class)->move($task, 'plan_approved');

    Http::assertNothingSent();
});

test('a ticket already in the status, or further on, is not moved back', function () {
    [, , , $task] = movesTeam(['plan_approved' => '10002', 'merged' => '10003']);

    fakeTicket('10002');
    app(JiraFollowThrough::class)->move($task, 'plan_approved');
    expect(movesSent())->toBe([]);

    fakeTicket('10003');
    app(JiraFollowThrough::class)->move($task, 'plan_approved');
    expect(movesSent())->toBe([])
        ->and(AuditEvent::whereIn('action', ['jira.status_moved', 'jira.status_move_failed'])->count())->toBe(0);
});

test('when Jira\'s workflow has no way to the status, the task says so and the failure is audited', function () {
    [$picker, , , $task] = movesTeam(['plan_approved' => '10002']);
    fakeTicket('10001', ['10003' => 'Done']);

    app(JiraFollowThrough::class)->move($task, 'plan_approved');

    expect(movesSent())->toBe([])
        ->and($task->messages()->sole()->body)->toContain('I couldn\'t update SHOP-12 in Jira for "plan approved"')->toContain('no move to that status')
        ->and(AuditEvent::where('action', 'jira.status_move_failed')->sole())
        ->actor_id->toBe($picker->id)
        ->metadata->toMatchArray(['key' => 'SHOP-12', 'stage' => 'plan_approved']);
});

test('a refused move is explained without stopping the task', function () {
    [, , , $task] = movesTeam(['plan_approved' => '10002']);
    $task->update(['status' => Task::STATUS_IMPLEMENTING]);
    fakeTicket('10001', moveStatus: 403);

    app(JiraFollowThrough::class)->move($task, 'plan_approved');

    expect($task->messages()->sole()->body)->toContain('Sam Picker\'s Atlassian link isn\'t allowed to change this ticket')
        ->and($task->fresh()->status)->toBe(Task::STATUS_IMPLEMENTING);
});

test('if the person who picked it up unlinked Atlassian or left, nothing is sent and the task says why', function () {
    [$picker, $organisation, , $task] = movesTeam(['plan_approved' => '10002']);
    Http::fake();

    $organisation->jiraConnections()->delete();
    app(JiraFollowThrough::class)->move($task, 'plan_approved');
    expect($task->messages()->reorder('id', 'desc')->first()->body)->toContain('Sam Picker needs to link their Atlassian account again.');

    $organisation->jiraConnections()->create(['user_id' => $picker->id, 'access_token' => 'at-live', 'refresh_token' => 'rt-1', 'expires_at' => now()->addHour()]);
    $organisation->members()->detach($picker->id);
    app(JiraFollowThrough::class)->move($task, 'plan_approved');
    expect($task->messages()->reorder('id', 'desc')->first()->body)->toContain('no longer in this team');

    Http::assertNothingSent();
});

test('opening a pull request can move the ticket and comment with the link', function () {
    [, , , $task] = movesTeam(['pr_opened' => '10002'], comment: true);
    $task->update(['status' => Task::STATUS_PR_OPEN, 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7']);
    fakeTicket('10001');

    app(JiraFollowThrough::class)->move($task, 'pr_opened');

    expect(movesSent())->toBe([['transition' => ['id' => 't10002']]]);
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/comment')
        && str_contains(json_encode($request->data(), JSON_UNESCAPED_SLASHES), 'https://github.com/acme/shop/pull/7'));
    expect(AuditEvent::where('action', 'jira.pull_request_commented')->sole()->metadata)->toMatchArray(['key' => 'SHOP-12', 'jira_comment_id' => '777']);
});

test('merging the pull request moves the ticket', function () {
    config()->set('services.github.webhook_secret', 'whsec');
    [, , , $task] = movesTeam(['merged' => '10003']);
    $task->update(['status' => Task::STATUS_PR_OPEN, 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7']);
    Bus::fake([MoveJiraTicket::class]);
    $body = json_encode(['action' => 'closed', 'repository' => ['id' => 555], 'pull_request' => ['number' => 7, 'merged' => true, 'merged_at' => '2026-12-13T17:00:00Z']]);

    $this->call('POST', route('github.webhook'), [], [], [], $this->transformHeadersToServerVars([
        'X-GitHub-Event' => 'pull_request', 'X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, 'whsec'), 'Content-Type' => 'application/json',
    ]), $body)->assertNoContent();

    Bus::assertDispatched(MoveJiraTicket::class, fn (MoveJiraTicket $job) => $job->stage === 'merged');

    fakeTicket('10002');
    app(JiraFollowThrough::class)->move($task, 'merged');
    expect(movesSent())->toBe([['transition' => ['id' => 't10003']]]);
});

test('picking a ticket up moves it, but importing it again does not', function () {
    [$picker, $organisation, $project, $task] = movesTeam(['picked_up' => '10002']);
    $task->forceDelete();
    Bus::fake([MoveJiraTicket::class, GenerateAgentReply::class]);
    Http::fake([MOVES_API.'/issue/SHOP-12*' => Http::response(['key' => 'SHOP-12', 'fields' => [
        'summary' => 'Fix VAT', 'status' => ['id' => '10001', 'name' => 'To do', 'statusCategory' => ['key' => 'new']],
        'issuetype' => ['name' => 'Bug'], 'project' => ['key' => 'SHOP'], 'labels' => [],
    ]])]);
    $importer = app(JiraIssueImporter::class);
    $connection = $organisation->jiraConnections()->sole();

    $importer->import($project, $picker, $connection, $project->repositories()->first(), 'SHOP-12');
    $importer->import($project, $picker, $connection, $project->repositories()->first(), 'SHOP-12');
    // Jira updates wait for the end of the request or command, which this test stands in for.
    defer()->invoke();

    Bus::assertDispatchedTimes(MoveJiraTicket::class, 1);
    Bus::assertDispatched(MoveJiraTicket::class, fn (MoveJiraTicket $job) => $job->stage === 'picked_up');
});

test('support tickets can move when the reply is posted, and ignore change stages', function () {
    [, , , $task] = movesTeam(['plan_approved' => '10002', 'comment_posted' => '10003'], comment: true, purpose: JiraProjectLink::PURPOSE_SUPPORT);
    $task->update(['pull_request_url' => 'https://github.com/acme/shop/pull/7']);
    fakeTicket('10001');

    app(JiraFollowThrough::class)->move($task, 'plan_approved');
    app(JiraFollowThrough::class)->move($task, 'pr_opened');
    Http::assertNothingSent();

    app(JiraFollowThrough::class)->move($task, 'comment_posted');
    expect(movesSent())->toBe([['transition' => ['id' => 't10003']]]);
});
