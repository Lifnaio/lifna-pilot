<?php

use App\Enums\OrganisationRole;
use App\Jobs\SubmitOvernightReply;
use App\Models\AiCredential;
use App\Models\AuditEvent;
use App\Models\JiraConnection;
use App\Models\JiraProjectLink;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\User;
use App\Services\Jira\JiraClient;
use App\Services\Jira\JiraCommentService;
use App\Services\Repositories\BranchNamer;
use App\Services\Tasks\AgentReplier;
use App\Services\Tasks\JiraIssueImporter;
use App\Services\Tasks\JiraPickup;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

const JIRA_SITE = ['id' => 'cloud-1', 'url' => 'https://acme.atlassian.net', 'name' => 'Acme', 'scopes' => ['read:jira-work']];

function jiraTeam(OrganisationRole $role = OrganisationRole::Owner, bool $site = true, bool $linked = true): array
{
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create($site ? ['jira_cloud_id' => 'cloud-1', 'jira_site_url' => 'https://acme.atlassian.net', 'jira_site_name' => 'Acme'] : []);
    $organisation->members()->attach($user->id, ['role' => $role]);
    $project = Project::factory()->for($organisation)->create();
    ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);

    if ($linked) {
        $organisation->jiraConnections()->create(['user_id' => $user->id, 'access_token' => 'at-live', 'refresh_token' => 'rt-1', 'expires_at' => now()->addHour()]);
    }

    return [$user, $organisation, $project];
}

function jiraIssue(string $key = 'SHOP-12', array $fields = []): array
{
    return ['key' => $key, 'fields' => array_replace([
        'summary' => 'Fix VAT rounding at checkout',
        'status' => ['name' => 'In Progress', 'statusCategory' => ['key' => 'indeterminate']],
        'issuetype' => ['name' => 'Bug'],
        'project' => ['key' => 'SHOP'],
        'assignee' => ['displayName' => 'Sam'],
        'reporter' => ['displayName' => 'Robin'],
        'priority' => ['name' => 'High'],
        'labels' => ['checkout'],
        'updated' => '2026-12-12T10:00:00.000+0000',
    ], $fields)];
}

