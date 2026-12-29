<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\JiraAccountMatch;
use App\Models\JiraDelivery;
use App\Models\JiraProjectLink;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\TicketSuggestion;
use App\Models\User;
use App\Services\Accounts\AccountEraser;
use App\Services\Jira\JiraClient;
use App\Services\Jira\JiraConnectionService;
use App\Services\Jira\JiraFollowThrough;
use App\Services\Jira\JiraPeople;
use App\Services\Jira\JiraTicketStatus;
use App\Services\OrganisationService;
use App\Services\Tasks\PullRequestSync;
use App\Services\Tasks\TaskTesting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/** A green pull request ready to hand to Priya, on the default workflow, which only suggests ticket updates, with test step comments off. */
function handoverTask(array $link = [], ?string $steps = '1. Open the basket.'): array
{
    Notification::fake();
    test()->mock(PullRequestSync::class)->shouldIgnoreMissing();
    $owner = User::factory()->create(['name' => 'Sam Picker']);
    $tester = User::factory()->create(['name' => 'Priya Tester', 'email' => 'priya@acme.test']);
    $organisation = Organisation::factory()->create(['jira_cloud_id' => 'cloud-1', 'jira_site_url' => 'https://acme.atlassian.net', 'jira_site_name' => 'Acme']);
    $organisation->members()->attach($owner->id, ['role' => OrganisationRole::Owner, 'approves_plans' => true]);
    $organisation->members()->attach($tester->id, ['role' => OrganisationRole::Developer, 'approves_plans' => true]);
    $organisation->jiraConnections()->create(['user_id' => $owner->id, 'access_token' => 'at-owner', 'refresh_token' => 'rt-1', 'expires_at' => now()->addHour()]);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop', 'github_repository_id' => 555]);
    $project->jiraLinks()->create(['jira_project_key' => 'SHOP', ...$link]);
    $task = Task::factory()->for($project)->create([
        'project_repository_id' => $repository->id, 'created_by' => $owner->id, 'title' => 'Fix VAT',
        'source' => Task::SOURCE_JIRA, 'external_id' => 'SHOP-12', 'external_url' => 'https://acme.atlassian.net/browse/SHOP-12',
        'status' => Task::STATUS_PR_OPEN, 'branch' => 'pilot/task-vat', 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7',
        'checks_state' => Task::CHECKS_PASSING, 'checks_sha' => str_repeat('a', 40),
    ]);
    $reply = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => 'Here is the plan.']);
    $task->plans()->create(['task_message_id' => $reply->id, 'version' => 1, 'body' => 'Change the VAT rate.', 'test_steps' => $steps, 'status' => TaskPlan::STATUS_APPROVED, 'decided_by' => $owner->id, 'decided_at' => now()]);

    return [$owner, $tester, $project, $task, $organisation];
}

function jiraPerson(string $id, string $name, ?string $email = null, string $type = 'atlassian'): array
{
    return ['accountId' => $id, 'displayName' => $name, 'accountType' => $type, 'active' => true, ...($email ? ['emailAddress' => $email] : [])];
}

/**
 * @param  list<array<string, mixed>>  $people  assignees on the Jira project's tickets
 * @param  ?string  $own  the account id behind the tester's own link
 */
function handoverJira(array $people = [], ?string $own = null, int|Closure $comment = 201, int|Closure $assign = 204, ?array $holder = null): void
{
    $issue = 'api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/SHOP-12';
    Http::fake([
        "{$issue}/comment" => is_int($comment) ? Http::response(['id' => '901'], $comment) : $comment,
        "{$issue}/assignee" => is_int($assign) ? Http::response(null, $assign) : $assign,
        "{$issue}/transitions" => fn (Request $request) => $request->method() === 'GET'
            ? Http::response(['transitions' => [['id' => '31', 'to' => ['id' => '10003', 'name' => 'UAT']]]]) : Http::response(null, 204),
        "{$issue}*" => Http::response(['fields' => ['status' => ['id' => '10001', 'name' => 'In progress'], 'assignee' => $holder]]),
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/search/jql' => fn (Request $request) => Http::response(['issues' => match (true) {
            str_contains($request['jql'], 'assignee = currentUser()') => [],
            str_contains($request['jql'], 'reporter = currentUser()') => $own ? [['fields' => ['reporter' => jiraPerson($own, 'Someone')]]] : [],
            default => array_map(fn (array $person, int $i) => ['key' => 'SHOP-'.(40 + $i), 'fields' => ['assignee' => $person, 'reporter' => null, 'updated' => '2026-12-18T09:00:00.000+0000']], $people, array_keys($people)),
        }]),
        '*' => Http::response([], 404),
    ]);
}

function askToTest(User $by, Project $project, Task $task, User $tester, array $boxes = ['post_notes' => '1', 'assign_ticket' => '1'])
{
    return test()->actingAs($by)->post(route('projects.tasks.testing.store', [$project, $task]), ['tester_id' => $tester->id, 'email' => '0', ...$boxes]);
}

/** What was written to the ticket, in the order it was sent. @return list<string> */
function ticketWrites(): array
{
    return Http::recorded(fn (Request $request) => str_contains($request->url(), '/issue/SHOP-12/') && $request->method() !== 'GET')
        ->map(fn ($pair) => match (true) {
            str_ends_with($pair[0]->url(), '/comment') => 'notes: '.app(JiraClient::class)->adfToText($pair[0]->data()['body']),
            str_ends_with($pair[0]->url(), '/assignee') => 'assign: '.$pair[0]['accountId'],
            default => 'move',
        })->values()->all();
}

