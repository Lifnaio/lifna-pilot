<?php

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function previewTeam(OrganisationRole $role = OrganisationRole::Developer): array
{
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create(['jira_cloud_id' => 'cloud-1', 'jira_site_url' => 'https://acme.atlassian.net', 'jira_site_name' => 'Acme']);
    $organisation->members()->attach($user->id, ['role' => $role]);
    $project = Project::factory()->for($organisation)->create(['name' => 'Shop']);
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);
    $organisation->jiraConnections()->create(['user_id' => $user->id, 'access_token' => 'at-live', 'refresh_token' => 'rt-1', 'expires_at' => now()->addHour()]);
    $project->jiraLinks()->create(['jira_project_key' => 'SHOP']);

    return [$user, $project, $repository];
}

function previewIssue(array $fields = []): array
{
    return ['key' => 'SHOP-12', 'fields' => array_replace([
        'summary' => 'Fix VAT rounding',
        'status' => ['name' => 'In Review', 'statusCategory' => ['key' => 'indeterminate']],
        'issuetype' => ['name' => 'Bug'], 'project' => ['key' => 'SHOP'],
        'assignee' => ['displayName' => 'Sam'], 'reporter' => ['displayName' => 'Alex'], 'priority' => ['name' => 'High'],
        'labels' => ['AUC', 'billing'], 'updated' => '2026-12-13T10:00:00.000+0000',
        'description' => ['type' => 'doc', 'version' => 1, 'content' => [
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => 'Totals are off by a penny. <script>alert(1)</script> See '],
                ['type' => 'text', 'text' => 'the spec', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'https://docs.example.com/vat']]]],
                ['type' => 'text', 'text' => ' and ', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']]]],
            ]],
            ['type' => 'blockCard', 'attrs' => ['url' => 'https://figma.example.com/file/1']],
        ]],
        'attachment' => [['id' => '10001', 'filename' => 'receipt.png', 'size' => 2048, 'content' => 'https://api.atlassian.com/secret']],
    ], $fields)];
}

beforeEach(function () {
    config()->set('services.atlassian', [
        'client_id' => 'atl-client', 'client_secret' => 'atl-secret',
        'auth_url' => 'https://auth.atlassian.com', 'api_url' => 'https://api.atlassian.com',
    ]);
});

test('a Jira ticket previews with its details, description, links and attachments, fetched as the person', function () {
    [$user, $project, $repository] = previewTeam();
    Http::fake(['api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/SHOP-12*' => Http::response(previewIssue())]);

    $this->actingAs($user)->get(route('projects.jira.preview', [$project, 'SHOP-12']))
        ->assertOk()
        ->assertSee('Fix VAT rounding')
        ->assertSeeInOrder(['In Review', 'Sam', 'Alex', 'High', 'AUC', 'billing'])
        ->assertSee('Totals are off by a penny.')
        ->assertSee('href="https://docs.example.com/vat"', false)
        ->assertSee('https://figma.example.com/file/1')
        ->assertSee('receipt.png')
        ->assertSee('https://acme.atlassian.net/secure/attachment/10001/receipt.png')
        ->assertSee('https://acme.atlassian.net/browse/SHOP-12')
        ->assertSee('name="key" value="SHOP-12"', false)
        ->assertSee('name="repository_id" value="'.$repository->id.'"', false)
        ->assertSee('Pick up')
        ->assertSee('Overnight');

    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/rest/api/3/issue/SHOP-12')
        && $r->hasHeader('Authorization', 'Bearer at-live')
        && str_contains(urldecode($r->url()), 'attachment'));
});

test('ticket content is escaped, unsafe links are dropped and nothing from the ticket is stored', function () {
    [$user, $project] = previewTeam();
    Http::fake(['api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/SHOP-12*' => Http::response(previewIssue(['summary' => '<img src=x onerror=alert(1)>']))]);

    $response = $this->actingAs($user)->get(route('projects.jira.preview', [$project, 'SHOP-12']))->assertOk();

    expect($response->getContent())
        ->not->toContain('<script>alert(1)</script>')
        ->not->toContain('<img src=x')
        ->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->not->toContain('href="javascript:')
        ->not->toContain('https://api.atlassian.com/secret');
    expect(Task::count())->toBe(0);
});

