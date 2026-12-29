<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\JiraProjectLink;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TicketSuggestion;
use App\Models\User;
use App\Models\Workflow;
use App\Services\Jira\JiraFollowThrough;
use App\Services\Workflows\JiraSteps;
use App\Services\Workflows\WorkflowOverview;
use App\Services\Workflows\WorkflowService;
use App\Services\Workflows\WorkflowSettings;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const STEPS_API = 'api.atlassian.com/ex/jira/cloud-1/rest/api/3';

/** A team with a Jira site and two Jira projects that share no statuses, and a task picked up from SHOP-12. */
function stepsTeam(array $link = []): array
{
    $user = User::factory()->create(['name' => 'Sam Picker']);
    $organisation = Organisation::factory()->create(['jira_cloud_id' => 'cloud-1', 'jira_site_url' => 'https://acme.atlassian.net', 'jira_site_name' => 'Acme']);
    $organisation->members()->attach($user->id, ['role' => OrganisationRole::Owner]);
    $organisation->jiraConnections()->create(['user_id' => $user->id, 'access_token' => 'at-live', 'refresh_token' => 'rt-1', 'expires_at' => now()->addHour()]);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);
    $project->jiraLinks()->create(['jira_project_key' => 'SHOP', 'purpose' => 'work', 'status_moves' => ['picked_up' => '101'], ...$link]);
    $project->jiraLinks()->create(['jira_project_key' => 'WEB', 'purpose' => 'work']);
    $workflow = app(WorkflowService::class)->defaultFor($organisation);
    $task = Task::factory()->for($project)->create([
        'project_repository_id' => $repository->id, 'created_by' => $user->id, 'source' => Task::SOURCE_JIRA, 'external_id' => 'SHOP-12',
        'workflow_version_id' => $workflow->latestVersion->id,
    ]);

    return [$user, $organisation, $workflow, $task, $repository];
}

/** SHOP has To do, Doing, Checking and Done; WEB has its own set. SHOP-12 is in $current and can go to $to. */
function fakeStepsJira(string $current = '100', string $category = 'new', array $to = ['101', '102', '103']): void
{
    $statuses = fn (array $names) => Http::response([['name' => 'Bug', 'statuses' => collect($names)->map(fn ($name, $id) => ['id' => (string) $id, 'name' => $name, 'statusCategory' => ['key' => 'indeterminate']])->values()->all()]]);
    Http::fake([
        STEPS_API.'/project/SHOP/statuses' => $statuses([100 => 'To do', 101 => 'Doing', 102 => 'Checking', 103 => 'Done']),
        STEPS_API.'/project/WEB/statuses' => $statuses([201 => 'Coding', 202 => 'Peer review']),
        STEPS_API.'/search/jql' => Http::response(['issues' => [['key' => 'SHOP-9', 'fields' => ['summary' => 'Old', 'status' => ['name' => 'x'], 'assignee' => ['accountId' => 'acc-sam', 'displayName' => 'Sam']]]], 'isLast' => true]),
        STEPS_API.'/issue/*/transitions' => fn (Request $request) => $request->method() === 'GET'
            ? Http::response(['transitions' => array_map(fn ($id) => ['id' => 't'.$id, 'name' => 'Go', 'to' => ['id' => $id, 'name' => 'S'.$id]], $to)])
            : Http::response(null, 204),
        STEPS_API.'/issue/*/assignee' => Http::response(null, 204),
        STEPS_API.'/issue/*/comment' => Http::response(['id' => '9'], 201),
        STEPS_API.'/issue/*' => Http::response(['key' => 'SHOP-12', 'fields' => ['status' => ['id' => $current, 'name' => 'Now', 'statusCategory' => ['key' => $category]]]]),
        'api.atlassian.com/*' => Http::response(['values' => [], 'isLast' => true]),
    ]);
}

/** Everything that would change something in Jira. Searching is a POST too, but only reads. */
function stepsWrites(): array
{
    return Http::recorded(fn (Request $request) => $request->method() !== 'GET' && ! str_ends_with($request->url(), '/search/jql'))
        ->map(fn ($pair) => $pair[0]->method().' '.strstr($pair[0]->url(), '/issue'))->values()->all();
}

function stepsForm(array $jira = [], array $overrides = []): array
{
    return ['name' => 'Standard', 'action' => 'publish', 'live_site' => '0', 'answer_reviews' => '1', 'fix_failed_checks' => '1', 'resolve_conflicts' => '1',
        'testing' => 'before', 'build' => '1', ...($jira === [] ? [] : ['jira' => $jira]), ...$overrides];
}