test('asking someone to test posts the testing notes to the ticket and then assigns it to them', function () {
    [$owner, $tester, $project, $task] = handoverTask();
    handoverJira([jiraPerson('acc-other', 'Lee Other', 'lee@acme.test'), jiraPerson('acc-priya', 'P. Tester', 'PRIYA@acme.test')]);

    // The refreshed conversation offers the same boxes as the full page.
    foreach (['projects.tasks.show', 'projects.tasks.messages'] as $page) {
        $html = $this->actingAs($owner)->get(route($page, [$project, $task]))->assertOk()->getContent();
        foreach (['testing-notes', 'testing-assign'] as $id) {
            preg_match('/<input[^>]*id="'.$id.'"[^>]*>/s', $html, $box);
            expect($box[0] ?? '')->toContain('checked');
        }
    }

    askToTest($owner, $project, $task, $tester)
        ->assertSessionHas('status', "Priya Tester has been asked to test it. They'll see it under Needs you. The testing notes are on SHOP-12, and it's assigned to them in Jira.");

    expect(ticketWrites())->toBe(["notes: Ready for testing. Steps to check this change:\n\n- Open the basket.", 'assign: acc-priya'])
        ->and($task->fresh()->tester_id)->toBe($tester->id)
        ->and($task->fresh()->ticket_assignee)->toBe('Priya Tester')->and($task->fresh()->ticket_assignee_user_id)->toBe($tester->id)
        ->and(AuditEvent::where('action', 'jira.assign_requested')->sole()->actor_id)->toBe($owner->id)
        ->and(AuditEvent::where('action', 'jira.assigned')->sole()->metadata)->toMatchArray(['key' => 'SHOP-12', 'tester_id' => $tester->id]);
});

test('with Move to UAT as well, the ticket is moved, given its notes and assigned, once each', function () {
    [$owner, $tester, $project, $task] = handoverTask(['comment_test_steps' => true, 'status_moves' => ['uat' => '10003']]);
    handoverJira([jiraPerson('acc-priya', 'Priya Tester', 'priya@acme.test')]);

    askToTest($owner, $project, $task, $tester, ['post_notes' => '1', 'assign_ticket' => '1', 'move_to_uat' => '1']);

    expect(array_map(fn (string $write) => strtok($write, ':'), ticketWrites()))->toBe(['move', 'notes', 'assign']);
});

test('notes that Reviewed already posted are not offered or posted again, and the ticket is still assigned', function () {
    [$owner, $tester, $project, $task] = handoverTask();
    handoverJira([jiraPerson('acc-priya', 'Priya Tester', 'priya@acme.test')]);
    app(JiraFollowThrough::class)->postTestSteps($task, $owner);
    $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))->assertDontSee('id="testing-notes"', false)->assertSee('id="testing-assign"', false);

    // The page was open since before the review, so its box is still ticked.
    askToTest($owner, $project, $task, $tester)->assertSessionHas('status', fn (string $status) => str_ends_with($status, 'SHOP-12 is assigned to them in Jira.'));

    expect(array_map(fn (string $write) => strtok($write, ':'), ticketWrites()))->toBe(['notes', 'assign']);
});

test('unticked boxes leave the ticket alone', function () {
    [$owner, $tester, $project, $task] = handoverTask();
    handoverJira();

    askToTest($owner, $project, $task, $tester, [])->assertSessionHas('status');

    expect(ticketWrites())->toBe([])->and($task->fresh()->tester_id)->toBe($tester->id);
});

test('the tester\'s own Atlassian link decides who they are in Jira', function () {
    [$owner, $tester, $project, $task, $organisation] = handoverTask();
    $organisation->jiraConnections()->create(['user_id' => $tester->id, 'access_token' => 'at-priya', 'refresh_token' => 'rt-2', 'expires_at' => now()->addHour()]);
    handoverJira([jiraPerson('acc-namesake', 'Priya Tester')], own: 'acc-own');

    askToTest($owner, $project, $task, $tester);

    expect(ticketWrites()[1])->toBe('assign: acc-own');
    // Only the question of who they are runs as the tester; the ticket is changed as the person who picked it up.
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/assignee') && $request->hasHeader('Authorization', 'Bearer at-owner'));
});

test('nobody is assigned by name, or by an email that is not certain', function (array $people, bool $verified = true) {
    [$owner, $tester, $project, $task] = handoverTask();
    $tester->forceFill(['email_verified_at' => $verified ? now() : null])->save();
    handoverJira($people);

    askToTest($owner, $project, $task, $tester);

    expect(ticketWrites())->toHaveCount(1)->and(ticketWrites()[0])->toStartWith('notes')
        ->and($task->fresh()->tester_id)->toBe($tester->id)
        ->and($task->messages()->reorder('id', 'desc')->value('body'))->toContain("don't go by name");
})->with([
    'only the name matches' => [[jiraPerson('acc-priya', 'Priya Tester')]],
    'the name with someone else\'s email' => [[jiraPerson('acc-1', 'Priya Tester', 'other@acme.test')]],
    'two accounts with the email' => [[jiraPerson('acc-1', 'Priya Tester', 'priya@acme.test'), jiraPerson('acc-2', 'Priya T', 'priya@acme.test')]],
    'an app with the email' => [[jiraPerson('acc-1', 'Priya Tester', 'priya@acme.test', 'app')]],
    'an email never confirmed in Pilot' => [[jiraPerson('acc-1', 'Priya Tester', 'priya@acme.test')], false],
]);

