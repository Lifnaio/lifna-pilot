<?php

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\User;
use App\Services\Jira\JiraTicketStatus;
use App\Services\Tasks\FinishedTicketSweep;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

const HOLDER_JIRA = 'api.atlassian.com/ex/jira/cloud-1/rest/api/3';

/** A team with a Jira site, Chris (who picks tickets up) and Alex (a tester), as [chris, alex, project]. */
function holderTeam(): array
{
    $chris = User::factory()->create(['name' => 'Chris Archer', 'email' => 'chris@example.com']);
    $alex = User::factory()->create(['name' => 'Alex McClune', 'email' => 'alex@example.com']);
    $organisation = Organisation::factory()->create(['jira_cloud_id' => 'cloud-1', 'jira_site_url' => 'https://acme.atlassian.net', 'jira_site_name' => 'Acme']);
    $organisation->members()->attach($chris->id, ['role' => OrganisationRole::Owner]);
    $organisation->members()->attach($alex->id, ['role' => OrganisationRole::Developer]);
    $organisation->jiraConnections()->create(['user_id' => $chris->id, 'access_token' => 'at-live', 'refresh_token' => 'rt-1', 'expires_at' => now()->addHour()]);
    $project = Project::factory()->for($organisation)->create();
    ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);

    return [$chris, $alex, $project];
}

function holderTask(Project $project, User $picker, array $extra = []): Task
{
    return Task::factory()->for($project)->create([
        'project_repository_id' => $project->repositories()->first()->id, 'created_by' => $picker->id, 'title' => 'Promo code usage report',
        'source' => Task::SOURCE_JIRA, 'external_id' => 'SHOP-12', 'external_url' => 'https://acme.atlassian.net/browse/SHOP-12',
        'status' => Task::STATUS_PR_OPEN, 'branch' => 'pilot/promo', 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7',
        ...$extra,
    ]);
}

function holderTicket(string $status, ?array $assignee, string $id = '10004'): void
{
    Http::fake([HOLDER_JIRA.'/issue/SHOP-12*' => Http::response(['key' => 'SHOP-12', 'fields' => [
        'status' => ['id' => $id, 'name' => $status, 'statusCategory' => ['key' => 'indeterminate']],
        'assignee' => $assignee,
    ]])]);
}

test('the sweep saves the ticket\'s status and assignee, matching the assignee to a teammate by email', function () {
    [$chris, $alex, $project] = holderTeam();
    $task = holderTask($project, $chris);
    holderTicket('UAT', ['accountId' => 'abc', 'displayName' => 'Alex M', 'emailAddress' => 'ALEX@example.com']);

    expect(app(FinishedTicketSweep::class)->run())->toBe(0);

    $task->refresh();
    expect($task->ticket_status)->toBe('UAT')
        ->and($task->ticket_in_uat)->toBeTrue()
        ->and($task->ticket_assignee)->toBe('Alex M')
        ->and($task->ticket_assignee_user_id)->toBe($alex->id)
        ->and($task->ticket_checked_at)->not->toBeNull()
        ->and($task->archived_at)->toBeNull()
        ->and($task->ticketHolder($chris))->toBe('Alex M')
        ->and($task->ticketHolder($alex))->toBeNull();
    Http::assertSent(fn ($request) => $request->method() === 'GET' && str_contains($request->url(), 'fields=status%2Cassignee'));
});

