<?php

use App\Enums\OrganisationRole;
use App\Jobs\SubmitOvernightReply;
use App\Models\AuditEvent;
use App\Models\JiraConnection;
use App\Models\JiraProjectLink;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Services\Jira\JiraClient;
use App\Services\Repositories\BranchNamer;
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
        ->and($query['scope'])->toBe('read:jira-work offline_access')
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
        ->and($task->description)->toContain('Imported from Jira SHOP-12 (Bug, status In Progress, priority High), reported by Robin.')
        ->toContain('Totals are off by a penny.')->toContain('- Basket with 3 items')
        ->and($task->sourceLabel())->toBe('Jira SHOP-12');

    $this->actingAs($user)->post(route('projects.jira.store', $project), ['repository_id' => $repository->id, 'key' => 'SHOP-12'])->assertRedirect(route('projects.tasks.show', [$project, $task]));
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

    expect($text)->toBe("Steps\n\n- Add item\n@Sam\n\n```\necho 1;\n```");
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
        ->assertSeeInOrder(['All projects', 'Linked to '.$project->name, 'Shop (SHOP)', 'Website (WEB)'])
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

test('status and label filters cannot inject JQL', function () {
    expect(JiraIssueImporter::jql(['status' => 'status:1 OR project = SECRET']))->toBe('assignee = currentUser() AND statusCategory != Done ORDER BY updated DESC')
        ->and(JiraIssueImporter::jql(['status' => 'status:42']))->toBe('assignee = currentUser() AND status = 42 ORDER BY updated DESC')
        ->and(fn () => JiraIssueImporter::jql(['label' => 'x" OR project = SECRET']))->toThrow(InvalidArgumentException::class);
});

test('owners link several Jira projects to a Pilot project, with a purpose and pickup, and it is audited', function () {
    [$owner, , $project] = jiraTeam();
    fakeAtlassian();

    $this->actingAs($owner)->get(route('settings.jira'))->assertOk()->assertSee('Jira projects for each Pilot project')->assertSee('Add a Jira project');

    $this->actingAs($owner)->put(route('settings.jira.projects'), ['links' => [$project->id => [
        ['key' => 'shop', 'purpose' => 'work'],
        ['key' => 'WEB', 'purpose' => 'support', 'pickup' => '1', 'overnight' => '1'],
        ['key' => '', 'purpose' => 'work'],
    ]]])->assertRedirect(route('settings.jira'));

    $links = $project->jiraLinks()->get();
    expect($links->pluck('jira_project_key')->all())->toBe(['SHOP', 'WEB'])
        ->and($links[1]->purpose)->toBe('support')
        ->and($links[1]->pickup_by)->toBe($owner->id)
        ->and($links[1]->pickup_overnight)->toBeTrue()
        ->and($links[0]->picksUp())->toBeFalse()
        ->and(AuditEvent::where('action', 'project.jira_links_changed')->sole()->metadata)->toEqual(['from' => [], 'to' => ['SHOP work', 'WEB support pickup overnight']]);

    $this->actingAs($owner)->get(route('settings.jira'))->assertSee('Checks every 5 minutes as '.$owner->name);

    $this->actingAs($owner)->put(route('settings.jira.projects'), ['links' => [$project->id => [['key' => '', 'purpose' => 'work']]]]);
    expect($project->jiraLinks()->count())->toBe(0);
});

test('links can only be set within the team, by people who manage projects', function () {
    [$owner, , $project] = jiraTeam();
    [, , $otherProject] = jiraTeam();
    [$dev, $devOrganisation, $devProject] = jiraTeam(OrganisationRole::Developer);
    fakeAtlassian();

    $this->actingAs($owner)->put(route('settings.jira.projects'), ['links' => [$otherProject->id => [['key' => 'WEB']]]]);
    $this->actingAs($dev)->get(route('settings.jira'))->assertOk()->assertDontSee('Jira projects for each Pilot project');
    $this->actingAs($dev)->put(route('settings.jira.projects'), ['links' => [$devProject->id => [['key' => 'SHOP']]]]);
    $this->actingAs($owner)->put(route('settings.jira.projects'), ['links' => [$project->id => [['key' => 'SHOP" OR 1=1']]]])->assertSessionHasErrors();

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