test('a ticket the tester already holds in Jira is left as it is, with no failure reported', function (?string $email) {
    [$owner, $tester, $project, $task] = handoverTask(['comment_test_steps' => true]);
    handoverJira([jiraPerson('acc-priya', 'Priya Tester')], holder: jiraPerson('acc-priya', $email ? 'P. T.' : 'Priya Tester', $email));

    askToTest($owner, $project, $task, $tester)->assertSessionHas('status', fn (string $status) => str_contains($status, "it's assigned to them in Jira"));

    expect(ticketWrites())->toHaveCount(1)->and(ticketWrites()[0])->toStartWith('notes')
        ->and(AuditEvent::where('action', 'jira.assign_failed')->exists())->toBeFalse()
        ->and($task->messages()->where('body', 'like', "%couldn't assign%")->exists())->toBeFalse()
        ->and($task->fresh()->ticket_assignee_user_id)->toBe($tester->id)
        ->and(app(JiraFollowThrough::class)->lastUpdate($task->fresh()))->toMatchArray(['state' => 'done', 'text' => 'The ticket was already assigned to Priya Tester.']);
})->with(['by name' => [null], 'by email' => ['PRIYA@acme.test']]);

test('a ticket held by someone else, or by a name two teammates share, still reports the failure', function (string $holder) {
    [$owner, $tester, $project, $task, $organisation] = handoverTask();
    $organisation->members()->attach(User::factory()->create(['name' => 'Lee Twin']), ['role' => OrganisationRole::Developer]);
    $organisation->members()->attach(User::factory()->create(['name' => 'Lee Twin']), ['role' => OrganisationRole::Developer]);
    $tester->update(['name' => $holder === 'Lee Twin' ? 'Lee Twin' : 'Priya Tester']);
    handoverJira(holder: jiraPerson('acc-1', $holder));

    askToTest($owner, $project, $task, $tester);

    expect(AuditEvent::where('action', 'jira.assign_failed')->count())->toBe(1)
        ->and($task->fresh()->ticket_assignee_user_id)->toBeNull();
})->with(['Lee Other', 'Lee Twin']);

test('an earlier failure stops showing once Jira has the ticket with the tester', function () {
    [$owner, $tester, $project, $task] = handoverTask(['comment_test_steps' => true]);
    handoverJira();
    askToTest($owner, $project, $task, $tester);
    expect(app(JiraFollowThrough::class)->lastUpdate($task->fresh())['state'])->toBe('failed');

    $task->fresh()->forceFill(['ticket_assignee' => 'Priya Tester', 'ticket_assignee_user_id' => $tester->id])->saveQuietly();

    expect(app(JiraFollowThrough::class)->lastUpdate($task->fresh()))->toMatchArray(['state' => 'done', 'text' => 'The ticket is assigned to Priya Tester.']);
});

test('a failed assignment can be retried without posting the notes again', function () {
    [$owner, $tester, $project, $task] = handoverTask();
    $answer = 403;
    handoverJira([jiraPerson('acc-priya', 'Priya Tester', 'priya@acme.test')], assign: function () use (&$answer) {
        return Http::response(null, $answer);
    });
    askToTest($owner, $project, $task, $tester);
    $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))->assertSee('data-ticket-unassigned', false)->assertSee('Retry assigning in Jira')->assertDontSee('data-notes-unsent', false);

    $answer = 204;
    $retry = fn () => $this->post(route('projects.tasks.jira.assign', [$project, $task]), ['tester_id' => $tester->id]);
    $retry()->assertSessionHas('status', 'SHOP-12 is now assigned to Priya Tester in Jira.');
    $retry()->assertSessionHas('error');

    expect(array_map(fn (string $write) => strtok($write, ':'), ticketWrites()))->toBe(['notes', 'assign', 'assign'])
        ->and($task->fresh()->ticket_assignee_user_id)->toBe($tester->id);
    $this->get(route('projects.tasks.show', [$project, $task]))->assertDontSee('data-ticket-unassigned', false);
});

test('a retry from an old page never overrides a newer tester', function () {
    [$owner, $tester, $project, $task, $organisation] = handoverTask();
    handoverJira([jiraPerson('acc-priya', 'Priya Tester', 'priya@acme.test')], assign: 403);
    askToTest($owner, $project, $task, $tester);
    $newer = User::factory()->create(['name' => 'Noor Newer']);
    $organisation->members()->attach($newer->id, ['role' => OrganisationRole::Developer, 'approves_plans' => true]);
    $task->fresh()->update(['tester_id' => $newer->id]);

    $this->actingAs($owner)->post(route('projects.tasks.jira.assign', [$project, $task]), ['tester_id' => $tester->id])->assertSessionHas('error', fn (string $error) => str_contains($error, 'nothing changed in Jira'));

    expect(ticketWrites())->toHaveCount(2);
});

test('an attempt overtaken while it looks the tester up does not write', function () {
    [$owner, $tester, $project, $task] = handoverTask();
    handoverJira([jiraPerson('acc-priya', 'Priya Tester', 'priya@acme.test')]);
    // The tester records a result, or someone else takes over, between the request and the write.
    $this->mock(JiraPeople::class)->shouldReceive('accountId')->andReturnUsing(function () use ($task) {
        Task::whereKey($task->id)->update(['tester_id' => null]);

        return 'acc-priya';
    });

    askToTest($owner, $project, $task, $tester);

    expect(array_filter(ticketWrites(), fn (string $write) => str_starts_with($write, 'assign')))->toBe([])
        ->and($task->fresh()->ticket_assignee_user_id)->toBeNull();
});