function fakeAtlassian(array $sites = [JIRA_SITE], array $search = [], int $tokenStatus = 200): void
{
    Http::fake([
        'auth.atlassian.com/oauth/token' => Http::response($tokenStatus === 200 ? ['access_token' => 'at-new', 'refresh_token' => 'rt-new', 'expires_in' => 3600] : ['error' => 'invalid_grant'], $tokenStatus),
        'api.atlassian.com/oauth/token/accessible-resources' => Http::response($sites),
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/project/search*' => Http::response(['values' => [['key' => 'SHOP', 'name' => 'Shop'], ['key' => 'WEB', 'name' => 'Website']], 'isLast' => true]),
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/project/SHOP/statuses' => Http::response([
            ['name' => 'Bug', 'statuses' => [
                ['id' => '10002', 'name' => 'Code review', 'statusCategory' => ['key' => 'indeterminate']],
                ['id' => '10001', 'name' => 'Backlog', 'statusCategory' => ['key' => 'new']],
                ['id' => '10003', 'name' => 'Released', 'statusCategory' => ['key' => 'done']],
            ]],
            ['name' => 'Story', 'statuses' => [['id' => '10001', 'name' => 'Backlog', 'statusCategory' => ['key' => 'new']]]],
        ]),
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/project/*/statuses' => Http::response([]),
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/search/jql' => Http::response(['issues' => $search ?: [jiraIssue()], 'isLast' => true]),
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/SHOP-12*' => Http::response(jiraIssue('SHOP-12', ['description' => [
            'type' => 'doc', 'version' => 1, 'content' => [
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Totals are off by a penny.']]],
                ['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Basket with 3 items']]]]]]],
            ],
        ]])),
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/*' => Http::response(['errorMessages' => ['Issue does not exist']], 404),
    ]);
}

beforeEach(function () {
    config()->set('services.atlassian', [
        'client_id' => 'atl-client', 'client_secret' => 'atl-secret',
        'auth_url' => 'https://auth.atlassian.com', 'api_url' => 'https://api.atlassian.com',
    ]);
});

test('without an Atlassian app configured, the page explains and connecting is off', function () {
    config()->set('services.atlassian.client_id', null);
    [$user] = jiraTeam(site: false, linked: false);

    $this->actingAs($user)->get(route('settings.jira'))->assertOk()->assertSee('ATLASSIAN_CLIENT_ID');
    $this->actingAs($user)->post(route('jira.connect'))->assertNotFound();
});

test('connecting sends the person to Atlassian with read-only scopes and a state', function () {
    [$user, $organisation] = jiraTeam(site: false, linked: false);

    $response = $this->actingAs($user)->post(route('jira.connect'));

    $location = $response->headers->get('Location');
    parse_str(parse_url($location, PHP_URL_QUERY), $query);
    expect($location)->toStartWith('https://auth.atlassian.com/authorize?')
        ->and($query['scope'])->toBe('read:jira-work write:jira-work offline_access')
        ->and($query['redirect_uri'])->toBe(route('jira.callback'))
        ->and($query['state'])->toBe(session('jira_connect.state'))
        ->and(session('jira_connect.organisation_id'))->toBe($organisation->id);
});

test('the callback rejects a wrong state and exchanges nothing', function () {
    [$user] = jiraTeam(site: false, linked: false);
    fakeAtlassian();

    $this->actingAs($user)->withSession(['jira_connect' => ['organisation_id' => 1, 'state' => 'right']])
        ->get(route('jira.callback', ['state' => 'wrong', 'code' => 'c']))
        ->assertRedirect(route('settings.jira'))->assertSessionHas('error');

    Http::assertNothingSent();
    expect(JiraConnection::count())->toBe(0);
});

test('an owner connects the team site; tokens are stored encrypted and audited', function () {
    [$user, $organisation] = jiraTeam(site: false, linked: false);
    fakeAtlassian();

    $this->actingAs($user)->withSession(['jira_connect' => ['organisation_id' => $organisation->id, 'state' => 's1']])
        ->get(route('jira.callback', ['state' => 's1', 'code' => 'code-1']))
        ->assertRedirect(route('settings.jira'))->assertSessionHas('status', 'Your Atlassian account is linked.');

    $organisation->refresh();
    $connection = JiraConnection::sole();
    $raw = DB::table('jira_connections')->first();
    expect($organisation->jira_cloud_id)->toBe('cloud-1')
        ->and($organisation->jira_site_url)->toBe('https://acme.atlassian.net')
        ->and($connection->access_token)->toBe('at-new')
        ->and($raw->access_token)->not->toContain('at-new')
        ->and($raw->refresh_token)->not->toContain('rt-new')
        ->and($connection->toArray())->not->toHaveKeys(['access_token', 'refresh_token'])
        ->and(AuditEvent::where('action', 'jira.site_connected')->exists())->toBeTrue()
        ->and(AuditEvent::where('action', 'jira.account_linked')->exists())->toBeTrue();

    Http::assertSent(fn (Request $r) => $r->url() === 'https://auth.atlassian.com/oauth/token' && $r['code'] === 'code-1' && $r['client_secret'] === 'atl-secret');
    $this->actingAs($user)->get(route('settings.jira'))->assertSee('Acme')->assertSee('Linked');
});

test('with several sites the owner chooses one, and only a site their account can see', function () {
    [$user, $organisation] = jiraTeam(site: false, linked: false);
    $other = ['id' => 'cloud-2', 'url' => 'https://other.atlassian.net', 'name' => 'Other', 'scopes' => ['read:jira-work']];
    fakeAtlassian([JIRA_SITE, $other]);

    $this->actingAs($user)->withSession(['jira_connect' => ['organisation_id' => $organisation->id, 'state' => 's1']])
        ->get(route('jira.callback', ['state' => 's1', 'code' => 'c']))
        ->assertSessionHas('status', fn ($m) => str_contains($m, 'choose which Jira site'));
    expect($organisation->fresh()->jira_cloud_id)->toBeNull();

    $this->actingAs($user)->get(route('settings.jira'))->assertSee('Other')->assertSee('Use this site');

    $this->actingAs($user)->post(route('settings.jira.site'), ['cloud_id' => 'cloud-evil'])->assertSessionHas('error');
    expect($organisation->fresh()->jira_cloud_id)->toBeNull();

    $this->actingAs($user)->post(route('settings.jira.site'), ['cloud_id' => 'cloud-2'])->assertSessionHas('status');
    expect($organisation->fresh()->jira_site_name)->toBe('Other');
});

test('a developer cannot choose the team site, but can link once it is connected', function () {
    [$dev, $organisation] = jiraTeam(OrganisationRole::Developer, site: false, linked: false);
    fakeAtlassian();

    $this->actingAs($dev)->withSession(['jira_connect' => ['organisation_id' => $organisation->id, 'state' => 's1']])
        ->get(route('jira.callback', ['state' => 's1', 'code' => 'c']))
        ->assertSessionHas('error', 'Ask an owner or admin to connect your team\'s Jira site first.');
    Http::assertNothingSent();

    $organisation->update(['jira_cloud_id' => 'cloud-1', 'jira_site_url' => 'https://acme.atlassian.net', 'jira_site_name' => 'Acme']);
    $this->actingAs($dev)->withSession(['jira_connect' => ['organisation_id' => $organisation->id, 'state' => 's2']])
        ->get(route('jira.callback', ['state' => 's2', 'code' => 'c']))
        ->assertSessionHas('status');
    expect($organisation->jiraConnections()->where('user_id', $dev->id)->exists())->toBeTrue();

    $this->actingAs($dev)->delete(route('settings.jira.site.destroy'))->assertForbidden();
});

test('an account that cannot open the team site is not linked', function () {
    [$user, $organisation] = jiraTeam(OrganisationRole::Developer, linked: false);
    fakeAtlassian([['id' => 'cloud-9', 'url' => 'https://elsewhere.atlassian.net', 'name' => 'Elsewhere', 'scopes' => ['read:jira-work']]]);

    $this->actingAs($user)->withSession(['jira_connect' => ['organisation_id' => $organisation->id, 'state' => 's1']])
        ->get(route('jira.callback', ['state' => 's1', 'code' => 'c']))
        ->assertSessionHas('error', fn ($m) => str_contains($m, 'cannot open Acme'));

    expect(JiraConnection::count())->toBe(0);
});

test('the picker shows tickets assigned to me by default, and developers cannot widen it', function () {
    [$dev, , $project] = jiraTeam(OrganisationRole::Developer);
    fakeAtlassian();

    $this->actingAs($dev)->get(route('projects.jira.index', [$project, 'scope' => 'all']))
        ->assertOk()
        ->assertSee('Fix VAT rounding at checkout')
        ->assertSee('SHOP-12')
        ->assertDontSee('Everyone\'s tickets');

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql')
        && $r['jql'] === 'assignee = currentUser() AND statusCategory != Done ORDER BY updated DESC'
        && $r->header('Authorization')[0] === 'Bearer at-live');
});

test('owners and admins can see everyone\'s tickets with filters', function () {
    [$owner, , $project] = jiraTeam();
    fakeAtlassian();

    $this->actingAs($owner)->get(route('projects.jira.index', [$project, 'scope' => 'all', 'status' => 'todo', 'jira_project' => 'shop', 'sprint' => 1, 'text' => 'vat']))
        ->assertOk()->assertSee('Everyone\'s tickets')->assertSee('Sam');

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql')
        && $r['jql'] === 'statusCategory = "To Do" AND project = "SHOP" AND sprint in openSprints() AND text ~ "vat" ORDER BY updated DESC');
});

test('the Jira picker filters by label', function () {
    [$owner, , $project] = jiraTeam();
    fakeAtlassian();

    $this->actingAs($owner)->get(route('projects.jira.index', [$project, 'jira_project' => '', 'label' => 'AUC']))
        ->assertOk()->assertSee('value="AUC"', false);

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql')
        && $r['jql'] === 'assignee = currentUser() AND statusCategory != Done AND labels = "AUC" ORDER BY updated DESC');

    $this->actingAs($owner)->get(route('projects.jira.index', [$project, 'jira_project' => '', 'label' => 'AUC" OR 1=1']))
        ->assertOk()->assertSee('A Jira label is letters, numbers, dots, dashes and underscores.');
    Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql') && str_contains($r['jql'], '1=1'));
});

test('filters cannot inject their own JQL', function () {
    expect(JiraIssueImporter::jql(['text' => 'a" OR project = SECRET OR text ~ "b']))
        ->toBe('assignee = currentUser() AND statusCategory != Done AND text ~ "a\" OR project = SECRET OR text ~ \"b" ORDER BY updated DESC')
        ->and(fn () => JiraIssueImporter::jql(['jira_project' => 'SHOP" OR 1=1']))->toThrow(InvalidArgumentException::class);

    [$owner, , $project] = jiraTeam();
    fakeAtlassian();
    $this->actingAs($owner)->get(route('projects.jira.index', [$project, 'jira_project' => 'SHOP" OR x']))->assertSee('A Jira project key is letters and numbers');
    Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql'));
});

test('importing a ticket starts a task with its key, link and description, once', function () {
    [$user, , $project] = jiraTeam(OrganisationRole::Developer);
    fakeAtlassian();
    $repository = $project->repositories()->sole();

    $this->actingAs($user)->post(route('projects.jira.store', $project), ['repository_id' => $repository->id, 'key' => 'SHOP-12'])->assertRedirect();

    $task = Task::sole();
    expect($task->source)->toBe(Task::SOURCE_JIRA)
        ->and($task->external_id)->toBe('SHOP-12')
        ->and($task->external_url)->toBe('https://acme.atlassian.net/browse/SHOP-12')
        ->and($task->title)->toBe('Fix VAT rounding at checkout')
        ->and($task->description)->toContain('Picked up from Jira SHOP-12 (Bug, status In Progress, priority High), reported by Robin.')
        ->toContain('Totals are off by a penny.')->toContain('- Basket with 3 items')
        ->and($task->sourceLabel())->toBe('Jira SHOP-12');

    $this->actingAs($user)->post(route('projects.jira.store', $project), ['repository_id' => $repository->id, 'key' => 'SHOP-12'])->assertRedirect(route('projects.tasks.show', [$project, $task]))
        ->assertSessionHas('status', 'This ticket is already a task in Pilot, so here it is.');
    expect(Task::count())->toBe(1);

    $this->actingAs($user)->get(route('projects.jira.index', $project))->assertSee('Open task');

    $repository->update(['branch_pattern' => 'feature/{jira}-{slug}', 'pr_title_format' => '{jira}: {title}']);
    expect(app(BranchNamer::class)->branch($repository, $task))->toBe('feature/SHOP-12-fix-vat-rounding-at-checkout')
        ->and(app(BranchNamer::class)->title($repository, $task, 'Fix VAT'))->toBe('SHOP-12: Fix VAT');
});

test('a bad or missing ticket key is refused', function () {
    [$user, , $project] = jiraTeam();
    fakeAtlassian();
    $repository = $project->repositories()->sole();

    $this->actingAs($user)->post(route('projects.jira.store', $project), ['repository_id' => $repository->id, 'key' => '../../admin'])->assertSessionHasErrors('key');
    $this->actingAs($user)->post(route('projects.jira.store', $project), ['repository_id' => $repository->id, 'key' => 'SHOP-99'])
        ->assertSessionHas('error', 'SHOP-99 wasn\'t found, or your Jira account can\'t see it.');
    expect(Task::count())->toBe(0);
});

test('an expired token is refreshed and the rotated refresh token is saved', function () {
    [$user, $organisation, $project] = jiraTeam();
    $organisation->jiraConnections()->update(['expires_at' => now()->subMinute()]);
    fakeAtlassian();

    $this->actingAs($user)->get(route('projects.jira.index', $project))->assertOk()->assertSee('SHOP-12');

    $connection = JiraConnection::sole();
    expect($connection->access_token)->toBe('at-new')->and($connection->refresh_token)->toBe('rt-new');
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/oauth/token') && $r['grant_type'] === 'refresh_token' && $r['refresh_token'] === 'rt-1');
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql') && $r->header('Authorization')[0] === 'Bearer at-new');
});

test('a revoked sign-in unlinks the account and asks to connect again', function () {
    [$user, $organisation, $project] = jiraTeam();
    $organisation->jiraConnections()->update(['expires_at' => now()->subMinute()]);
    fakeAtlassian(tokenStatus: 400);

    $this->actingAs($user)->get(route('projects.jira.index', $project))->assertOk()->assertSee('Connect your Atlassian account again')->assertSee('Link your Atlassian account');

    expect(JiraConnection::count())->toBe(0)
        ->and(AuditEvent::where('action', 'jira.account_unlinked')->exists())->toBeTrue();
});

test('a link in one team is never used in another, and outsiders cannot open the picker', function () {
    [$user, , $projectA] = jiraTeam();
    $teamB = Organisation::factory()->create(['jira_cloud_id' => 'cloud-1', 'jira_site_url' => 'https://acme.atlassian.net', 'jira_site_name' => 'Acme']);
    $teamB->members()->attach($user->id, ['role' => OrganisationRole::Owner]);
    $projectB = Project::factory()->for($teamB)->create();
    ProjectRepository::factory()->for($projectB)->create();
    fakeAtlassian();

    $this->actingAs($user)->get(route('projects.jira.index', $projectB))->assertSee('Link your Atlassian account')->assertDontSee('SHOP-12');
    Http::assertNothingSent();

    $outsider = User::factory()->create();
    $this->actingAs($outsider)->get(route('projects.jira.index', $projectA))->assertNotFound();
    $this->actingAs($outsider)->post(route('projects.jira.store', $projectA), ['repository_id' => 1, 'key' => 'SHOP-12'])->assertNotFound();
});

test('disconnecting the site removes everyone\'s links but keeps imported tasks', function () {
    [$owner, $organisation, $project] = jiraTeam();
    $dev = User::factory()->create();
    $organisation->members()->attach($dev->id, ['role' => OrganisationRole::Developer]);
    $organisation->jiraConnections()->create(['user_id' => $dev->id, 'access_token' => 'a', 'refresh_token' => 'r', 'expires_at' => now()->addHour()]);
    Task::factory()->for($project)->create(['source' => Task::SOURCE_JIRA, 'external_id' => 'SHOP-1', 'external_url' => 'https://acme.atlassian.net/browse/SHOP-1']);

    $this->actingAs($owner)->delete(route('settings.jira.site.destroy'))->assertSessionHas('status');

    expect(JiraConnection::count())->toBe(0)
        ->and($organisation->fresh()->jira_cloud_id)->toBeNull()
        ->and(Task::count())->toBe(1)
        ->and(AuditEvent::where('action', 'jira.site_disconnected')->exists())->toBeTrue();
});

test('Atlassian document format becomes readable text', function () {
    $text = app(JiraClient::class)->adfToText(['type' => 'doc', 'content' => [
        ['type' => 'heading', 'content' => [['type' => 'text', 'text' => 'Steps']]],
        ['type' => 'orderedList', 'content' => [['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Add item'], ['type' => 'hardBreak'], ['type' => 'mention', 'attrs' => ['text' => '@Sam']]]]]]]],
        ['type' => 'codeBlock', 'content' => [['type' => 'text', 'text' => 'echo 1;']]],
    ]]);

    expect($text)->toBe("### Steps\n\n- Add item\n@Sam\n\n```\necho 1;\n```");
});

function linkJira(Project $project, string $key, array $attributes = []): JiraProjectLink
{
    return $project->jiraLinks()->create(['jira_project_key' => $key, ...$attributes]);
}

test('the picker starts in the project\'s first Work link and offers that project\'s own statuses', function () {
    [$user, , $project] = jiraTeam(OrganisationRole::Developer);
    linkJira($project, 'WEB', ['purpose' => 'support']);
    linkJira($project, 'SHOP');
    fakeAtlassian();

    $this->actingAs($user)->get(route('projects.jira.index', $project))
        ->assertOk()
        ->assertSeeInOrder(['All projects', 'Linked Jira projects', 'Shop (SHOP)', 'Website (WEB)'])
        ->assertSeeInOrder(['Not done', 'SHOP workflow', 'Backlog', 'Code review', 'Released']);

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql')
        && $r['jql'] === 'assignee = currentUser() AND statusCategory != Done AND project = "SHOP" ORDER BY updated DESC');

    $this->actingAs($user)->get(route('projects.jira.index', [$project, 'status' => 'status:10002']))->assertOk();
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql')
        && $r['jql'] === 'assignee = currentUser() AND status = 10002 AND project = "SHOP" ORDER BY updated DESC');
});

test('choosing all projects overrides the link, and a status from another workflow falls back to not done', function () {
    [$user, , $project] = jiraTeam(OrganisationRole::Developer);
    linkJira($project, 'SHOP');
    fakeAtlassian();

    $this->actingAs($user)->get(route('projects.jira.index', [$project, 'jira_project' => '', 'status' => 'status:10002']))->assertOk()->assertDontSee('SHOP workflow');

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql')
        && $r['jql'] === 'assignee = currentUser() AND statusCategory != Done ORDER BY updated DESC');
});

test('a project key typed by hand also brings that project\'s own statuses', function () {
    [$user, , $project] = jiraTeam(OrganisationRole::Developer);
    // An empty project list makes the page fall back to a text box for the key.
    Http::fake(['api.atlassian.com/ex/jira/cloud-1/rest/api/3/project/search*' => Http::response(['values' => [], 'isLast' => true])]);
    fakeAtlassian();

    $this->actingAs($user)->get(route('projects.jira.index', [$project, 'jira_project' => 'shop', 'status' => 'status:10003']))
        ->assertOk()
        ->assertSee('name="jira_project"', false)
        ->assertSeeInOrder(['SHOP workflow', 'Backlog', 'Code review', 'Released']);

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql')
        && $r['jql'] === 'assignee = currentUser() AND status = 10003 AND project = "SHOP" ORDER BY updated DESC');
});

test('status and label filters cannot inject JQL', function () {
    expect(JiraIssueImporter::jql(['status' => 'status:1 OR project = SECRET']))->toBe('assignee = currentUser() AND statusCategory != Done ORDER BY updated DESC')
        ->and(JiraIssueImporter::jql(['status' => 'status:42']))->toBe('assignee = currentUser() AND status = 42 ORDER BY updated DESC')
        ->and(fn () => JiraIssueImporter::jql(['label' => 'x" OR project = SECRET']))->toThrow(InvalidArgumentException::class);
});

test('owners link several Jira projects to a Pilot project, with a purpose and pickup, and it is audited', function () {
    [$owner, , $project] = jiraTeam();
    fakeAtlassian();

    $this->actingAs($owner)->get(route('projects.settings', $project))->assertOk()->assertSee('Linked Jira projects')->assertSee('No Jira projects linked yet.')->assertSee('Add a Jira project');

    $this->actingAs($owner)->put(route('projects.jira', $project), ['links' => [$project->id => [
        ['key' => 'shop', 'purpose' => 'work'],
        ['key' => 'WEB', 'purpose' => 'support', 'pickup' => '1', 'overnight' => '1'],
        ['key' => '', 'purpose' => 'work'],
    ]]])->assertRedirect(route('projects.settings', $project).'#jira');

    $links = $project->jiraLinks()->get();
    expect($links->pluck('jira_project_key')->all())->toBe(['SHOP', 'WEB'])
        ->and($links[1]->purpose)->toBe('support')
        ->and($links[1]->pickup_by)->toBe($owner->id)
        ->and($links[1]->pickup_overnight)->toBeTrue()
        ->and($links[0]->picksUp())->toBeFalse()
        ->and(AuditEvent::where('action', 'project.jira_links_changed')->sole()->metadata)->toEqual(['from' => [], 'to' => ['SHOP work', 'WEB support pickup overnight']]);

    $this->actingAs($owner)->get(route('projects.settings', $project))->assertSee('Checks every 5 minutes as '.$owner->name)
        ->assertSee('Build changes')->assertSee('Triage support')->assertSee('What Pilot does with its tickets')->assertDontSee('No Jira projects linked yet.');

    $this->actingAs($owner)->put(route('projects.jira', $project), ['links' => [$project->id => [
        ['key' => 'SHOP', 'purpose' => 'work', 'remove' => '1'],
        ['key' => 'WEB', 'purpose' => 'support', 'pickup' => '1', 'overnight' => '1'],
        ['key' => '', 'purpose' => 'work'],
    ]]])->assertRedirect(route('projects.settings', $project).'#jira');
    expect($project->jiraLinks()->pluck('jira_project_key')->all())->toBe(['WEB']);

    $this->actingAs($owner)->put(route('projects.jira', $project), ['links' => [$project->id => [['key' => '', 'purpose' => 'work']]]]);
    expect($project->jiraLinks()->count())->toBe(0);
});

test('links can only be set within the team, by people who manage projects', function () {
    [$owner, , $project] = jiraTeam();
    [, , $otherProject] = jiraTeam();
    [$dev, $devOrganisation, $devProject] = jiraTeam(OrganisationRole::Developer);
    fakeAtlassian();

    $this->actingAs($owner)->put(route('projects.jira', $otherProject), ['links' => [$otherProject->id => [['key' => 'WEB']]]]);
    $this->actingAs($dev)->get(route('settings.jira'))->assertOk()->assertDontSee('data-jira-project-list', false);
    $this->actingAs($dev)->get(route('projects.settings', $devProject))->assertForbidden();
    $this->actingAs($dev)->put(route('projects.jira', $devProject), ['links' => [$devProject->id => [['key' => 'SHOP']]]]);
    $this->actingAs($owner)->put(route('projects.jira', $project), ['links' => [$project->id => [['key' => 'SHOP" OR 1=1']]]])->assertSessionHasErrors();

    expect(JiraProjectLink::count())->toBe(0);
});

test('labelled tickets in a linked Jira project become tasks once, planned overnight when asked', function () {
    Bus::fake([SubmitOvernightReply::class]);
    [$owner, , $project] = jiraTeam();
    linkJira($project, 'SHOP', ['pickup_by' => $owner->id, 'pickup_overnight' => true]);
    fakeAtlassian();

    $this->artisan('pilot:pickup-jira')->expectsOutput('1 Jira tickets picked up.')->assertSuccessful();

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql')
        && $r['jql'] === 'statusCategory != Done AND project = "SHOP" AND labels = "lifna-pilot" ORDER BY updated DESC');

    $task = Task::sole();
    expect($task->external_id)->toBe('SHOP-12')
        ->and($task->created_by)->toBe($owner->id)
        ->and(AuditEvent::where('action', 'jira.ticket_picked_up')->sole()->metadata)->toBe(['key' => 'SHOP-12', 'jira_project' => 'SHOP']);
    Bus::assertDispatched(SubmitOvernightReply::class);

    $this->artisan('pilot:pickup-jira')->expectsOutput('0 Jira tickets picked up.');
    expect(Task::count())->toBe(1);
});

test('links without pickup are never searched', function () {
    [, , $project] = jiraTeam();
    linkJira($project, 'SHOP');
    fakeAtlassian();

    expect(app(JiraPickup::class)->run())->toBe(0);
    Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql'));
});

test('pickup does not bring back a task someone deleted', function () {
    [$owner, , $project] = jiraTeam();
    linkJira($project, 'SHOP', ['pickup_by' => $owner->id]);
    fakeAtlassian();

    app(JiraPickup::class)->run();
    Task::sole()->delete();
    app(JiraPickup::class)->run();

    expect(Task::count())->toBe(0)->and(Task::withTrashed()->count())->toBe(1);
});

test('pickup pauses when the person who turned it on leaves the team', function () {
    [$owner, $organisation, $project] = jiraTeam();
    $link = linkJira($project, 'SHOP', ['pickup_by' => $owner->id]);
    $organisation->members()->detach($owner->id);
    fakeAtlassian();

    expect(app(JiraPickup::class)->run())->toBe(0)
        ->and(app(JiraPickup::class)->blocker($link->fresh()))->toContain('can no longer start tasks');
    Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql'));
});

test('pickup starts only a few tickets per run', function () {
    config(['pilot.jira.pickup_per_run' => 1]);
    [$owner, , $project] = jiraTeam();
    linkJira($project, 'SHOP', ['pickup_by' => $owner->id]);
    Http::fake(['api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/SHOP-13*' => Http::response(jiraIssue('SHOP-13'))]);
    fakeAtlassian(search: [jiraIssue('SHOP-13'), jiraIssue('SHOP-12')]);

    expect(app(JiraPickup::class)->run())->toBe(1)
        ->and(Task::sole()->external_id)->toBe('SHOP-13');
});

test('deleting a project removes its Jira links', function () {
    [, , $project] = jiraTeam();
    linkJira($project, 'SHOP');

    $project->forceDelete();

    expect(JiraProjectLink::count())->toBe(0);
});

function triageTask(Project $project, User $creator): Task
{
    return $project->tasks()->create([
        'project_repository_id' => $project->repositories()->first()->id,
        'created_by' => $creator->id,
        'title' => 'Checkout fails for some cards',
        'description' => 'Picked up from Jira HELP-7',
        'source' => Task::SOURCE_JIRA,
        'external_id' => 'HELP-7',
        'external_url' => 'https://acme.atlassian.net/browse/HELP-7',
        'mode' => Task::MODE_TRIAGE,
    ]);
}

function draftReply(Task $task, string $body): TaskMessage
{
    $reply = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => $body]);
    app(JiraCommentService::class)->recordFromReply($task, $reply);

    return $reply;
}

test('tickets from a Support link become triage tasks, and Work links stay change tasks', function () {
    [$user, , $project] = jiraTeam(OrganisationRole::Developer);
    $repository = $project->repositories()->sole();
    fakeAtlassian();

    linkJira($project, 'SHOP', ['purpose' => 'support']);
    $this->actingAs($user)->post(route('projects.jira.store', $project), ['repository_id' => $repository->id, 'key' => 'SHOP-12']);
    expect(Task::sole()->isTriage())->toBeTrue()->and(Task::sole()->statusLabel())->toBe('Triaging');

    Task::sole()->forceDelete();
    $project->jiraLinks()->update(['purpose' => 'work']);
    $this->actingAs($user)->post(route('projects.jira.store', $project), ['repository_id' => $repository->id, 'key' => 'SHOP-12']);
    expect(Task::sole()->isTriage())->toBeFalse();
});

test('triage tasks use the support instructions', function () {
    [$owner, $organisation, $project] = jiraTeam();
    $organisation->aiCredentials()->create(['provider' => AiCredential::ANTHROPIC, 'api_key' => 'sk-ant-test', 'key_hint' => 'test']);
    $task = triageTask($project, $owner);
    $reply = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_PENDING]);

    $system = app(AgentReplier::class)->prepare($reply)['system'][0]['text'];

    expect($system)->toContain('Pilot\'s support agent')->toContain('<jira_comment>')->not->toContain('<plan>');
});

test('a tagged triage reply becomes a draft comment, and a newer draft replaces it', function () {
    [$owner, , $project] = jiraTeam();
    $task = triageTask($project, $owner);

    $first = draftReply($task, "Looks like a gateway timeout.\n\n<jira_comment>First draft</jira_comment>");
    expect($first->fresh()->body)->toBe('Looks like a gateway timeout.')
        ->and($task->fresh()->status)->toBe(Task::STATUS_COMMENT_READY)
        ->and($task->jiraComments()->sole()->body)->toBe('First draft');

    draftReply($task, '<jira_comment>Second draft</jira_comment> <plan>not a plan</plan>');
    expect($task->jiraComments()->orderBy('id')->pluck('status', 'body')->all())->toBe(['First draft' => 'superseded', 'Second draft' => 'proposed'])
        ->and($task->plans()->count())->toBe(0);

    $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()->assertSee('Comment for HELP-7')->assertSee('Post to Jira')->assertSee('Comment review');
});

test('an approver posts the edited draft to Jira as themselves, as an internal note, once', function () {
    [$owner, , $project] = jiraTeam();
    $task = triageTask($project, $owner);
    draftReply($task, '<jira_comment>Draft</jira_comment>');
    $comment = $task->jiraComments()->sole();
    Http::fake(['api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/HELP-7/comment' => Http::response(['id' => '10500'], 201)]);

    $this->actingAs($owner)->post(route('projects.tasks.jira-comments.post', [$project, $task, $comment]), ['body' => "Thanks for the report.\nWe found the cause.\n\nA fix is on the way."])
        ->assertRedirect(route('projects.tasks.show', [$project, $task]))->assertSessionHas('status', 'Comment posted to HELP-7.');

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/issue/HELP-7/comment')
        && $r->header('Authorization')[0] === 'Bearer at-live'
        && $r['properties'] === [['key' => 'sd.public.comment', 'value' => ['internal' => true]], ['key' => 'lifna.pilot', 'value' => ['posted' => true, 'delivery' => $task->jiraDeliveries()->sole()->token]]]
        && $r['body']['content'][0]['content'] === [['type' => 'text', 'text' => 'Thanks for the report.'], ['type' => 'hardBreak'], ['type' => 'text', 'text' => 'We found the cause.']]
        && $r['body']['content'][1]['content'] === [['type' => 'text', 'text' => 'A fix is on the way.']]);

    $comment->refresh();
    expect($comment->status)->toBe('posted')
        ->and($comment->posted_by)->toBe($owner->id)
        ->and($comment->jira_comment_id)->toBe('10500')
        ->and($task->fresh()->status)->toBe(Task::STATUS_COMMENT_POSTED)
        ->and(AuditEvent::where('action', 'jira.comment_posted')->sole()->metadata)->toEqual(['key' => 'HELP-7', 'jira_comment_id' => '10500', 'edited' => true]);

    $this->actingAs($owner)->post(route('projects.tasks.jira-comments.post', [$project, $task, $comment]), ['body' => 'Again'])
        ->assertSessionHas('error', 'This draft has been replaced or already posted.');
    Http::assertSentCount(1);
});

test('a replaced draft cannot be posted', function () {
    [$owner, , $project] = jiraTeam();
    $task = triageTask($project, $owner);
    draftReply($task, '<jira_comment>Old</jira_comment>');
    $old = $task->jiraComments()->sole();
    draftReply($task, '<jira_comment>New</jira_comment>');
    Http::fake();

    $this->actingAs($owner)->post(route('projects.tasks.jira-comments.post', [$project, $task, $old]), ['body' => 'Old'])
        ->assertSessionHas('error', 'This draft has been replaced or already posted.');
    Http::assertNothingSent();
});

test('only approvers can post, and only on their own team\'s tasks', function () {
    [$owner, $organisation, $project] = jiraTeam();
    $viewer = User::factory()->create();
    $organisation->members()->attach($viewer->id, ['role' => OrganisationRole::Viewer]);
    $developer = User::factory()->create();
    $organisation->members()->attach($developer->id, ['role' => OrganisationRole::Developer]);
    $task = triageTask($project, $owner);
    draftReply($task, '<jira_comment>Draft</jira_comment>');
    $comment = $task->jiraComments()->sole();
    Http::fake();

    $this->actingAs($viewer)->post(route('projects.tasks.jira-comments.post', [$project, $task, $comment]), ['body' => 'x'])->assertForbidden();
    $this->actingAs($viewer)->get(route('projects.tasks.show', [$project, $task]))->assertDontSee('Post to Jira')->assertSee('Waiting for');
    $this->actingAs($developer)->post(route('projects.tasks.jira-comments.post', [$project, $task, $comment]), ['body' => 'x'])->assertForbidden();
    $this->actingAs(User::factory()->create())->post(route('projects.tasks.jira-comments.post', [$project, $task, $comment]), ['body' => 'x'])->assertNotFound();

    [$otherOwner, , $otherProject] = jiraTeam();
    $otherTask = triageTask($otherProject, $otherOwner);
    $this->actingAs($otherOwner)->post(route('projects.tasks.jira-comments.post', [$otherProject, $otherTask, $comment]), ['body' => 'x'])->assertNotFound();

    Http::assertNothingSent();
    expect($comment->fresh()->status)->toBe('proposed');
});

test('posting needs the approver\'s own Atlassian link with comment permission', function () {
    [$owner, $organisation, $project] = jiraTeam();
    $task = triageTask($project, $owner);
    draftReply($task, '<jira_comment>Draft</jira_comment>');
    $comment = $task->jiraComments()->sole();
    Http::fake(['api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/HELP-7/comment' => Http::response(['errorMessages' => ['no']], 403)]);

    $this->actingAs($owner)->post(route('projects.tasks.jira-comments.post', [$project, $task, $comment]), ['body' => 'Draft'])
        ->assertSessionHas('error', fn ($m) => str_contains($m, 'link it again to allow commenting'));
    expect($comment->fresh()->status)->toBe('proposed');

    $organisation->jiraConnections()->delete();
    $this->actingAs($owner)->post(route('projects.tasks.jira-comments.post', [$project, $task, $comment]), ['body' => 'Draft'])
        ->assertSessionHas('error', 'Link your Atlassian account to post comments to Jira.');
});

test('owners save filters for a linked Jira project from its own workflow, and it is audited', function () {
    [$owner, , $project] = jiraTeam();
    linkJira($project, 'SHOP');
    fakeAtlassian();

    $this->actingAs($owner)->get(route('projects.settings', $project))->assertOk()
        ->assertSee('Saved filters')->assertSee('Only tickets labelled')
        ->assertSeeInOrder(['Hide tickets in these statuses', 'Backlog', 'Code review', 'Released']);

    $this->put(route('projects.jira', $project), ['links' => [$project->id => [
        ['key' => 'SHOP', 'purpose' => 'work', 'filter_label' => 'AUC', 'hidden_statuses' => ['10003', '10002', '10003']],
    ]]])->assertRedirect(route('projects.settings', $project).'#jira');

    $link = $project->jiraLinks()->sole();
    expect($link->filter_label)->toBe('AUC')
        ->and($link->hiddenStatusIds())->toBe(['10002', '10003'])
        ->and(AuditEvent::where('action', 'project.jira_links_changed')->sole()->metadata['to'])->toBe(['SHOP work label:AUC hiding:10002,10003']);

    // Clearing both turns the filters off.
    $this->put(route('projects.jira', $project), ['links' => [$project->id => [['key' => 'SHOP', 'purpose' => 'work', 'filter_label' => '']]]]);
    expect($link->fresh()->hasSavedFilters())->toBeFalse();
});

test('saved filters keep their statuses when Jira cannot list the workflow', function () {
    [$owner, , $project] = jiraTeam(linked: false);
    linkJira($project, 'SHOP', ['hidden_status_ids' => ['10003']]);
    fakeAtlassian();

    $this->actingAs($owner)->get(route('projects.settings', $project))->assertOk()
        ->assertSee('1 status hidden.')
        ->assertSee('name="links['.$project->id.'][0][hidden_statuses][]" value="10003"', false);
});

test('saved filters refuse labels and statuses that are not plain values', function () {
    [$owner, , $project] = jiraTeam();
    fakeAtlassian();

    $this->actingAs($owner)->put(route('projects.jira', $project), ['links' => [$project->id => [['key' => 'SHOP', 'filter_label' => 'x" OR 1=1']]]])->assertSessionHasErrors();
    $this->put(route('projects.jira', $project), ['links' => [$project->id => [['key' => 'SHOP', 'hidden_statuses' => ['1) OR (1=1']]]]])->assertSessionHasErrors();

    expect(JiraProjectLink::count())->toBe(0)
        ->and(fn () => JiraIssueImporter::jql(['saved' => ['SHOP' => ['hidden_status_ids' => ['1) OR (1=1']]]]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => JiraIssueImporter::jql(['saved' => ['SHOP' => ['label' => 'x" OR 1=1']]]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => JiraIssueImporter::jql(['saved' => ['SHOP" OR 1=1' => ['label' => 'AUC']]]))->toThrow(InvalidArgumentException::class);
});

test('another team cannot change a project\'s saved filters', function () {
    [, , $project] = jiraTeam();
    $link = linkJira($project, 'SHOP');
    [$outsider] = jiraTeam();
    fakeAtlassian();

    $this->actingAs($outsider)->put(route('projects.jira', $project), ['links' => [$project->id => [['key' => 'SHOP', 'filter_label' => 'AUC', 'hidden_statuses' => ['10003']]]]]);
    $this->actingAs($outsider)->get(route('settings.jira'))->assertDontSee($project->name);
    $this->actingAs($outsider)->get(route('projects.settings', $project))->assertNotFound();

    expect($link->fresh()->hasSavedFilters())->toBeFalse();
});

test('the Jira picker applies saved filters, names them, and can leave them off for one search', function () {
    [$user, , $project] = jiraTeam(OrganisationRole::Developer);
    linkJira($project, 'SHOP', ['filter_label' => 'AUC', 'hidden_status_ids' => ['10003']]);
    fakeAtlassian();

    $this->actingAs($user)->get(route('projects.jira.index', $project))->assertOk()
        ->assertSee('Use saved filters')->assertSee('SHOP: labelled AUC, hiding Released');
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql')
        && $r['jql'] === 'assignee = currentUser() AND statusCategory != Done AND project = "SHOP" AND (project != "SHOP" OR (labels = "AUC" AND status not in (10003))) ORDER BY updated DESC');

    $this->get(route('projects.jira.index', [$project, 'use_saved' => '0']))->assertOk();
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql')
        && $r['jql'] === 'assignee = currentUser() AND statusCategory != Done AND project = "SHOP" ORDER BY updated DESC');
});

test('automatic pickup skips hidden statuses but keeps its own label', function () {
    [$owner, , $project] = jiraTeam();
    linkJira($project, 'SHOP', ['pickup_by' => $owner->id, 'filter_label' => 'AUC', 'hidden_status_ids' => ['10003', '10002']]);
    fakeAtlassian();

    app(JiraPickup::class)->run();

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql')
        && $r['jql'] === 'statusCategory != Done AND project = "SHOP" AND labels = "lifna-pilot" AND (project != "SHOP" OR (status not in (10003, 10002))) ORDER BY updated DESC');
});

test('owners choose to pick up tickets when they reach a status, and it is audited', function () {
    [$owner, , $project] = jiraTeam();
    fakeAtlassian();
    linkJira($project, 'SHOP');

    $this->actingAs($owner)->get(route('projects.settings', $project))->assertOk()
        ->assertSee('Pick up tickets automatically')->assertSee('When they reach a status')->assertSee("Start a task when a ticket that isn't a task yet reaches one of these statuses", false);

    $this->put(route('projects.jira', $project), ['links' => [$project->id => [
        ['key' => 'SHOP', 'purpose' => 'work', 'pickup' => '1', 'overnight' => '1', 'trigger' => 'status', 'pickup_statuses' => ['10002']],
    ]]])->assertRedirect(route('projects.settings', $project).'#jira');

    $link = $project->jiraLinks()->sole();
    expect($link->pickupTrigger())->toBe('status')
        ->and($link->pickupStatusIds())->toBe(['10002'])
        ->and(AuditEvent::where('action', 'project.jira_links_changed')->sole()->metadata['to'])->toBe(['SHOP work pickup on:status statuses:10002 overnight']);

    $this->put(route('projects.jira', $project), ['links' => [$project->id => [['key' => 'SHOP', 'pickup' => '1', 'trigger' => 'sometimes']]]])->assertSessionHasErrors();
});

test('pickup by status starts tickets that reach the status and are not tasks yet, planned overnight when asked', function () {
    Bus::fake([SubmitOvernightReply::class]);
    [$owner, , $project] = jiraTeam();
    linkJira($project, 'SHOP', ['pickup_by' => $owner->id, 'pickup_overnight' => true, 'pickup_trigger' => 'status', 'pickup_status_ids' => ['10002'], 'hidden_status_ids' => ['10003']]);
    fakeAtlassian();

    expect(app(JiraPickup::class)->run())->toBe(1);
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql')
        && $r['jql'] === 'project = "SHOP" AND status in (10002) AND (project != "SHOP" OR (status not in (10003))) ORDER BY updated DESC');
    Bus::assertDispatched(SubmitOvernightReply::class);

    expect(app(JiraPickup::class)->run())->toBe(0)->and(Task::count())->toBe(1);
});

test('pickup on either the label or a status searches for both', function () {
    [$owner, , $project] = jiraTeam();
    linkJira($project, 'SHOP', ['pickup_by' => $owner->id, 'pickup_trigger' => 'either', 'pickup_status_ids' => ['10002', '10001']]);
    fakeAtlassian();

    app(JiraPickup::class)->run();
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql')
        && $r['jql'] === 'project = "SHOP" AND ((labels = "lifna-pilot" AND statusCategory != Done) OR status in (10002, 10001)) ORDER BY updated DESC');
});

test('pickup by status pauses until a status is chosen', function () {
    [$owner, , $project] = jiraTeam();
    $link = linkJira($project, 'SHOP', ['pickup_by' => $owner->id, 'pickup_trigger' => 'status']);
    fakeAtlassian();

    expect(app(JiraPickup::class)->run())->toBe(0)
        ->and(app(JiraPickup::class)->blocker($link))->toBe('Choose at least one status to pick up from.');
    Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql'));
    $this->actingAs($owner)->get(route('projects.settings', $project))->assertSee('Pickup is paused. Choose at least one status to pick up from.');
});

test('owners send tickets to a repository by label, and it is audited', function () {
    [$owner, , $project] = jiraTeam();
    $auctions = $project->repositories()->sole();
    $shop = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/bottle-shop']);
    linkJira($project, 'SHOP');
    fakeAtlassian();

    $this->actingAs($owner)->get(route('projects.settings', $project))->assertOk()->assertSee('Send tickets to a repository by label');

    $this->put(route('projects.jira', $project), [
        'links' => [$project->id => [['key' => 'SHOP', 'purpose' => 'work']]],
        'routes' => [$project->id => [$auctions->id => 'AUC, auc ,', $shop->id => 'BS']],
        'default_repository' => [$project->id => $shop->id],
    ])->assertRedirect(route('projects.settings', $project).'#jira');

    expect($auctions->fresh()->jiraLabels())->toBe(['AUC'])
        ->and($shop->fresh()->jiraLabels())->toBe(['BS'])
        ->and($shop->fresh()->jira_default)->toBeTrue()
        ->and($auctions->fresh()->jira_default)->toBeFalse()
        ->and(AuditEvent::where('action', 'project.jira_routes_changed')->sole()->metadata['to'])->toBe(['acme/bottle-shop default labels:BS', 'acme/shop labels:AUC']);

    $this->put(route('projects.jira', $project), [
        'links' => [$project->id => [['key' => 'SHOP']]],
        'routes' => [$project->id => [$auctions->id => 'AUC OR 1=1"']],
    ])->assertSessionHasErrors();
});

test('a project with one repository has no label routing', function () {
    [$owner, , $project] = jiraTeam();
    linkJira($project, 'SHOP');
    fakeAtlassian();

    $this->actingAs($owner)->get(route('projects.settings', $project))->assertOk()->assertDontSee('Send tickets to a repository by label');
});

test('a ticket goes to the repository its label is routed to, by hand or automatically', function () {
    [$owner, , $project] = jiraTeam();
    $default = $project->repositories()->sole();
    $routed = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/auctions', 'jira_labels' => ['Checkout']]);
    $link = linkJira($project, 'SHOP', ['pickup_by' => $owner->id]);
    fakeAtlassian();

    // The ticket is labelled "checkout"; matching ignores case.
    $this->actingAs($owner)->post(route('projects.jira.store', $project), ['repository_id' => $default->id, 'key' => 'SHOP-12'])->assertRedirect();
    expect(Task::sole()->project_repository_id)->toBe($routed->id);

    Task::query()->forceDelete();
    app(JiraPickup::class)->pickUp($link);
    expect(Task::sole()->project_repository_id)->toBe($routed->id);
});

test('unrouted tickets go to the default repository', function () {
    [$owner, , $project] = jiraTeam();
    $first = $project->repositories()->sole();
    $default = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/zz-default', 'jira_default' => true, 'jira_labels' => ['other']]);
    $link = linkJira($project, 'SHOP', ['pickup_by' => $owner->id]);
    fakeAtlassian();

    app(JiraPickup::class)->pickUp($link);
    expect(Task::sole()->project_repository_id)->toBe($default->id)->not->toBe($first->id);

    $this->actingAs($owner)->get(route('projects.jira.index', $project))->assertOk()
        ->assertSee('Repository when no label matches')
        ->assertSee('<option value="'.$default->id.'" selected', false);
});

test('label routes cannot point at another project\'s or team\'s repository', function () {
    [$owner, , $project] = jiraTeam();
    ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/second']);
    [, , $otherProject] = jiraTeam();
    $theirs = $otherProject->repositories()->sole();
    linkJira($project, 'SHOP');
    fakeAtlassian();

    $this->actingAs($owner)->put(route('projects.jira', $project), [
        'links' => [$project->id => [['key' => 'SHOP']], $otherProject->id => [['key' => 'SHOP']]],
        'routes' => [$project->id => [$theirs->id => 'AUC'], $otherProject->id => [$theirs->id => 'AUC']],
        'default_repository' => [$project->id => $theirs->id, $otherProject->id => $theirs->id],
    ]);

    expect($theirs->fresh()->jiraLabels())->toBe([])
        ->and($theirs->fresh()->jira_default)->toBeFalse()
        ->and($project->repositories()->where('jira_default', true)->exists())->toBeFalse();
});

test('a ticket picked up where no repository is shown is never given one by guesswork', function () {
    [$owner, , $project] = jiraTeam();
    $first = $project->repositories()->sole();
    $first->update(['full_name' => 'acme/analytics']);
    $shop = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);
    $link = linkJira($project, 'SHOP');
    fakeAtlassian();
    $this->actingAs($owner);

    // Nothing says where SHOP tickets go, so the person chooses on the Tickets page.
    $this->post(route('projects.jira.store', $project), ['key' => 'SHOP-12'])
        ->assertRedirect(route('projects.tickets', $project))->assertSessionHas('error', fn ($error) => str_contains($error, 'Choose which repository SHOP-12 belongs to'));
    expect(Task::count())->toBe(0);
    $this->get(route('projects.jira.preview', [$project, 'SHOP-12']))->assertOk()->assertSee('You choose the repository next')->assertDontSee('Goes to acme/analytics');

    // The Jira project's own repository is used even though another comes first by name.
    $link->update(['default_repository_id' => $shop->id]);
    $this->get(route('projects.jira.preview', [$project, 'SHOP-12']))->assertOk()->assertSee('Goes to acme/shop');
    $this->post(route('projects.jira.store', $project), ['key' => 'SHOP-12'])->assertSessionMissing('error');
    expect(Task::sole()->project_repository_id)->toBe($shop->id);
});

test('labels alone can say where a ticket picked up without a repository goes', function () {
    [$owner, , $project] = jiraTeam();
    $routed = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/zz-checkout', 'jira_labels' => ['Checkout']]);
    linkJira($project, 'SHOP');
    fakeAtlassian();

    $this->actingAs($owner)->post(route('projects.jira.store', $project), ['key' => 'SHOP-12'])->assertSessionMissing('error');
    expect(Task::sole()->project_repository_id)->toBe($routed->id);
});