test('a ticket that is already a task links to it instead of offering pick up', function () {
    [$user, $project, $repository] = previewTeam();
    $task = Task::factory()->for($project)->create(['source' => Task::SOURCE_JIRA, 'external_id' => 'SHOP-12', 'project_repository_id' => $repository->id, 'created_by' => $user->id]);
    Http::fake(['api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/SHOP-12*' => Http::response(previewIssue())]);

    $this->actingAs($user)->get(route('projects.jira.preview', [$project, 'SHOP-12']))
        ->assertOk()
        ->assertSee(route('projects.tasks.show', [$project, $task]))
        ->assertDontSee('name="key"', false);
});

test('the preview names the repository a label routes the ticket to', function () {
    [$user, $project] = previewTeam();
    ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/web', 'jira_labels' => ['auc']]);
    Http::fake(['api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/SHOP-12*' => Http::response(previewIssue())]);

    $this->actingAs($user)->get(route('projects.jira.preview', [$project, 'SHOP-12']))
        ->assertOk()->assertSee('Goes to acme/web');
});

test('only tickets from Jira projects linked to this project can be previewed', function () {
    [$user, $project] = previewTeam();
    Http::fake([
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/SHOP-13*' => Http::response(previewIssue(['project' => ['key' => 'HR']])),
        '*' => Http::response(previewIssue()),
    ]);

    $this->actingAs($user)->get(route('projects.jira.preview', [$project, 'HR-1']))
        ->assertOk()->assertSee("HR-1 wasn't found, or your Jira account can't see it.")->assertDontSee('Fix VAT rounding');
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/issue/HR-1'));

    // A ticket that moved to an unlinked project answers under that project; it is not shown either.
    $this->actingAs($user)->get(route('projects.jira.preview', [$project, 'SHOP-13']))
        ->assertOk()->assertDontSee('Fix VAT rounding');

    $this->actingAs($user)->get('/projects/'.$project->id.'/jira/not-a-key/preview')->assertNotFound();
});

test('without a linked Atlassian account the preview asks for one and calls nothing', function () {
    [$user, $project] = previewTeam();
    $project->organisation->jiraConnections()->delete();
    Http::fake();

    $this->actingAs($user)->get(route('projects.jira.preview', [$project, 'SHOP-12']))
        ->assertOk()->assertSee('Link your Atlassian account to preview Jira tickets.');
    Http::assertNothingSent();
});

test('Jira being unreachable shows a message instead of an error page', function () {
    [$user, $project] = previewTeam();
    Http::fake(['*' => Http::response('', 500)]);

    $this->actingAs($user)->get(route('projects.jira.preview', [$project, 'SHOP-12']))
        ->assertOk()->assertSee('Jira could not be reached. Please try again.');
});

test('people who cannot start tasks, or are outside the team, cannot preview tickets', function () {
    [, $project] = previewTeam();
    Http::fake(['*' => Http::response(previewIssue())]);

    $viewer = User::factory()->create();
    $project->organisation->members()->attach($viewer->id, ['role' => OrganisationRole::Viewer]);
    $this->actingAs($viewer)->get(route('projects.jira.preview', [$project, 'SHOP-12']))->assertForbidden();

    [$outsider] = previewTeam(OrganisationRole::Owner);
    $this->actingAs($outsider)->get(route('projects.jira.preview', [$project, 'SHOP-12']))->assertNotFound();

    Http::assertNothingSent();
});

test('Jira ticket titles on the Tickets tab open the preview, and still link to Jira without JavaScript', function () {
    [$user, $project, $repository] = previewTeam();
    $user->update(['github_username' => 'sam-dev']);
    Http::fake([
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/project/*/statuses' => Http::response([]),
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/search/jql' => Http::response(['issues' => [previewIssue()], 'isLast' => true]),
        'api.github.com/*' => Http::response([]),
    ]);

    $this->actingAs($user)->get(route('projects.tickets', [$project, 'source' => 'jira']))
        ->assertOk()
        ->assertSee('href="https://acme.atlassian.net/browse/SHOP-12"', false)
        ->assertSee('data-jira-preview="'.e(route('projects.jira.preview', [$project, 'SHOP-12', 'repository' => $repository->id])).'"', false)
        ->assertSee('data-jira-preview-dialog', false);
});