test('when Jira never answers an assignment, the next one waits until it can no longer land', function () {
    Sleep::fake(syncWithCarbon: true);
    [$owner, $tester, $project, $task] = handoverTask();
    $down = true;
    handoverJira([jiraPerson('acc-priya', 'Priya Tester', 'priya@acme.test')], assign: function () use (&$down) {
        return $down ? throw new ConnectionException('timed out') : Http::response(null, 204);
    });
    askToTest($owner, $project, $task, $tester);
    $down = false;
    $retry = fn () => $this->actingAs($owner)->post(route('projects.tasks.jira.assign', [$project, $task]), ['tester_id' => $tester->id]);

    $retry()->assertSessionHas('error');
    expect($task->fresh()->ticket_assignee_user_id)->toBeNull()
        ->and($task->messages()->reorder('id', 'desc')->value('body'))->toContain("Another attempt hasn't finished");

    $this->travel(46)->seconds();
    $retry()->assertSessionHas('status');
    expect($task->fresh()->ticket_assignee_user_id)->toBe($tester->id);
});

test('two people asking at once choose one tester', function () {
    [$owner, $tester, , $task] = handoverTask();
    $stale = $task->fresh();
    app(TaskTesting::class)->request($task, $owner, $tester, email: false);

    expect(fn () => app(TaskTesting::class)->request($stale, $owner, $owner, email: false))->toThrow(InvalidArgumentException::class, 'just been asked')
        ->and($task->fresh()->tester_id)->toBe($tester->id)->and($task->testRuns()->count())->toBe(1);
});

test('only plan approvers of the team can retry the assignment', function () {
    [$owner, $tester, $project, $task, $organisation] = handoverTask();
    handoverJira([jiraPerson('acc-priya', 'Priya Tester', 'priya@acme.test')], assign: 403);
    askToTest($owner, $project, $task, $tester);
    $developer = User::factory()->create();
    $organisation->members()->attach($developer->id, ['role' => OrganisationRole::Developer]);
    $outsider = User::factory()->create();
    Organisation::factory()->create()->members()->attach($outsider->id, ['role' => OrganisationRole::Owner]);

    $this->actingAs($developer)->get(route('projects.tasks.show', [$project, $task]))->assertDontSee('data-ticket-unassigned', false);
    $this->post(route('projects.tasks.jira.assign', [$project, $task]), ['tester_id' => $tester->id])->assertForbidden();
    expect($this->actingAs($outsider)->post(route('projects.tasks.jira.assign', [$project, $task]), ['tester_id' => $tester->id])->status())->toBeIn([403, 404])
        ->and(ticketWrites())->toHaveCount(2);
});

test('someone with no Jira account that can be found is still the tester, and the conversation says the ticket was not assigned', function () {
    [$owner, $tester, $project, $task] = handoverTask();
    handoverJira([jiraPerson('acc-other', 'Lee Other')]);

    askToTest($owner, $project, $task, $tester)
        ->assertSessionHas('status', fn (string $status) => str_contains($status, 'The testing notes are on SHOP-12.') && str_contains($status, "couldn't be assigned"));

    expect($task->fresh()->tester_id)->toBe($tester->id)
        ->and($task->messages()->reorder('id', 'desc')->value('body'))->toContain("couldn't assign SHOP-12 to Priya Tester in Jira")->toContain('link their Atlassian account')
        ->and(AuditEvent::where('action', 'jira.assign_failed')->count())->toBe(1)
        ->and(app(JiraFollowThrough::class)->lastUpdate($task->fresh())['state'] ?? null)->toBe('off');
});

test('a refused assignment says whether it is the tester or the person Pilot works as', function (int $status, string $reason) {
    [$owner, $tester, $project, $task] = handoverTask(['comment_test_steps' => true]);
    handoverJira([jiraPerson('acc-priya', 'Priya Tester', 'priya@acme.test')], assign: $status);

    askToTest($owner, $project, $task, $tester);

    expect($task->messages()->reorder('id', 'desc')->value('body'))->toContain($reason)
        ->and($task->fresh()->ticket_assignee_user_id)->toBeNull()
        ->and(app(JiraFollowThrough::class)->lastUpdate($task->fresh())['text'])->toContain("Couldn't assign the ticket to Priya Tester.");
})->with([
    'the tester can\'t be assigned' => [400, "Jira doesn't let Priya Tester be assigned tickets"],
    'no permission to assign' => [403, "Sam Picker isn't allowed to assign tickets"],
]);

test('when the notes do not reach Jira the ticket is not assigned, and one retry does both', function () {
    [$owner, $tester, $project, $task] = handoverTask();
    $priya = [jiraPerson('acc-priya', 'Priya Tester', 'priya@acme.test')];
    $answer = 403;
    handoverJira($priya, comment: function () use (&$answer) {
        return Http::response(['id' => '901'], $answer);
    });

    askToTest($owner, $project, $task, $tester)->assertSessionHas('status', fn (string $status) => str_contains($status, "didn't reach SHOP-12, so it isn't assigned to them yet"));

    expect(ticketWrites())->toHaveCount(1)
        ->and($task->messages()->where('body', 'like', "I couldn't%")->count())->toBe(1)
        ->and($task->fresh()->tester_id)->toBe($tester->id);
    $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))->assertSee('data-notes-unsent', false)->assertSee('It then assigns the ticket to Priya Tester.');

    $answer = 201;
    $this->post(route('projects.tasks.review.jira', [$project, $task]))->assertSessionHas('status', "The testing notes are now on SHOP-12, and it's assigned to Priya Tester.");

    expect(ticketWrites()[2])->toBe('assign: acc-priya')->and(ticketWrites())->toHaveCount(3)
        ->and(app(JiraFollowThrough::class)->testerAwaitingTicket($task->fresh()))->toBeNull();
});