/** Publishes the workflow with these steps and pins the task to it. */
function publishSteps(Workflow $workflow, User $user, Task $task, array $jira, array $overrides = []): void
{
    test()->actingAs($user)->put(route('settings.workflows.update', $workflow), stepsForm($jira, $overrides))->assertSessionHasNoErrors()->assertSessionMissing('error');
    $task->update(['workflow_version_id' => $workflow->fresh()->latestVersion->id]);
}

test('a workflow from before steps held Jira choices shows what it already does, and saving it unchanged makes no new version', function () {
    [$user, , $workflow] = stepsTeam(['comment_on_plan_approved' => true]);
    fakeStepsJira();

    $this->actingAs($user)->get(route('settings.workflows.show', $workflow))->assertOk()
        ->assertSee('<option value="101" selected>Move it to Doing</option>', false)
        ->assertSee('Move it to Peer review')
        ->assertSee('When it is picked up, moves the ticket to Doing');

    $effective = JiraSteps::effective($workflow->latestVersion->settings(), $workflow->organisation->projects()->first()->jiraLinks);
    $this->put(route('settings.workflows.update', $workflow), stepsForm($effective))->assertSessionHas('status', 'Nothing has changed, so version 1 stays in use.');

    expect($workflow->versions()->count())->toBe(1)
        ->and($workflow->latestVersion->settings()->jira)->toBeNull()
        ->and($effective['picked_up']['moves'])->toBe('ask')
        ->and($effective['plan_approved'])->toMatchArray(['comments' => 'automatic', 'moves' => 'ask']);
});

test('each Jira project keeps its own statuses, and tasks already under way keep the version they started with', function () {
    [$user, , $workflow, $task] = stepsTeam();
    fakeStepsJira();
    $pinned = $task->workflow_version_id;

    $this->actingAs($user)->put(route('settings.workflows.update', $workflow), stepsForm(['pr_opened' => ['moves' => 'automatic', 'projects' => ['SHOP' => ['status' => '102'], 'WEB' => ['status' => '202']]]]))->assertSessionMissing('error');

    $links = $task->project->jiraLinks()->get()->keyBy('jira_project_key');
    $new = $workflow->fresh()->latestVersion->settings();
    $old = app(WorkflowService::class)->settingsFor($task->fresh());

    expect($links['SHOP']->following($new)->statusFor('pr_opened'))->toBe('102')
        ->and($links['WEB']->following($new)->statusFor('pr_opened'))->toBe('202')
        // Not sent, so kept from the choices saved before.
        ->and($links['SHOP']->following($new)->statusFor('picked_up'))->toBe('101')
        ->and($task->fresh()->workflow_version_id)->toBe($pinned)
        ->and($links['SHOP']->following($old)->statusFor('pr_opened'))->toBeNull()
        ->and($links['SHOP']->following($old)->movesAutomatically('pr_opened'))->toBeFalse();
});

test('a step set to ask suggests the move, and one set to automatic makes it', function () {
    [$user, , $workflow, $task] = stepsTeam();
    fakeStepsJira('101', 'indeterminate');
    publishSteps($workflow, $user, $task, ['pr_opened' => ['moves' => 'ask', 'projects' => ['SHOP' => ['status' => '102']]]]);

    $jira = app(JiraFollowThrough::class);
    $jira->reached($task->fresh(), JiraProjectLink::STAGE_PR_OPENED);
    expect(stepsWrites())->toBe([])->and($task->ticketSuggestions()->sole()->target)->toBe('102');

    publishSteps($workflow, $user, $task, ['pr_opened' => ['moves' => 'automatic']]);
    $jira->move($task->fresh(), JiraProjectLink::STAGE_PR_OPENED);

    expect(stepsWrites())->toBe(['POST /issue/SHOP-12/transitions'])
        ->and(AuditEvent::where('action', 'jira.status_moved')->sole()->metadata)->toMatchArray(['to' => '102', 'automatic' => true]);
});

test('an automatic move asks instead when someone put the ticket somewhere the workflow doesn\'t know', function () {
    [$user, , $workflow, $task] = stepsTeam();
    fakeStepsJira('777', 'indeterminate');
    publishSteps($workflow, $user, $task, ['pr_opened' => ['moves' => 'automatic', 'projects' => ['SHOP' => ['status' => '102']]]]);

    app(JiraFollowThrough::class)->move($task->fresh(), JiraProjectLink::STAGE_PR_OPENED);

    expect(stepsWrites())->toBe([])
        ->and($task->ticketSuggestions()->where('status', TicketSuggestion::STATUS_PENDING)->sole()->target)->toBe('102');
});

