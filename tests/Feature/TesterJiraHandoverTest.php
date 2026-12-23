<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\JiraDelivery;
use App\Models\JiraProjectLink;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\User;
use App\Services\Jira\JiraClient;
use App\Services\Jira\JiraFollowThrough;
use App\Services\Tasks\PullRequestSync;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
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
function handoverJira(array $people = [], ?string $own = null, int|Closure $comment = 201, int $assign = 204): void
{
    $issue = 'api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/SHOP-12';
    Http::fake([
        "{$issue}/comment" => is_int($comment) ? Http::response(['id' => '901'], $comment) : $comment,
        "{$issue}/assignee" => Http::response(null, $assign),
        "{$issue}/transitions" => fn (Request $request) => $request->method() === 'GET'
            ? Http::response(['transitions' => [['id' => '31', 'to' => ['id' => '10003', 'name' => 'UAT']]]]) : Http::response(null, 204),
        "{$issue}*" => Http::response(['fields' => ['status' => ['id' => '10001', 'name' => 'In progress']]]),
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/search/jql' => fn (Request $request) => Http::response(['issues' => match (true) {
            str_contains($request['jql'], 'assignee = currentUser()') => [],
            str_contains($request['jql'], 'reporter = currentUser()') => $own ? [['fields' => ['reporter' => jiraPerson($own, 'Someone')]]] : [],
            default => array_map(fn (array $person) => ['fields' => ['assignee' => $person, 'reporter' => null]], $people),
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

test('a hidden email falls back to a full name only one person has', function (array $people, ?string $expected) {
    [$owner, $tester, $project, $task] = handoverTask();
    handoverJira($people);

    askToTest($owner, $project, $task, $tester);

    expect(ticketWrites()[1] ?? null)->toBe($expected);
})->with([
    'one match' => [[jiraPerson('acc-priya', 'priya tester')], 'assign: acc-priya'],
    'two people with the name' => [[jiraPerson('acc-1', 'Priya Tester'), jiraPerson('acc-2', 'Priya Tester')], null],
    'the name with someone else\'s email' => [[jiraPerson('acc-1', 'Priya Tester', 'other@acme.test')], null],
    'an app with the name' => [[jiraPerson('acc-1', 'Priya Tester', type: 'app')], null],
]);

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