test('a hidden email falls back to a name only one teammate has, and an unknown assignee is still someone else', function () {
    [$chris, , $project] = holderTeam();
    $task = holderTask($project, $chris);
    $ticket = fn (?array $assignee) => ['key' => 'SHOP-12', 'fields' => ['status' => ['id' => '3', 'name' => 'In Progress', 'statusCategory' => ['key' => 'indeterminate']], 'assignee' => $assignee]];
    Http::fake([HOLDER_JIRA.'/issue/SHOP-12*' => Http::sequence()
        ->push($ticket(['displayName' => 'chris archer']))
        ->push($ticket(['displayName' => 'Sam Tester']))
        ->push($ticket(null))]);

    app(JiraTicketStatus::class)->refresh($task);
    expect($task->fresh()->ticket_assignee_user_id)->toBe($chris->id)
        ->and($task->fresh()->ticketHolder($chris))->toBeNull()
        ->and($task->fresh()->ticket_in_uat)->toBeFalse();

    app(JiraTicketStatus::class)->refresh($task);
    expect($task->fresh()->ticket_assignee_user_id)->toBeNull()
        ->and($task->fresh()->ticketHolder($chris))->toBe('Sam Tester');

    app(JiraTicketStatus::class)->refresh($task);
    expect($task->fresh()->ticket_assignee)->toBeNull()->and($task->fresh()->ticketHolder($chris))->toBeNull();
});

test('the UAT status the Jira project chose counts as UAT whatever it is called', function () {
    [$chris, , $project] = holderTeam();
    $project->jiraLinks()->create(['jira_project_key' => 'SHOP', 'purpose' => 'work', 'status_moves' => ['uat' => '10050']]);
    $task = holderTask($project, $chris);

    holderTicket('Ready for testing', null, '10050');
    app(JiraTicketStatus::class)->refresh($task);

    expect($task->fresh()->ticket_in_uat)->toBeTrue();
});

test('a teammate with the same name in another team is never matched as the assignee', function () {
    [$chris, , $project] = holderTeam();
    $outsider = User::factory()->create(['name' => 'Jo Bloggs', 'email' => 'jo@elsewhere.example']);
    Organisation::factory()->create()->members()->attach($outsider->id, ['role' => OrganisationRole::Owner]);
    $task = holderTask($project, $chris);

    holderTicket('UAT', ['displayName' => 'Jo Bloggs', 'emailAddress' => 'jo@elsewhere.example']);
    app(JiraTicketStatus::class)->refresh($task);

    expect($task->fresh()->ticket_assignee_user_id)->toBeNull();
});

test('the sidebar flags a ticket in UAT with someone else and keeps it out of Needs you, even once approved', function () {
    [$chris, , $project] = holderTeam();
    $task = holderTask($project, $chris, [
        'ticket_status' => 'UAT', 'ticket_in_uat' => true, 'ticket_assignee' => 'Alex McClune', 'ticket_checked_at' => now(),
        'pull_request_reviews' => ['octo' => ['state' => Task::REVIEW_APPROVED, 'at' => now()->toIso8601String()]],
    ]);
    $open = holderTask($project, $chris, ['title' => 'Mine to review', 'external_id' => 'SHOP-13', 'ticket_assignee' => 'Chris Archer', 'ticket_assignee_user_id' => $chris->id, 'ticket_checked_at' => now()]);
    holderTask($project, $chris, ['title' => 'Being built elsewhere', 'external_id' => 'SHOP-14', 'ticket_status' => 'In Progress', 'ticket_assignee' => 'Sam Tester', 'ticket_checked_at' => now()]);
    Http::fake();

    $page = $this->actingAs($chris)->get(route('projects.tasks.show', [$project, $open]))
        ->assertOk()
        ->assertSee('In UAT with Alex McClune')
        ->assertSee('With Sam Tester')
        ->assertSee('In review, #7')
        ->assertDontSee('data-needs-you-count', false);

    // Only the ticket in UAT gets the pill; both held elsewhere are greyed with who has them.
    $sidebar = Str::between($page->getContent(), 'data-sidebar-tasks', 'data-sidebar-secondary');
    expect(substr_count($sidebar, 'data-in-uat'))->toBe(1)
        ->and(substr_count($sidebar, 'data-with-someone-else'))->toBe(2);
});