test('a retry does not assign the ticket to someone who is no longer the tester', function () {
    [$owner, $tester, $project, $task] = handoverTask();
    handoverJira([jiraPerson('acc-priya', 'Priya Tester', 'priya@acme.test')], comment: 403);
    askToTest($owner, $project, $task, $tester);

    $task->fresh()->update(['tester_id' => null]);
    app(JiraFollowThrough::class)->postTestSteps($task->fresh(), $owner);

    expect(array_filter(ticketWrites(), fn (string $write) => str_starts_with($write, 'assign')))->toBe([]);
});

test('notes another person is posting at that moment are not posted twice, and the ticket is still assigned', function () {
    [$owner, $tester, $project, $task] = handoverTask();
    handoverJira([jiraPerson('acc-priya', 'Priya Tester', 'priya@acme.test')]);
    JiraDelivery::query()->insert(['task_id' => $task->id, 'name' => 'test_steps:1', 'token' => (string) Str::uuid(), 'status' => JiraDelivery::STATUS_SENDING, 'attempts' => 1, 'claimed_at' => now()]);

    askToTest($owner, $project, $task, $tester)->assertSessionHas('status', fn (string $status) => str_contains($status, 'may still be posting the testing notes to SHOP-12'));

    expect(ticketWrites())->toBe(['assign: acc-priya']);
});

test('a refused move to UAT does not hold back the notes or the assignment', function () {
    [$owner, $tester, $project, $task] = handoverTask(['status_moves' => ['uat' => '10099']]);
    handoverJira([jiraPerson('acc-priya', 'Priya Tester', 'priya@acme.test')]);

    askToTest($owner, $project, $task, $tester, ['post_notes' => '1', 'assign_ticket' => '1', 'move_to_uat' => '1']);

    expect(array_map(fn (string $write) => strtok($write, ':'), ticketWrites()))->toBe(['notes', 'assign']);
});

test('someone who cannot approve plans can ask for testing without changing the ticket', function () {
    [, $tester, $project, $task, $organisation] = handoverTask();
    $developer = User::factory()->create();
    $organisation->members()->attach($developer->id, ['role' => OrganisationRole::Developer]);
    $task->collaborators()->attach($developer->id, ['added_by' => $task->created_by]);
    handoverJira([jiraPerson('acc-priya', 'Priya Tester', 'priya@acme.test')]);

    $this->actingAs($developer)->get(route('projects.tasks.show', [$project, $task]))->assertDontSee('id="testing-notes"', false)->assertDontSee('id="testing-assign"', false);
    askToTest($developer, $project, $task, $tester)->assertSessionHas('status');

    expect(ticketWrites())->toBe([])->and($task->fresh()->tester_id)->toBe($tester->id);
});

test('tickets from a support project, and tasks not from Jira, are not offered it', function () {
    [, , $project, $task] = handoverTask(['purpose' => JiraProjectLink::PURPOSE_SUPPORT]);
    expect(app(JiraFollowThrough::class)->canAssignTester($task))->toBeFalse();

    $task->update(['source' => Task::SOURCE_MANUAL, 'external_id' => null]);
    expect(app(JiraFollowThrough::class)->canAssignTester($task->fresh()))->toBeFalse();
});

/** Asks Priya to test with nobody certain in Jira, leaving two accounts to choose from. */
function unmatchedHandover(int|Closure $assign = 204): array
{
    $made = handoverTask();
    handoverJira([jiraPerson('acc-lee', 'Lee Other'), jiraPerson('acc-priya', 'Priya T')], assign: $assign);
    askToTest($made[0], $made[2], $made[3], $made[1]);

    return $made;
}

function chooseAccount(User $by, Project $project, Task $task, User $tester, string $account)
{
    return test()->actingAs($by)->post(route('projects.tasks.jira.assign', [$project, $task]), ['tester_id' => $tester->id, 'account' => $account]);
}

test('a person says which Jira account is the tester\'s, and Pilot remembers it for the team', function () {
    [$owner, $tester, $project, $task, $organisation] = unmatchedHandover();
    $html = $this->actingAs($owner)->get(route('projects.tasks.messages', [$project, $task]))->assertOk()
        ->assertSeeInOrder(['Which Jira account is Priya Tester', 'Priya T', 'Assigned to SHOP-41, updated 18 Dec', 'Lee Other', 'None of these', 'Confirm and assign', 'Retry without choosing'])->getContent();
    // Nothing is chosen for them, however alike the names are.
    preg_match_all('/<input[^>]*name="account"[^>]*>/s', $html, $radios);
    expect($radios[0])->toHaveCount(3)->and(implode('', $radios[0]))->not->toContain('checked');

    chooseAccount($owner, $project, $task, $tester, 'acc-priya')->assertSessionHas('status', 'SHOP-12 is now assigned to Priya Tester in Jira.');

    expect(array_map(fn (string $write) => strtok($write, ' '), ticketWrites()))->toBe(['notes:', 'assign:'])
        ->and(ticketWrites()[1])->toBe('assign: acc-priya')
        ->and($organisation->jiraAccountMatches()->sole()->only(['user_id', 'account_id', 'account_name', 'cloud_id', 'confirmed_by']))
        ->toBe(['user_id' => $tester->id, 'account_id' => 'acc-priya', 'account_name' => 'Priya T', 'cloud_id' => 'cloud-1', 'confirmed_by' => $owner->id])
        ->and(AuditEvent::where('action', 'jira.account_confirmed')->sole()->actor_id)->toBe($owner->id);
    $this->get(route('projects.tasks.show', [$project, $task]))->assertDontSee('data-ticket-unassigned', false);

    // The next task needs no question.
    $task->forceFill(['tester_id' => null, 'ticket_assignee' => null, 'ticket_assignee_user_id' => null])->save();
    askToTest($owner, $project, $task, $tester)->assertSessionHas('status', fn (string $status) => str_ends_with($status, 'SHOP-12 is assigned to them in Jira.'));
});