test('the ticket is assigned at pickup only where the workflow says so', function () {
    [$user, , $workflow, $task] = stepsTeam();
    fakeStepsJira();
    publishSteps($workflow, $user, $task, ['picked_up' => ['moves' => 'automatic', 'assign' => '1']]);

    app(JiraFollowThrough::class)->move($task->fresh(), JiraProjectLink::STAGE_PICKED_UP);

    expect(stepsWrites())->toBe(['POST /issue/SHOP-12/transitions', 'PUT /issue/SHOP-12/assignee'])
        ->and($task->fresh()->ticket_assignee_user_id)->toBe($user->id)
        ->and(AuditEvent::where('action', 'jira.assigned_to_owner')->count())->toBe(1);
});

test('a merge and a passed test move the ticket on where the workflow says so', function (string $stage, string $testing) {
    [$user, , $workflow, $task] = stepsTeam();
    fakeStepsJira('102', 'indeterminate');
    publishSteps($workflow, $user, $task, [
        'pr_opened' => ['projects' => ['SHOP' => ['status' => '102']]],
        $stage => ['moves' => 'automatic', 'projects' => ['SHOP' => ['status' => '103']]],
    ], ['testing' => $testing]);
    $task->update(['status' => $stage === 'merged' ? Task::STATUS_MERGED : Task::STATUS_PR_OPEN, 'merged_at' => $stage === 'merged' ? now() : null, 'pull_request_number' => 7]);

    app(JiraFollowThrough::class)->move($task->fresh(), $stage);

    expect(stepsWrites())->toBe(['POST /issue/SHOP-12/transitions']);
})->with([['merged', 'none'], ['tested', 'before']]);

test('steps the workflow never reaches do nothing, even with a status saved', function () {
    [$user, , $workflow, $task] = stepsTeam();
    fakeStepsJira();
    publishSteps($workflow, $user, $task, ['tested' => ['moves' => 'automatic', 'projects' => ['SHOP' => ['status' => '103']]]], ['testing' => 'none']);

    app(JiraFollowThrough::class)->reached($task->fresh(), JiraProjectLink::STAGE_TESTED);

    expect(stepsWrites())->toBe([])->and($task->ticketSuggestions()->count())->toBe(0);
});

test('a status the Jira project doesn\'t have can be drafted but not published', function () {
    [$user, , $workflow] = stepsTeam();
    fakeStepsJira();

    // 202 is real, but it belongs to WEB.
    $this->actingAs($user)->put(route('settings.workflows.update', $workflow), stepsForm(['merged' => ['projects' => ['SHOP' => ['status' => '202']]]]))
        ->assertSessionHas('error', fn ($error) => str_contains($error, 'SHOP no longer has the status chosen for "pull request merged"'));

    expect($workflow->fresh()->versions()->count())->toBe(1)->and($workflow->fresh()->draft()->jira['merged']['projects']['SHOP']['status'])->toBe('202');
    $this->get(route('settings.workflows.show', $workflow))->assertSee('A status Jira no longer has')->assertSee('Fix these before publishing');
});

test('statuses that can\'t be read are kept, not lost or blamed', function () {
    [$user, , $workflow] = stepsTeam();
    Http::fake(['api.atlassian.com/*' => Http::response(null, 503)]);

    $this->actingAs($user)->get(route('settings.workflows.show', $workflow))->assertOk()->assertSee("read this project's statuses", false)->assertDontSee('Fix these before publishing');
    $this->put(route('settings.workflows.update', $workflow), stepsForm(['picked_up' => ['moves' => 'automatic', 'projects' => ['SHOP' => ['status' => '101']]]]))->assertSessionMissing('error');

    expect($workflow->fresh()->latestVersion->settings()->jira['picked_up'])->toMatchArray(['moves' => 'automatic'])
        ->and($workflow->fresh()->latestVersion->settings()->jira['picked_up']['projects']['SHOP']['status'])->toBe('101');
});

test('the preview follows an example through the unsaved form and changes nothing anywhere', function () {
    [$user, , $workflow] = stepsTeam();
    fakeStepsJira(to: ['101']);
    $counts = fn () => [Task::count(), TicketSuggestion::count(), AuditEvent::count(), $workflow->versions()->count(), $workflow->fresh()->draft_settings];
    $before = $counts();

    $this->actingAs($user)->post(route('settings.workflows.preview', $workflow), stepsForm([
        'pr_opened' => ['moves' => 'automatic', 'projects' => ['SHOP' => ['status' => '102', 'comment' => '1']]],
        'merged' => ['projects' => ['SHOP' => ['status' => '103']]],
    ], ['example' => 'SHOP', 'check_moves' => '1']))->assertOk()
        ->assertSeeInOrder(['Picks up a SHOP ticket', 'moves the ticket to Doing', 'Jira allows this move. Checked on SHOP-9', 'One person approves the plan', 'opens a pull request',
            'When the pull request opens, moves the ticket to Checking', 'Automatic, unless', 'Jira has no move from a ticket in Doing straight to Checking', 'Added',
            'comments with the pull request link', 'Merges it. Pilot never merges or deploys', 'moves the ticket to Done', 'Asks someone first', 'The task is done once'])
        ->assertDontSee('<html', false);

    expect(stepsWrites())->toBe([])->and($counts())->toBe($before);

    $this->post(route('settings.workflows.preview', $workflow), stepsForm(overrides: ['example' => 'none']))->assertOk()->assertDontSee('moves the ticket');
});