test('tasks waiting on other people share the open With someone else group, as designed', function () {
    [$chris, , $project] = holderTeam();
    foreach (range(1, 8) as $n) {
        $open = holderTask($project, $chris, ['title' => "Needs a look {$n}", 'external_id' => "SHOP-{$n}"]);
    }
    foreach (range(20, 22) as $n) {
        holderTask($project, $chris, ['title' => "Testing {$n}", 'external_id' => "SHOP-{$n}", 'ticket_status' => 'UAT', 'ticket_in_uat' => true, 'ticket_assignee' => 'Alex McClune', 'ticket_checked_at' => now()]);
    }
    Http::fake();

    $page = $this->actingAs($chris)->get(route('projects.tasks.show', [$project, $open]))->assertOk()
        ->assertSeeInOrder(['data-task-group="others"', 'With someone else'], false)
        ->assertDontSee('more</a>', false);
    $html = $page->getContent();
    $sidebar = substr($html, strpos($html, 'data-sidebar-tasks'), strpos($html, 'data-sidebar-secondary') - strpos($html, 'data-sidebar-tasks'));
    [$list, $folder] = explode('data-task-group="others"', $sidebar, 2);

    // Pull requests in review and tickets in UAT are both with someone else; every one is listed and the group is open.
    expect(substr_count($folder, '>Needs a look '))->toBe(8)
        ->and(substr_count($list, '>Testing '))->toBe(0)
        ->and(substr_count($folder, '>Testing '))->toBe(3)
        ->and(preg_match('/data-task-group="others"\s+open/', $html))->toBe(1);
});

test('the folder opens when you are on one of its tasks, and says who has each ticket', function () {
    [$chris, , $project] = holderTeam();
    $testing = holderTask($project, $chris, ['title' => 'Testing it', 'ticket_status' => 'UAT', 'ticket_in_uat' => true, 'ticket_assignee' => 'Alex McClune', 'ticket_checked_at' => now()]);
    holderTask($project, $chris, ['title' => 'Building it', 'external_id' => 'SHOP-13', 'ticket_status' => 'In Progress', 'ticket_assignee' => 'Sam Tester', 'ticket_checked_at' => now()]);
    Http::fake();

    $html = $this->actingAs($chris)->get(route('projects.tasks.show', [$project, $testing]))->assertOk()
        ->assertSeeInOrder(['data-task-group="others"', 'With someone else'], false)
        ->assertSee('In UAT with Alex McClune')
        ->assertSee('With Sam Tester')
        ->getContent();

    expect(preg_match('/data-task-group="others"\s+open/', $html))->toBe(1);
});

test('a task assigned elsewhere still needs you when the agent has questions', function () {
    [$chris, , $project] = holderTeam();
    $task = holderTask($project, $chris, ['status' => Task::STATUS_PLANNING, 'pull_request_number' => null, 'branch' => null, 'ticket_assignee' => 'Alex McClune', 'ticket_checked_at' => now()]);
    $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => 'Which report do you mean?']);
    Http::fake();

    $this->actingAs($chris)->get(route('dashboard'))
        ->assertSee('Reply from Pilot to read')
        ->assertSee('data-needs-you-count', false)
        ->assertDontSee('data-with-someone-else', false);
});

test('the task page reads the ticket and shows the UAT step and who has it', function () {
    [$chris, $alex, $project] = holderTeam();
    $task = holderTask($project, $chris);
    holderTicket('UAT', ['displayName' => 'Alex McClune', 'emailAddress' => 'alex@example.com']);

    $this->actingAs($chris)->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()
        ->assertSee('In UAT')
        ->assertSee('Jira status: UAT. Assigned to Alex McClune.')
        ->assertSee('In UAT with Alex McClune')
        // Only the sidebar says who has it: a badge on the progress card crowded long names.
        ->assertDontSee('data-ticket-holder', false)
        ->assertDontSee('In review, ready for testing');

    $this->actingAs($alex)->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()
        ->assertSee('Jira status: UAT. Assigned to Alex McClune.')
        ->assertDontSee('In UAT with Alex McClune');

    // Read once: the second page load within two minutes uses the saved copy.
    Http::assertSentCount(1);
});