test('only an account that was offered can be confirmed', function () {
    [$owner, $tester, $project, $task, $organisation] = unmatchedHandover();

    chooseAccount($owner, $project, $task, $tester, 'acc-made-up')->assertSessionHas('error');

    // An account that is already someone else's isn't offered, nor accepted from an old page.
    $organisation->jiraAccountMatches()->create(['user_id' => $owner->id, 'cloud_id' => 'cloud-1', 'account_id' => 'acc-priya', 'account_name' => 'Priya T', 'confirmed_by' => $owner->id]);
    $this->get(route('projects.tasks.show', [$project, $task]))->assertDontSee('value="acc-priya"', false)->assertSee('value="acc-lee"', false);
    chooseAccount($owner, $project, $task, $tester, 'acc-priya')->assertSessionHas('error');

    expect($organisation->jiraAccountMatches()->where('user_id', $tester->id)->exists())->toBeFalse()
        ->and(ticketWrites())->toHaveCount(1);
});

test('only plan approvers of the team can confirm an account', function () {
    [$owner, $tester, $project, $task, $organisation] = unmatchedHandover();
    $developer = User::factory()->create();
    $organisation->members()->attach($developer->id, ['role' => OrganisationRole::Developer]);
    $outsider = User::factory()->create();
    Organisation::factory()->create()->members()->attach($outsider->id, ['role' => OrganisationRole::Owner]);

    chooseAccount($developer, $project, $task, $tester, 'acc-priya')->assertForbidden();
    expect(chooseAccount($outsider, $project, $task, $tester, 'acc-priya')->status())->toBeIn([403, 404])
        ->and(JiraAccountMatch::count())->toBe(0);
});

test('None of these leaves the ticket to a person and stops asking', function () {
    [$owner, $tester, $project, $task] = unmatchedHandover();

    chooseAccount($owner, $project, $task, $tester, 'none')->assertSessionHas('status', 'Left as it is. Assign SHOP-12 in Jira yourself. Priya Tester is still the tester in Pilot.');

    $this->get(route('projects.tasks.show', [$project, $task]))->assertDontSee('data-ticket-unassigned', false);
    expect($task->fresh()->tester_id)->toBe($tester->id)->and(JiraAccountMatch::count())->toBe(0)->and(ticketWrites())->toHaveCount(1);
});

test('when Jira refuses a confirmed account, the retry no longer asks whose it is', function () {
    [$owner, $tester, $project, $task] = unmatchedHandover(assign: 400);

    chooseAccount($owner, $project, $task, $tester, 'acc-priya')->assertSessionHas('error');

    $this->get(route('projects.tasks.show', [$project, $task]))->assertSee('data-ticket-unassigned', false)->assertSee('Retry assigning in Jira')->assertDontSee('Confirm and assign');
});

test('a confirmed account is removed on the Jira page by an approver or the person themself', function () {
    config(['services.atlassian.client_id' => 'client', 'services.atlassian.client_secret' => 'secret']);
    [$owner, $tester, , , $organisation] = handoverTask();
    $confirm = fn () => $organisation->jiraAccountMatches()->create(['user_id' => $tester->id, 'cloud_id' => 'cloud-1', 'account_id' => 'acc-priya', 'account_name' => 'Priya T', 'confirmed_by' => $owner->id]);
    $match = $confirm();
    $developer = User::factory()->create();
    $organisation->members()->attach($developer->id, ['role' => OrganisationRole::Developer]);
    $outsider = User::factory()->create();
    Organisation::factory()->create()->members()->attach($outsider->id, ['role' => OrganisationRole::Owner]);

    $this->actingAs($developer)->get(route('settings.jira'))->assertSee('Priya Tester is Priya T in Jira')->assertDontSee(route('settings.jira.accounts.destroy', $match));
    $this->delete(route('settings.jira.accounts.destroy', $match))->assertForbidden();
    $this->actingAs($outsider)->get(route('settings.jira'))->assertDontSee('Priya T in Jira');
    $this->delete(route('settings.jira.accounts.destroy', $match))->assertNotFound();
    $this->actingAs($tester)->delete(route('settings.jira.accounts.destroy', $match))->assertRedirect(route('settings.jira'));
    $this->actingAs($owner)->delete(route('settings.jira.accounts.destroy', $confirm()))->assertRedirect(route('settings.jira'));

    expect(JiraAccountMatch::count())->toBe(0)->and(AuditEvent::where('action', 'jira.account_unconfirmed')->count())->toBe(2);
});