test('people who can only look preview the saved workflow, whatever they send', function () {
    [, $organisation, $workflow] = stepsTeam();
    $member = User::factory()->create();
    $organisation->members()->attach($member->id, ['role' => OrganisationRole::Developer]);
    fakeStepsJira();

    $this->actingAs($member)->post(route('settings.workflows.preview', $workflow), stepsForm(overrides: ['plan_approvals' => '3', 'example' => 'WEB']))->assertOk()
        ->assertSee('Picks up a WEB ticket')->assertSee('One person approves the plan')->assertDontSee('data-go', false);
    $this->put(route('settings.workflows.update', $workflow), stepsForm(['picked_up' => ['moves' => 'automatic']]))->assertForbidden();
});

test('another team\'s workflow can\'t be previewed, and its Jira projects can\'t be named', function () {
    [$user, , $workflow] = stepsTeam();
    [, , $theirs, $theirTask] = stepsTeam();
    $theirTask->project->jiraLinks()->create(['jira_project_key' => 'SECRET', 'purpose' => 'work']);
    fakeStepsJira();

    $this->actingAs($user)->post(route('settings.workflows.preview', $theirs), stepsForm())->assertNotFound();
    $this->post(route('settings.workflows.preview', $workflow), stepsForm(overrides: ['example' => 'SECRET']))->assertOk()->assertDontSee('SECRET');
    $this->put(route('settings.workflows.update', $workflow), stepsForm(['picked_up' => ['moves' => 'automatic', 'projects' => ['SECRET' => ['status' => '101']]]]))->assertSessionMissing('error');

    expect($workflow->fresh()->latestVersion->settings()->jira['picked_up']['projects'])->toHaveKeys(['SHOP', 'WEB'])->not->toHaveKey('SECRET');
});

test('Jira projects that usually follow another workflow are folded away, and still set', function () {
    [$user, $organisation, $workflow, $task] = stepsTeam();
    fakeStepsJira();
    $other = app(WorkflowService::class)->create($organisation, $user, 'Other');
    $elsewhere = ProjectRepository::factory()->for($task->project)->create(['full_name' => 'acme/web', 'workflow_id' => $other->id]);
    $task->project->jiraLinks()->where('jira_project_key', 'WEB')->update(['default_repository_id' => $elsewhere->id]);

    $this->actingAs($user)->get(route('settings.workflows.show', $workflow))->assertSeeInOrder(['data-jira-project="SHOP"', 'WEB, usually on another workflow', 'data-jira-project="WEB"'], false);
    $this->get(route('settings.workflows.show', $other))->assertSee('Picks up a WEB ticket');
});

test('moving tickets by itself never touches the approvals or adds a way to merge', function () {
    $steps = JiraSteps::clean(array_fill_keys(JiraSteps::EVENTS, ['moves' => 'automatic', 'comments' => 'automatic', 'assign' => true]));
    $rows = collect(WorkflowOverview::lanes(new WorkflowSettings(jira: $steps)))->flatMap(fn ($lane) => $lane['rows'])->keyBy('key');

    expect($rows['approval']['who'])->toBe(WorkflowOverview::PERSON)->and($rows['merge']['who'])->toBe(WorkflowOverview::PERSON)
        // Move to UAT is always a person's press.
        ->and($steps['uat']['moves'])->toBe('ask')->and($steps['merged']['assign'])->toBeFalse();
});

test('the Jira page walks a new admin through setting up, then shows where each project goes', function () {
    config()->set('services.atlassian.client_id', 'client');
    config()->set('services.atlassian.client_secret', 'secret');
    [$user, $organisation, $workflow, $task] = stepsTeam(['status_moves' => null, 'comment_on_plan_approved' => false, 'comment_test_steps' => false]);
    fakeStepsJira();

    $this->actingAs($user)->get(route('settings.jira'))->assertOk()
        ->assertSee('data-jira-set-up', false)->assertSee('Open the workflow')
        ->assertSeeInOrder(['data-jira-route="SHOP"', 'acme/shop', 'Team default', 'Standard'], false);

    publishSteps($workflow, $user, $task, ['picked_up' => ['projects' => ['SHOP' => ['status' => '101'], 'WEB' => ['status' => '201']]]]);
    $this->get(route('settings.jira'))->assertDontSee('data-jira-set-up', false);
});
