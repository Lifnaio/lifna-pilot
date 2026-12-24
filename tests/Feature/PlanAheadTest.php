<?php

use App\Enums\OrganisationRole;
use App\Jobs\MoveJiraTicket;
use App\Jobs\ShareAheadPlan;
use App\Jobs\SubmitOvernightReply;
use App\Models\AiCredential;
use App\Models\AuditEvent;
use App\Models\JiraProjectLink;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\TicketSuggestion;
use App\Models\User;
use App\Services\AI\AnthropicChat;
use App\Services\Billing\Billing;
use App\Services\Reports\Dashboard;
use App\Services\Tasks\AgentReplier;
use App\Services\Tasks\JiraPickup;
use App\Services\Tasks\OvernightPlanner;
use App\Services\Tasks\PlanAhead;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

/** A team with a Jira site, a Claude key and a SHOP project that plans ahead as Pat. */
function aheadTeam(array $link = [], OrganisationRole $role = OrganisationRole::Owner): array
{
    $user = User::factory()->create(['name' => 'Pat Planner']);
    $organisation = Organisation::factory()->create(['jira_cloud_id' => 'cloud-1', 'jira_site_url' => 'https://acme.atlassian.net', 'jira_site_name' => 'Acme']);
    $organisation->members()->attach($user->id, ['role' => $role]);
    $organisation->jiraConnections()->create(['user_id' => $user->id, 'access_token' => 'at-live', 'refresh_token' => 'rt-1', 'expires_at' => now()->addHour()]);
    $organisation->aiCredentials()->create(['provider' => AiCredential::ANTHROPIC, 'api_key' => 'sk-ant-test', 'key_hint' => 'test']);
    $project = Project::factory()->for($organisation)->create();
    changeWorkflow(ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']), $user, ['tickets' => ['updates' => 'automatic']]);
    $link = $project->jiraLinks()->create(['jira_project_key' => 'SHOP', 'purpose' => JiraProjectLink::PURPOSE_WORK, 'plan_ahead_by' => $user->id, ...$link]);

    return [$user, $organisation, $project, $link];
}

function aheadIssue(string $key, string $summary = 'Fix VAT rounding at checkout'): array
{
    return ['key' => $key, 'fields' => [
        'summary' => $summary,
        'status' => ['name' => 'To Do', 'statusCategory' => ['key' => 'new']],
        'issuetype' => ['name' => 'Story'],
        'project' => ['key' => 'SHOP'],
        'labels' => [],
        'updated' => '2026-12-12T10:00:00.000+0000',
    ]];
}

/** @param  list<string>  $keys */
function fakeAheadJira(array $keys = ['SHOP-12', 'SHOP-13']): void
{
    $fakes = [
        'auth.atlassian.com/*' => Http::response(['access_token' => 'at-new', 'refresh_token' => 'rt-new', 'expires_in' => 3600]),
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/search/jql' => Http::response(['issues' => array_map(fn ($key) => aheadIssue($key), $keys), 'isLast' => true]),
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/*/comment' => Http::response(['id' => '901'], 201),
    ];

    foreach ($keys as $key) {
        $fakes["api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/{$key}?*"] = Http::response(aheadIssue($key));
    }

    $fakes['api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/*'] = Http::response(null, 204);
    $fakes['api.atlassian.com/ex/jira/cloud-1/rest/api/3/project/*'] = Http::response([]);
    Http::fake($fakes);
}

/** Collects the waiting task's overnight reply as if the batch had finished with this text. */
function finishAheadReply(Task $task, string $text): TaskMessage
{
    $reply = $task->messages()->where('status', TaskMessage::STATUS_QUEUED)->sole();
    $reply->update(['batch_id' => 'msgbatch_9']);
    $batch = new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msgbatch_9', 'type' => 'message_batch', 'processing_status' => 'ended',
        'request_counts' => ['processing' => 0, 'succeeded' => 1, 'errored' => 0, 'canceled' => 0, 'expired' => 0],
        'created_at' => '2026-12-14T01:00:00Z', 'expires_at' => '2026-12-15T01:00:00Z', 'ended_at' => '2026-12-14T02:00:00Z',
        'archived_at' => null, 'cancel_initiated_at' => null, 'results_url' => 'https://api.anthropic.com/v1/messages/batches/msgbatch_9/results',
    ]));
    $results = new Response(200, ['Content-Type' => 'application/x-jsonl'], json_encode(['custom_id' => "reply-{$reply->id}", 'result' => ['type' => 'succeeded', 'message' => [
        'id' => 'msg_b', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
        'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn', 'stop_sequence' => null,
        'usage' => ['input_tokens' => 1000, 'output_tokens' => 100, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
    ]]])."\n");
    app()->instance(AnthropicChat::class, new AnthropicChat(new Client(['handler' => HandlerStack::create(new MockHandler([$batch, $results]))])));

    expect(app(OvernightPlanner::class)->poll())->toBe(1);

    return $reply->fresh();
}

beforeEach(function () {
    Http::preventStrayRequests();
    config()->set('services.github', ['app_id' => null]);
    config()->set('services.atlassian', [
        'client_id' => 'atl-client', 'client_secret' => 'atl-secret',
        'auth_url' => 'https://auth.atlassian.com', 'api_url' => 'https://api.atlassian.com',
    ]);
});

test('owners turn on planning ahead for a Jira project, with a nightly cap, and it is audited', function () {
    [$owner, , $project] = aheadTeam(['plan_ahead_by' => null]);
    Http::fake(['*' => Http::response([], 500)]);

    $this->actingAs($owner)->put(route('projects.jira', $project), ['links' => [$project->id => [
        ['key' => 'SHOP', 'purpose' => 'work', 'plan_ahead' => '1', 'plan_ahead_per_night' => '25', 'plan_ahead_comment' => '1'],
        ['key' => 'HELP', 'purpose' => 'support', 'plan_ahead' => '1'],
    ]]])->assertRedirect(route('projects.settings', $project).'#jira');

    $shop = JiraProjectLink::where('jira_project_key', 'SHOP')->sole();
    expect($shop->plan_ahead_by)->toBe($owner->id)
        ->and($shop->planAheadPerNight())->toBe(25)
        ->and($shop->plan_ahead_comment)->toBeTrue()
        // Triage projects draft replies, not plans, so they never plan ahead.
        ->and(JiraProjectLink::where('jira_project_key', 'HELP')->sole()->plan_ahead_by)->toBeNull();

    $event = AuditEvent::where('action', 'project.jira_links_changed')->latest('id')->first();
    expect($event->metadata['to'])->toContain('SHOP work plan-ahead:25 plan-ahead-comment');

    $this->get(route('projects.settings', $project))->assertSee('To Do tickets nobody has picked up')->assertSee('from 1 AM UK time')->assertSee('Runs as Pat Planner.');

    $this->put(route('projects.jira', $project), ['links' => [$project->id => [['key' => 'SHOP', 'plan_ahead' => '1', 'plan_ahead_per_night' => '500']]]])
        ->assertSessionHasErrors('links.*.*.plan_ahead_per_night');
});

test('each night To Do tickets are planned overnight once, up to the cap, and wait for someone to pick them up', function () {
    Bus::fake([SubmitOvernightReply::class, MoveJiraTicket::class]);
    [$pat, , $project] = aheadTeam(['plan_ahead_per_night' => 1, 'status_moves' => ['picked_up' => '10002']]);
    fakeAheadJira();

    $this->artisan('pilot:plan-ahead')->expectsOutput('1 Jira tickets sent for planning.')->assertSuccessful();

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql') && $r['jql'] === 'statusCategory = "To Do" AND project = "SHOP" ORDER BY updated DESC');
    $task = Task::sole();
    expect($task->external_id)->toBe('SHOP-12')
        ->and($task->isWaitingForPickup())->toBeTrue()
        ->and($task->statusLabel())->toBe('Planned ahead')
        ->and($task->messages()->sole()->status)->toBe(TaskMessage::STATUS_QUEUED)
        ->and(AuditEvent::where('action', 'jira.ticket_planned_ahead')->count())->toBe(1);
    Bus::assertDispatched(SubmitOvernightReply::class);
    // Nobody picked it up, so the ticket stays where it is in Jira.
    Bus::assertNotDispatched(MoveJiraTicket::class);
    expect(TicketSuggestion::count())->toBe(0);

    // The next night plans the next ticket and never plans SHOP-12 again.
    app(PlanAhead::class)->run();
    app(PlanAhead::class)->run();
    expect(Task::pluck('external_id')->sort()->values()->all())->toBe(['SHOP-12', 'SHOP-13']);
});

test('a ticket whose task was deleted is never planned again', function () {
    Bus::fake([SubmitOvernightReply::class]);
    aheadTeam();
    fakeAheadJira(['SHOP-12']);

    app(PlanAhead::class)->run();
    Task::sole()->delete();

    expect(app(PlanAhead::class)->run())->toBe(0)->and(Task::withTrashed()->count())->toBe(1);
});

test('planning ahead pauses when the person who turned it on leaves, or there is no Claude key', function () {
    [$pat, $organisation, $project, $link] = aheadTeam();
    fakeAheadJira();
    $organisation->aiCredentials()->delete();

    expect(app(PlanAhead::class)->blocker($link->fresh()))->toBe('Add a Claude API key under AI providers.');

    $organisation->aiCredentials()->create(['provider' => AiCredential::ANTHROPIC, 'api_key' => 'sk-ant-test', 'key_hint' => 'test']);
    $organisation->members()->detach($pat->id);

    expect(app(PlanAhead::class)->run())->toBe(0)
        ->and(app(PlanAhead::class)->blocker($link->fresh()))->toContain('can no longer start tasks');
    Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql'));
});

test('only waiting tasks are told they are being planned ahead and may flag design work', function () {
    Bus::fake([SubmitOvernightReply::class]);
    aheadTeam();
    fakeAheadJira(['SHOP-12']);
    app(PlanAhead::class)->run();
    $reply = TaskMessage::sole();

    $system = app(AgentReplier::class)->prepare($reply)['system'][0]['text'];
    expect($system)->toContain('Nobody has picked this ticket up yet')->toContain('<needs_design>');

    $reply->task->update(['picked_up_at' => now()]);
    expect(app(AgentReplier::class)->prepare($reply)['system'][0]['text'])->not->toContain('<needs_design>');
});

test('a ticket Claude says needs design is flagged in Pilot and labelled in Jira as the person who turned it on', function () {
    Bus::fake([SubmitOvernightReply::class, ShareAheadPlan::class]);
    [$pat, , $project] = aheadTeam();
    fakeAheadJira(['SHOP-12']);
    app(PlanAhead::class)->run();
    $task = Task::sole();

    $reply = finishAheadReply($task, "This adds a new checkout page.\n\n<needs_design>Nobody has designed the new delivery options page yet.</needs_design>");

    $task->refresh();
    expect($task->needs_design)->toBe('Nobody has designed the new delivery options page yet.')
        ->and($task->statusLabel())->toBe('Needs design')
        ->and($task->plans()->count())->toBe(0)
        ->and($reply->body)->toContain('**Needs design.** Nobody has designed')->not->toContain('<needs_design>');
    Bus::assertDispatched(ShareAheadPlan::class);

    app(PlanAhead::class)->share($task, $reply);

    Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/issue/SHOP-12')
        && $r['update'] === ['labels' => [['add' => 'needs-design']]] && $r->hasHeader('Authorization', 'Bearer at-live'));
    // Comments are off for this project.
    Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/comment'));
    expect(AuditEvent::where('action', 'jira.ticket_needs_design')->sole()->actor_id)->toBe($pat->id);
});