test('a confirmed account goes when the person leaves, is erased, or the site is disconnected', function (Closure $end) {
    [$owner, $tester, , , $organisation] = handoverTask();
    $organisation->jiraAccountMatches()->create(['user_id' => $tester->id, 'cloud_id' => 'cloud-1', 'account_id' => 'acc-priya', 'account_name' => 'Priya T', 'confirmed_by' => $owner->id]);

    $end($organisation, $owner, $tester);

    expect(JiraAccountMatch::count())->toBe(0);
})->with([
    'leaves' => [fn ($organisation, $owner, $tester) => app(OrganisationService::class)->removeMember($organisation, $owner, $tester)],
    'erased' => [fn ($organisation, $owner, $tester) => app(AccountEraser::class)->erase(User::factory()->create(), $tester)],
    'disconnected' => [fn ($organisation, $owner) => app(JiraConnectionService::class)->disconnectSite($organisation, $owner)],
]);

test('Move to UAT is followed even on a ticket Jira counts as done, because someone ticked it', function () {
    [$owner, $tester, $project, $task] = handoverTask(['status_moves' => ['uat' => '10003']]);
    $issue = 'api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/SHOP-12';
    Http::fake([
        "{$issue}/transitions" => fn (Request $request) => Http::response($request->method() === 'GET' ? ['transitions' => [['id' => '31', 'to' => ['id' => '10003', 'name' => 'UAT']]]] : null),
        "{$issue}*" => Http::response(['fields' => ['status' => ['id' => '10009', 'name' => 'Merged', 'statusCategory' => ['key' => 'done']]]]),
    ]);

    askToTest($owner, $project, $task, $tester, ['move_to_uat' => '1']);

    expect(ticketWrites())->toBe(['move']);
});

/** An unanswered offer, from when Sam picked the ticket up, to give it to Sam. */
function offerPickup(Task $task, array $with = []): TicketSuggestion
{
    return $task->ticketSuggestions()->create(['stage' => JiraProjectLink::STAGE_PICKED_UP, 'assign' => true, 'comments' => false, ...$with]);
}

/** Accepts it as someone whose page loaded before anything below happened. */
function acceptPickup(TicketSuggestion $offer, User $by): void
{
    app(JiraFollowThrough::class)->accept($offer, $by);
}

test('a pick-up assignment accepted after the handover to UAT leaves the ticket with the tester', function () {
    [$owner, $tester, $project, $task] = handoverTask();
    handoverJira([jiraPerson('acc-priya', 'Priya Tester', 'priya@acme.test')], own: 'acc-sam');
    $offer = offerPickup($task);
    $alongside = offerPickup($task, ['target' => '10002', 'comments' => true]);
    $other = $task->ticketSuggestions()->create(['stage' => JiraProjectLink::STAGE_PR_OPENED, 'target' => '10003', 'comments' => true]);

    askToTest($owner, $project, $task, $tester);

    // Only the assignment goes. The move and the comments still wait for an answer.
    expect($offer->fresh()->status)->toBe(TicketSuggestion::STATUS_REPLACED)
        ->and($alongside->fresh()->only(['status', 'target', 'comments', 'assign']))->toBe(['status' => 'pending', 'target' => '10002', 'comments' => true, 'assign' => false])
        ->and($other->fresh()->only(['status', 'target', 'comments']))->toBe(['status' => 'pending', 'target' => '10003', 'comments' => true]);

    $this->actingAs($owner)->post(route('projects.tasks.ticket-suggestions.accept', [$project, $task, $offer]))
        ->assertSessionHas('status', fn (string $status) => str_contains($status, 'out of date'));
    acceptPickup($offer, $owner);
    acceptPickup($alongside, $owner);

    expect(array_filter(ticketWrites(), fn (string $write) => str_starts_with($write, 'assign')))->toHaveCount(1)
        ->and(ticketWrites())->toContain('assign: acc-priya')
        ->and($task->fresh()->ticket_assignee_user_id)->toBe($tester->id);
});

test('a tester asked while a pick-up assignment is on its way keeps the ticket', function () {
    [$owner, $tester, , $task] = handoverTask();
    handoverJira();
    $offer = offerPickup($task);
    $this->mock(JiraPeople::class)->shouldReceive('accountId')->andReturnUsing(function () use ($task, $tester) {
        Task::whereKey($task->id)->update(['tester_id' => $tester->id]);

        return 'acc-sam';
    });

    acceptPickup($offer, $owner);

    expect(ticketWrites())->toBe([])
        ->and($task->fresh()->ticket_assignee_user_id)->toBeNull()
        ->and(AuditEvent::where('action', 'jira.assign_outdated')->count())->toBe(1)
        ->and($task->messages()->reorder('id', 'desc')->value('body'))->toContain("didn't assign SHOP-12 to Sam Picker");
});

test('owner and tester assignments at the same moment end with the tester, whichever reached Jira first', function (bool $ownerFirst) {
    Sleep::fake(syncWithCarbon: true);
    [$owner, $tester, $project, $task] = handoverTask();
    $offer = offerPickup($task);
    $during = $ownerFirst
        ? fn () => askToTest($owner, $project, $task, $tester, ['assign_ticket' => '1'])
        : fn () => acceptPickup($offer, $owner);
    handoverJira([jiraPerson('acc-priya', 'Priya Tester', 'priya@acme.test')], own: 'acc-sam', assign: function () use (&$during) {
        // The other assignment arrives while Jira is still answering this one.
        if ($now = $during) {
            $during = null;
            $now();
        }

        return Http::response(null, 204);
    });

    if ($ownerFirst) {
        acceptPickup($offer, $owner);
        expect(ticketWrites())->toBe(['assign: acc-sam']);
        $this->post(route('projects.tasks.jira.assign', [$project, $task]), ['tester_id' => $tester->id])->assertSessionHas('status');
        expect(ticketWrites())->toBe(['assign: acc-sam', 'assign: acc-priya']);
    } else {
        askToTest($owner, $project, $task, $tester, ['assign_ticket' => '1']);
        expect(ticketWrites())->toBe(['assign: acc-priya']);
    }

    expect($task->fresh()->ticket_assignee_user_id)->toBe($tester->id);
})->with(['owner first' => true, 'tester first' => false]);