test('a slow or broken Jira never stops the task page loading', function () {
    [$chris, , $project] = holderTeam();
    $task = holderTask($project, $chris);
    Http::fake([HOLDER_JIRA.'/*' => Http::response('nope', 500)]);

    $this->actingAs($chris)->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()
        ->assertDontSee('Jira status:')
        ->assertDontSee('In UAT with Alex McClune');
});

test('an approved pull request whose ticket someone else holds isn\'t waiting on you, but is for the assignee', function () {
    [$chris, $alex, $project] = holderTeam();
    $task = holderTask($project, $chris, [
        'ticket_status' => 'UAT', 'ticket_in_uat' => true, 'ticket_assignee' => 'Alex McClune', 'ticket_assignee_user_id' => $alex->id, 'ticket_checked_at' => now(),
        'pull_request_reviews' => ['octo' => ['state' => Task::REVIEW_APPROVED, 'at' => now()->toIso8601String()]],
    ]);
    Http::fake();

    $this->actingAs($chris)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('#7, approved by @octo. Alex McClune has the ticket in Jira.')
        ->assertDontSee('Waiting on you')
        ->assertDontSee('Approved, ready to merge');

    $this->actingAs($alex)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('Approved, ready to merge')
        ->assertSee('Waiting on you')
        ->assertDontSee('In UAT with Alex McClune');
});

test('each sidebar task shows its ticket number, and tasks without a ticket show none', function () {
    [$chris, , $project] = holderTeam();
    $open = holderTask($project, $chris, ['title' => 'Jira one', 'external_id' => 'WEB-5410']);
    holderTask($project, $chris, ['title' => 'Held one', 'external_id' => 'WEB-5411', 'ticket_status' => 'UAT', 'ticket_in_uat' => true, 'ticket_assignee' => 'Alex McClune', 'ticket_checked_at' => now()]);
    holderTask($project, $chris, ['title' => 'Issue one', 'source' => Task::SOURCE_GITHUB_ISSUE, 'external_id' => 'acme/shop#12']);
    holderTask($project, $chris, ['title' => 'Typed in', 'source' => Task::SOURCE_MANUAL, 'external_id' => null]);
    Http::fake();

    $html = $this->actingAs($chris)->get(route('projects.tasks.show', [$project, $open]))->assertOk()->getContent();
    $sidebar = substr($html, strpos($html, 'data-sidebar-tasks'), strpos($html, 'data-sidebar-secondary') - strpos($html, 'data-sidebar-tasks'));

    expect($sidebar)->toContain('data-ticket-ref="WEB-5410"')
        ->toContain('data-ticket-ref="WEB-5411"')
        ->toContain('data-ticket-ref="#12"')
        ->and(substr_count($sidebar, 'data-ticket-ref'))->toBe(3);
});

test('reading a task never changes when it was last active, or its place in the lists', function () {
    [$chris, , $project] = holderTeam();
    $this->travelTo(now()->startOfMinute());
    $task = holderTask($project, $chris, ['pull_request_draft' => null]);
    Task::query()->whereKey($task->id)->toBase()->update(['updated_at' => now()->subDays(3)]);
    $before = $task->fresh()->updated_at;
    // Jira has moved on since, so opening the task saves a new status and assignee.
    holderTicket('UAT', ['displayName' => 'Alex McClune', 'emailAddress' => 'alex@example.com']);

    $this->actingAs($chris)->get(route('projects.tasks.show', [$project, $task]))->assertOk();
    $this->get(route('projects.tasks.messages', [$project, $task]))->assertOk();

    expect($task->fresh()->ticket_status)->toBe('UAT')
        ->and($task->fresh()->updated_at->toDateTimeString())->toBe($before->toDateTimeString());

    // A change people care about still counts, on its own or saved with one that doesn't.
    $task->fresh()->update(['checks_state' => Task::CHECKS_PASSING, 'ticket_checked_at' => now()->addMinute()]);
    expect($task->fresh()->updated_at->equalTo(now()))->toBeTrue();
});