test('a draft plan is posted to the ticket only when the project asked, marked as not yet approved', function () {
    Bus::fake([SubmitOvernightReply::class, ShareAheadPlan::class]);
    [, , , $link] = aheadTeam();
    fakeAheadJira(['SHOP-12']);
    app(PlanAhead::class)->run();
    $task = Task::sole();

    $reply = finishAheadReply($task, "I read the basket code.\n\n<plan>\nRound VAT per line in BasketTotals.\n</plan>");
    expect($task->fresh()->status)->toBe(Task::STATUS_PLAN_READY);
    // Nothing to send: no design label, and comments are off.
    Bus::assertNotDispatched(ShareAheadPlan::class);

    $link->update(['plan_ahead_comment' => true]);
    app(PlanAhead::class)->share($task, $reply);

    $comment = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/issue/SHOP-12/comment'))->sole()[0];
    expect(json_encode($comment['body']))->toContain('Nobody has approved it yet')->toContain('Round VAT per line in BasketTotals.')
        ->and(AuditEvent::where('action', 'jira.plan_ahead_commented')->count())->toBe(1);
    Http::assertNotSent(fn (Request $r) => $r->method() === 'PUT');
});

test('picking up a planned ticket hands its plan to that person, and only then counts towards Starter and suggests moving the ticket', function () {
    Bus::fake([SubmitOvernightReply::class, MoveJiraTicket::class]);
    config(['pilot.billing.enabled' => true, 'pilot.billing.starter' => [...config('pilot.billing.starter'), 'tasks_per_month' => 25]]);
    [$pat, $organisation, $project] = aheadTeam(['status_moves' => ['picked_up' => '10002']]);
    $sam = User::factory()->create(['name' => 'Sam Developer']);
    $organisation->members()->attach($sam->id, ['role' => OrganisationRole::Developer]);
    $organisation->jiraConnections()->create(['user_id' => $sam->id, 'access_token' => 'at-sam', 'refresh_token' => 'rt-2', 'expires_at' => now()->addHour()]);
    fakeAheadJira(['SHOP-12']);
    app(PlanAhead::class)->run();
    $task = Task::sole();
    finishAheadReply($task, "<plan>\nRound VAT per line.\n</plan>");
    $plan = $task->plans()->sole();

    expect(app(Billing::class)->tasksThisMonth($organisation))->toBe(0);

    // Before anyone picks it up, nobody can approve the plan or chat.
    $this->actingAs($pat)->post(route('projects.tasks.plans.approve', [$project, $task, $plan]))->assertSessionHas('error', 'Pick up this ticket first.');
    $this->actingAs($sam)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'hi'])->assertSessionHas('composer_error', 'Pick up this ticket first.');
    $this->post(route('projects.tasks.reply-now', [$project, $task]))->assertSessionHas('error', 'Pick up this ticket first.');
    $this->get(route('projects.tasks.show', [$project, $task]))->assertSee('Planned ahead overnight')->assertSee('Nobody yet')->assertDontSee('Message Pilot');

    $this->post(route('projects.jira.store', $project), ['repository_id' => $task->project_repository_id, 'key' => 'SHOP-12'])
        ->assertRedirect(route('projects.tasks.show', [$project, $task]));

    $task->refresh();
    expect($task->isWaitingForPickup())->toBeFalse()
        ->and($task->created_by)->toBe($sam->id)
        ->and(Task::count())->toBe(1)
        ->and($task->plans()->sole()->status)->toBe(TaskPlan::STATUS_PROPOSED)
        ->and($task->statusLabel())->toBe('Plan ready for review')
        ->and(app(Billing::class)->tasksThisMonth($organisation))->toBe(1)
        ->and(AuditEvent::where('action', 'task.picked_up')->sole()->actor_id)->toBe($sam->id);
    Bus::assertNotDispatched(MoveJiraTicket::class);
    expect($task->ticketSuggestions()->sole()->stage)->toBe(JiraProjectLink::STAGE_PICKED_UP);

    $this->get(route('projects.tasks.show', [$project, $task]))->assertSee('Sam Developer')->assertSee('Message Pilot');
});