test('asking again for the pick-up assignment writes to Jira once', function () {
    [$owner, , , $task] = handoverTask();
    handoverJira(own: 'acc-sam');
    $offer = offerPickup($task);
    $stale = TicketSuggestion::find($offer->id);

    acceptPickup($offer, $owner);
    acceptPickup($stale, $owner);
    acceptPickup(offerPickup($task), $owner);

    expect(ticketWrites())->toBe(['assign: acc-sam'])
        ->and($task->fresh()->ticket_assignee_user_id)->toBe($owner->id)
        ->and(AuditEvent::where('action', 'jira.assigned_to_owner')->count())->toBe(1);
});

test('a finished or archived task never takes its ticket back', function (Closure $end) {
    [$owner, , , $task] = handoverTask();
    handoverJira(own: 'acc-sam');
    $offer = offerPickup($task);
    $late = offerPickup($task);
    $end($task);
    // One the change itself could not withdraw, because it was already on its way.
    TicketSuggestion::whereKey($late->id)->update(['status' => TicketSuggestion::STATUS_PENDING]);

    acceptPickup($offer, $owner);
    acceptPickup($late, $owner);

    expect($offer->fresh()->status)->toBe(TicketSuggestion::STATUS_REPLACED)
        ->and(ticketWrites())->toBe([])
        ->and($task->fresh()->ticket_assignee_user_id)->toBeNull();
})->with([
    'merged' => [fn (Task $task) => $task->update(['status' => Task::STATUS_MERGED, 'merged_at' => now()])],
    'closed' => [fn (Task $task) => $task->update(['status' => Task::STATUS_PR_CLOSED])],
    'nothing to change' => [fn (Task $task) => $task->update(['status' => Task::STATUS_NOT_NEEDED])],
    'archived' => [fn (Task $task) => $task->update(['archived_at' => now()])],
]);

test('when Jira never answers a pick-up assignment, a tester still ends up with the ticket', function () {
    Sleep::fake(syncWithCarbon: true);
    [$owner, $tester, $project, $task] = handoverTask();
    $down = true;
    handoverJira([jiraPerson('acc-priya', 'Priya Tester', 'priya@acme.test')], own: 'acc-sam', assign: function () use (&$down) {
        return $down ? throw new ConnectionException('timed out') : Http::response(null, 204);
    });

    acceptPickup(offerPickup($task), $owner);
    expect($task->fresh()->ticket_assignee_user_id)->toBeNull()
        ->and($task->messages()->reorder('id', 'desc')->value('body'))->toContain('Jira could not be reached');

    // Jira may still act on the first one, so nothing else is sent until it no longer can.
    $down = false;
    acceptPickup(offerPickup($task), $owner);
    expect(ticketWrites())->toHaveCount(0)
        ->and($task->messages()->reorder('id', 'desc')->value('body'))->toContain("hasn't finished yet");
    askToTest($owner, $project, $task, $tester, ['assign_ticket' => '1']);
    expect($task->fresh()->ticket_assignee_user_id)->toBeNull();

    $this->travel(46)->seconds();
    $this->post(route('projects.tasks.jira.assign', [$project, $task]), ['tester_id' => $tester->id])->assertSessionHas('status');
    expect($task->fresh()->ticket_assignee_user_id)->toBe($tester->id)->and(ticketWrites())->toBe(['assign: acc-priya']);
});

test('someone given the ticket in Jira since keeps it', function (bool $seenByPilot) {
    [$owner, , , $task] = handoverTask();
    $task->forceFill(['ticket_assignee' => 'Lee Other', 'ticket_checked_at' => now()->subHour()])->saveQuietly();
    handoverJira(own: 'acc-sam', holder: ['displayName' => 'Jo Newest']);
    $offer = offerPickup($task);
    $alongside = offerPickup($task, ['comments' => true]);

    if ($seenByPilot) {
        app(JiraTicketStatus::class)->refresh($task->fresh());
        expect($offer->fresh()->status)->toBe(TicketSuggestion::STATUS_REPLACED)
            ->and($alongside->fresh()->only(['status', 'comments', 'assign']))->toBe(['status' => 'pending', 'comments' => true, 'assign' => false]);
    }
    acceptPickup($offer, $owner);

    expect(ticketWrites())->toBe([]);
})->with(['read by Pilot already' => true, 'not read yet' => false]);

test('a ticket still held by whoever had it at pick-up is given to whoever picked it up', function () {
    [$owner, , , $task] = handoverTask();
    $task->forceFill(['ticket_assignee' => 'Lee Other', 'ticket_checked_at' => now()->subHour()])->saveQuietly();
    handoverJira(own: 'acc-sam', holder: ['displayName' => 'Lee Other']);

    acceptPickup(offerPickup($task), $owner);

    expect(ticketWrites())->toBe(['assign: acc-sam'])->and($task->fresh()->ticket_assignee_user_id)->toBe($owner->id);
});