test('automatic pickup hands a planned ticket to the person who turned pickup on', function () {
    Bus::fake([SubmitOvernightReply::class, MoveJiraTicket::class]);
    [$pat, , $project, $link] = aheadTeam();
    fakeAheadJira(['SHOP-12']);
    app(PlanAhead::class)->run();

    $link->update(['pickup_by' => $pat->id, 'pickup_trigger' => 'status', 'pickup_status_ids' => ['10002']]);
    app(JiraPickup::class)->run();

    expect(Task::sole()->isWaitingForPickup())->toBeFalse()
        ->and(AuditEvent::where('action', 'jira.ticket_picked_up')->count())->toBe(1);
});

test('waiting tasks stay out of the sidebar and the approval queue, and the Tickets tab offers to pick them up', function () {
    Bus::fake([SubmitOvernightReply::class]);
    [$pat, $organisation, $project] = aheadTeam();
    fakeAheadJira(['SHOP-12']);
    app(PlanAhead::class)->run();
    $task = Task::sole();
    finishAheadReply($task, "<plan>\nRound VAT per line.\n</plan>");

    $dashboard = app(Dashboard::class)->for($organisation, $pat);
    expect($dashboard['waiting'])->toBeEmpty()->and($dashboard['working'])->toBeEmpty()->and($dashboard['withOthers'])->toBeEmpty();

    $this->actingAs($pat)->get(route('projects.tickets', [$project, 'source' => 'jira']))
        ->assertSee('Plan ready')->assertSee('data-planned-ahead', false)->assertSee('Pick up');
    $this->get(route('dashboard'))
        ->assertDontSee('title="'.e($task->title).' · ', false);
});

test('another team can neither see nor pick up a planned ticket', function () {
    Bus::fake([SubmitOvernightReply::class]);
    [, , $project] = aheadTeam();
    fakeAheadJira(['SHOP-12']);
    app(PlanAhead::class)->run();
    $task = Task::sole();

    $outsider = User::factory()->create();
    $other = Organisation::factory()->create(['jira_cloud_id' => 'cloud-1']);
    $other->members()->attach($outsider->id, ['role' => OrganisationRole::Owner]);

    $this->actingAs($outsider)->get(route('projects.tasks.show', [$project, $task]))->assertNotFound();
    $this->post(route('projects.jira.store', $project), ['repository_id' => $task->project_repository_id, 'key' => 'SHOP-12'])->assertNotFound();
    expect($task->fresh()->isWaitingForPickup())->toBeTrue();
});

test('the nightly run is scheduled for 1 AM UK time', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains($event->command, 'pilot:plan-ahead'));

    expect($event->expression)->toBe('0 1 * * *')->and($event->timezone)->toBe('Europe/London');
});
