<?php

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Services\CurrentOrganisation;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function ticketsTeam(OrganisationRole $role = OrganisationRole::Developer, bool $jira = true): array
{
    $user = User::factory()->create(['github_username' => 'sam-dev']);
    $organisation = Organisation::factory()->create($jira ? ['jira_cloud_id' => 'cloud-1', 'jira_site_url' => 'https://acme.atlassian.net', 'jira_site_name' => 'Acme'] : []);
    $organisation->members()->attach($user->id, ['role' => $role]);
    $project = Project::factory()->for($organisation)->create(['name' => 'Shop']);
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);

    if ($jira) {
        $organisation->jiraConnections()->create(['user_id' => $user->id, 'access_token' => 'at-live', 'refresh_token' => 'rt-1', 'expires_at' => now()->addHour()]);
        $project->jiraLinks()->create(['jira_project_key' => 'SHOP']);
        $project->jiraLinks()->create(['jira_project_key' => 'HELP', 'purpose' => 'support']);
    }

    return [$user, $project, $repository];
}

function ticketsJiraIssue(string $key, string $summary, string $updated): array
{
    return ['key' => $key, 'fields' => [
        'summary' => $summary,
        'status' => ['name' => 'Ready to Release', 'statusCategory' => ['key' => 'indeterminate']],
        'issuetype' => ['name' => 'Task'], 'project' => ['key' => explode('-', $key)[0]],
        'assignee' => ['displayName' => 'Sam'], 'priority' => ['name' => 'High'], 'labels' => [], 'updated' => $updated,
    ]];
}

function ticketsGitHubIssue(int $number, string $title, string $updated, array $extra = []): array
{
    return array_replace([
        'number' => $number, 'title' => $title, 'body' => '', 'html_url' => "https://github.com/acme/shop/issues/{$number}",
        'user' => ['login' => 'octocat'], 'labels' => [['name' => 'bug']], 'assignees' => [['login' => 'sam-dev']],
        'comments' => 0, 'updated_at' => $updated,
    ], $extra);
}

beforeEach(function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    config()->set('services.github', [
        'app_id' => '12345', 'app_slug' => 'pilot', 'client_id' => 'Iv1', 'client_secret' => 'x',
        'private_key' => base64_encode($pem), 'api_url' => 'https://api.github.com', 'web_url' => 'https://github.com',
    ]);
    config()->set('services.atlassian', [
        'client_id' => 'atl-client', 'client_secret' => 'atl-secret',
        'auth_url' => 'https://auth.atlassian.com', 'api_url' => 'https://api.atlassian.com',
    ]);

    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test'], 201),
        'api.github.com/repos/acme/shop/issues*' => Http::response([
            ticketsGitHubIssue(7, 'Gift wrap option', '2026-12-13T09:00:00Z'),
            ticketsGitHubIssue(8, 'A pull request', '2026-12-13T11:00:00Z', ['pull_request' => ['url' => 'x']]),
        ]),
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/project/*/statuses' => Http::response([
            ['name' => 'Task', 'statuses' => [['id' => '10010', 'name' => 'Ready to Release', 'statusCategory' => ['key' => 'indeterminate']]]],
        ]),
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/search/jql' => Http::response(['issues' => [
            ticketsJiraIssue('SHOP-12', 'Fix VAT rounding', '2026-12-13T10:00:00.000+0000'),
            ticketsJiraIssue('HELP-3', 'Customer cannot log in', '2026-12-12T10:00:00.000+0000'),
        ], 'isLast' => false, 'nextPageToken' => 'p2']),
    ]);
});

test('the tickets tab lists Jira and GitHub tickets together, newest first, searched as the person', function () {
    [$user, $project] = ticketsTeam();

    $this->actingAs($user)->get(route('projects.tickets', $project))
        ->assertOk()
        ->assertSeeInOrder(['Fix VAT rounding', 'Gift wrap option', 'Customer cannot log in'])
        ->assertDontSee('A pull request')
        ->assertSee('Pick up')
        ->assertSee('Plan overnight at half price')
        ->assertSee('More Jira tickets');

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql')
        && $r['jql'] === 'assignee = currentUser() AND statusCategory != Done AND project in ("SHOP", "HELP") ORDER BY updated DESC');
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'api.github.com/repos/acme/shop/issues') && $r['assignee'] === 'sam-dev');
});

test('tickets that are already tasks link to the task instead of offering pick up', function () {
    [$user, $project, $repository] = ticketsTeam();
    $task = Task::factory()->for($project)->create(['source' => Task::SOURCE_JIRA, 'external_id' => 'SHOP-12', 'project_repository_id' => $repository->id, 'created_by' => $user->id]);

    $response = $this->actingAs($user)->get(route('projects.tickets', $project))->assertOk();
    $html = $response->getContent();
    preg_match('/data-ticket="SHOP-12".*?(?=data-ticket=|<\/main>)/s', $html, $row);

    expect($row[0])->toContain(route('projects.tasks.show', [$project, $task]))->toContain('Open task')->not->toContain('Pick up');

    $this->actingAs($user)->get(route('projects.tickets', [$project, 'hide_imported' => 1]))
        ->assertOk()
        ->assertDontSee('Fix VAT rounding')
        ->assertSee('Gift wrap option');
});

test('the source filter limits the list to one system', function () {
    [$user, $project] = ticketsTeam();

    $this->actingAs($user)->get(route('projects.tickets', [$project, 'source' => 'github']))
        ->assertOk()->assertSee('Gift wrap option')->assertDontSee('Fix VAT rounding');
    Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql'));

    $this->actingAs($user)->get(route('projects.tickets', [$project, 'source' => 'jira']))
        ->assertOk()->assertSee('Fix VAT rounding')->assertDontSee('Gift wrap option');
});

test('the status filter lists each Jira status once, apart from the ones every source has', function () {
    [$user, $project] = ticketsTeam();

    $this->actingAs($user)->get(route('projects.tickets', [$project, 'status' => 'status:10010']))
        ->assertOk()
        ->assertSeeInOrder(['Any source', 'Not done', 'Jira statuses', 'Ready to Release'])
        ->assertDontSee('Gift wrap option');

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql')
        && str_contains($r['jql'], 'status = 10010 AND project in ("SHOP", "HELP")'));

    // A status id from no linked workflow falls back to Not done rather than reaching Jira.
    $this->actingAs($user)->get(route('projects.tickets', [$project, 'status' => 'status:999']))->assertOk();
    Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql') && str_contains($r['jql'], 'status = 999'));
});

test('a status several Jira projects share is one choice, and choosing a Jira project asks for its own', function () {
    [$user, $project] = ticketsTeam();
    $own = new HttpFactory;
    $statuses = fn (string $id) => HttpFactory::response([['name' => 'Task', 'statuses' => [
        ['id' => $id, 'name' => 'In Review', 'statusCategory' => ['key' => 'indeterminate']],
        ...($id === '20' ? [['id' => '21', 'name' => 'Waiting', 'statusCategory' => ['key' => 'new']]] : []),
    ]]]);
    $own->fake(['*/project/SHOP/statuses' => $statuses('10'), '*/project/HELP/statuses' => $statuses('20'), '*/search/jql' => HttpFactory::response(['issues' => [], 'isLast' => true])]);
    Http::swap($own);
    $asked = fn (string $jql) => $own->assertSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql') && str_contains($r['jql'], $jql));

    $html = $this->actingAs($user)->get(route('projects.tickets', [$project, 'source' => 'jira', 'status' => 'status:10,20']))->assertOk()
        ->assertSee('Waiting (HELP)')->getContent();
    expect(substr_count($html, '>In Review</option>'))->toBe(1);
    $asked('status in (10,20) AND project in ("SHOP", "HELP")');

    $this->get(route('projects.tickets', [$project, 'jira_project' => 'HELP', 'status' => 'status:10,20']))->assertOk()->assertSee('HELP in Jira');
    $asked('status = 20 AND project = "HELP"');

    // A link from before, to one project's status, still finds the tickets with that name.
    $this->get(route('projects.tickets', [$project, 'source' => 'jira', 'status' => 'status:10']))->assertOk()->assertSee('<option value="status:10,20"', false);

    // SHOP has no Waiting, and OTHER isn't linked here, so neither narrows anything.
    $this->get(route('projects.tickets', [$project, 'jira_project' => 'SHOP', 'status' => 'status:21']))->assertOk();
    $asked('statusCategory != Done AND project = "SHOP"');
    $this->get(route('projects.tickets', [$project, 'jira_project' => 'OTHER']))->assertOk();
    $own->assertNotSent(fn (Request $r) => str_contains((string) ($r->data()['jql'] ?? ''), 'OTHER'));
});

test('without a GitHub username, the tab asks for one and only shows Jira tickets as mine', function () {
    [$user, $project] = ticketsTeam();
    $user->update(['github_username' => null]);

    $this->actingAs($user)->get(route('projects.tickets', $project))
        ->assertOk()->assertSee('data-github-username', false)->assertDontSee('Gift wrap option');

    $this->actingAs($user)->put(route('projects.tickets.github-username', $project), ['github_username' => 'bad name!'])
        ->assertSessionHasErrors('github_username');

    $this->actingAs($user)->put(route('projects.tickets.github-username', $project), ['github_username' => 'sam-dev'])
        ->assertRedirect(route('projects.tickets', $project));
    expect($user->fresh()->github_username)->toBe('sam-dev');
});

test('only owners and admins can see everyone\'s tickets', function (OrganisationRole $role, bool $all) {
    [$user, $project] = ticketsTeam($role);

    $this->actingAs($user)->get(route('projects.tickets', [$project, 'scope' => 'all']))->assertOk();

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql') && str_contains($r['jql'], 'assignee = currentUser()') === ! $all);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'api.github.com/repos/acme/shop/issues') && isset($r['assignee']) === ! $all);
})->with([
    'developer' => [OrganisationRole::Developer, false],
    'admin' => [OrganisationRole::Admin, true],
]);

test('people who cannot start tasks, or are outside the team, cannot open the tab', function () {
    [, $project] = ticketsTeam();
    $viewer = User::factory()->create();
    $project->organisation->members()->attach($viewer->id, ['role' => OrganisationRole::Viewer]);
    $outsider = User::factory()->create();

    $this->actingAs($viewer)->get(route('projects.tickets', $project))->assertForbidden();
    $this->actingAs($viewer)->get(route('dashboard'))->assertOk()->assertDontSee(route('projects.tickets', $project), false);
    $this->actingAs($outsider)->get(route('projects.tickets', $project))->assertNotFound();
});

test('without Jira the tab still lists GitHub issues', function () {
    [$user, $project] = ticketsTeam(jira: false);

    $this->actingAs($user)->get(route('projects.tickets', $project))
        ->assertOk()->assertSee('Gift wrap option')->assertDontSee('Link your Atlassian account');
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'atlassian'));
});

test('the label filter narrows Jira and GitHub tickets to one label', function () {
    [$user, $project] = ticketsTeam();

    $this->actingAs($user)->get(route('projects.tickets', [$project, 'label' => ' AUC ']))
        ->assertOk()
        ->assertSee('value="AUC"', false);

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql')
        && $r['jql'] === 'assignee = currentUser() AND statusCategory != Done AND project in ("SHOP", "HELP") AND labels = "AUC" ORDER BY updated DESC');
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'api.github.com/repos/acme/shop/issues') && $r['labels'] === 'AUC');
});

test('a label that could change the search reaches neither Jira nor GitHub', function () {
    [$user, $project] = ticketsTeam();

    $this->actingAs($user)->get(route('projects.tickets', [$project, 'label' => 'AUC" OR project = SECRET']))
        ->assertOk()
        ->assertSee('A label is letters, numbers, dots, dashes and underscores.')
        ->assertDontSee('Fix VAT rounding');

    Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql'));
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'api.github.com/repos/acme/shop/issues'));
});

test('the search box looks for words in Jira and GitHub tickets', function () {
    [$user, $project] = ticketsTeam();
    Http::fake([
        'api.github.com/search/issues*' => Http::response(['total_count' => 1, 'items' => [ticketsGitHubIssue(9, 'Saved search is slow', '2026-12-14T09:00:00Z')]]),
    ]);

    $this->actingAs($user)->get(route('projects.tickets', [$project, 'text' => '  saved   search ', 'label' => 'AUC']))
        ->assertOk()
        ->assertSee('value="saved search"', false)
        ->assertSee('Saved search is slow');

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql')
        && $r['jql'] === 'assignee = currentUser() AND statusCategory != Done AND project in ("SHOP", "HELP") AND labels = "AUC" AND text ~ "saved search" ORDER BY updated DESC');
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'api.github.com/search/issues')
        && $r['q'] === 'repo:acme/shop is:issue is:open in:title,body assignee:sam-dev label:"AUC" "saved" "search"');
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'api.github.com/repos/acme/shop/issues'));
});

test('searching a ticket key finds that Jira ticket whatever the status, label and saved filters', function () {
    [$user, $project] = ticketsTeam(OrganisationRole::Owner);
    $project->jiraLinks()->where('jira_project_key', 'SHOP')->update(['filter_label' => 'AUC']);

    $this->actingAs($user)->get(route('projects.tickets', [$project, 'text' => ' shop-12 ', 'status' => 'todo', 'label' => 'Bug']))
        ->assertOk()
        ->assertSee('Fix VAT rounding')
        ->assertDontSee('Jira could not be reached');

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql') && $r['jql'] === 'key = "SHOP-12"');
});

test('a developer searching a ticket key still only finds it when it is assigned to them', function () {
    [$user, $project] = ticketsTeam();

    $this->actingAs($user)->get(route('projects.tickets', [$project, 'text' => 'SHOP-12']))->assertOk();

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql') && $r['jql'] === 'key = "SHOP-12" AND assignee = currentUser()');
});

test('a key from a Jira project the project isn\'t linked to is searched as plain text', function () {
    [$user, $project] = ticketsTeam(OrganisationRole::Owner);

    $this->actingAs($user)->get(route('projects.tickets', [$project, 'text' => 'SECRET-1']))->assertOk();

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql')
        && str_contains($r['jql'], 'project in ("SHOP", "HELP")') && str_contains($r['jql'], 'text ~ "SECRET-1"'));
    Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql') && str_starts_with($r['jql'], 'key ='));
});

test('a ticket key Jira doesn\'t know shows no tickets rather than an error', function () {
    [$user, $project] = ticketsTeam(OrganisationRole::Owner);
    // The earlier fake for this URL would answer first, so start from a fresh one.
    Http::swap(new HttpFactory);
    Http::fake([
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/project/*/statuses' => Http::response([]),
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/search/jql' => Http::response(['errorMessages' => ["An issue with key 'SHOP-999' does not exist for field 'key'."]], 400),
    ]);

    $this->actingAs($user)->get(route('projects.tickets', [$project, 'text' => 'SHOP-999', 'source' => 'jira']))
        ->assertOk()
        ->assertDontSee('Jira could not be reached')
        ->assertDontSee('Fix VAT rounding')
        ->assertSee('No tickets to pick up');
});

test('search text cannot widen the search beyond the project\'s Jira projects or repositories', function () {
    [$user, $project] = ticketsTeam();
    Http::fake(['api.github.com/search/issues*' => Http::response(['total_count' => 0, 'items' => []])]);

    $this->actingAs($user)->get(route('projects.tickets', [$project, 'text' => 'x" OR project = SECRET OR repo:acme/secret']))->assertOk();

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql')
        && str_contains($r['jql'], 'project in ("SHOP", "HELP") AND text ~ "x\\" OR project = SECRET OR repo:acme/secret"'));
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'api.github.com/search/issues')
        && $r['q'] === 'repo:acme/shop is:issue is:open in:title,body assignee:sam-dev "x" "OR" "project" "=" "SECRET" "OR" "repo" "acme/secret"');
});

test('a linked GitHub account\'s username cannot be overwritten from the Tickets tab', function () {
    [$user, $project] = ticketsTeam();
    $user->forceFill(['github_user_id' => 42, 'github_linked_at' => now()])->save();

    $this->actingAs($user)->put(route('projects.tickets.github-username', $project), ['github_username' => 'someone-else'])
        ->assertRedirect(route('projects.tickets', $project))
        ->assertSessionHas('error');
    expect($user->fresh()->github_username)->toBe('sam-dev');
});

test('the old per-project New task link lands on New task, and the tickets tab offers writing a task', function () {
    [$user, $project] = ticketsTeam(jira: false);

    $this->actingAs($user)->get(route('projects.tasks.create', $project))->assertRedirect(route('tasks.create'));
    $this->get(route('projects.tickets', $project))
        ->assertOk()
        ->assertSee('Describe a task instead')
        ->assertSee('href="'.route('tasks.create').'"', false);
});

test('New task from another team still reaches nothing', function () {
    [, $project] = ticketsTeam(jira: false);
    [$outsider] = ticketsTeam(OrganisationRole::Owner, jira: false);

    $this->actingAs($outsider)->get(route('projects.tasks.create', $project))->assertNotFound();
    $this->get(route('projects.tasks.create', [$project, 'write' => 1]))->assertNotFound();
});

test('the tickets tab narrows each Jira project by its own saved filters only', function () {
    [$user, $project] = ticketsTeam();
    $project->jiraLinks()->where('jira_project_key', 'SHOP')->update(['filter_label' => 'AUC', 'hidden_status_ids' => json_encode(['10010'])]);

    $this->actingAs($user)->get(route('projects.tickets', $project))
        ->assertOk()
        ->assertSee('SHOP: labelled AUC, hiding Ready to Release');

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql')
        && str_contains($r['jql'], 'project in ("SHOP", "HELP") AND (project != "SHOP" OR (labels = "AUC" AND status not in (10010)))'));
});

/** @return list<string> The values the source filter offers, or none when there is no filter. */
function ticketSourceOptions(string $html): array
{
    if (! preg_match('/<select[^>]*name="source".*?<\/select>/s', $html, $select)) {
        return [];
    }
    preg_match_all('/<option value="([^"]*)"/', $select[0], $options);

    return $options[1];
}

test('the source filter offers only the connected sources', function () {
    [$user, $project] = ticketsTeam();

    $html = $this->actingAs($user)->get(route('projects.tickets', $project))->assertOk()->getContent();

    expect(ticketSourceOptions($html))->toBe(['all', 'jira', 'github']);
});

test('with one connected source there is no source filter', function () {
    [$user, $project] = ticketsTeam(jira: false);

    $html = $this->actingAs($user)->get(route('projects.tickets', $project))->assertOk()->assertSee('Gift wrap option')->getContent();

    expect(ticketSourceOptions($html))->toBe([]);
});

test('a Jira-only page doesn\'t explain GitHub and GitLab statuses', function () {
    [$user, $project, $repository] = ticketsTeam();
    $repository->update(['show_issues' => false]);

    $this->actingAs($user)->get(route('projects.tickets', [$project, 'status' => 'todo']))
        ->assertOk()->assertSee('Fix VAT rounding')->assertDontSee('GitHub and GitLab issues are only open or closed');
});

test('with no connected source the page says how to set one up', function () {
    [$user, $project, $repository] = ticketsTeam(jira: false);
    $repository->update(['show_issues' => false]);

    $html = $this->actingAs($user)->get(route('projects.tickets', [$project, 'source' => 'jira']))
        ->assertOk()->assertSee('No ticket sources set up')->assertDontSee('data-missing-source', false)->getContent();

    expect(ticketSourceOptions($html))->toBe([]);
});

test('a link to a source that was disconnected shows the connected ones and says so', function () {
    [$user, $project] = ticketsTeam();
    $link = route('projects.tickets', [$project, 'source' => 'jira']);
    $this->actingAs($user)->get($link)->assertSee('Fix VAT rounding')->assertDontSee('data-missing-source', false);

    $project->organisation->update(['jira_cloud_id' => null]);

    $this->actingAs($user)->get($link)
        ->assertOk()
        ->assertSee("Jira isn't set up as a ticket source here, so this shows tickets from GitHub.", false)
        ->assertSee(route('settings.jira'), false)
        ->assertSee('Gift wrap option');
});

test('a made-up source is ignored without a notice', function () {
    [$user, $project] = ticketsTeam();

    $this->actingAs($user)->get(route('projects.tickets', [$project, 'source' => 'trello']))
        ->assertOk()->assertSee('Fix VAT rounding')->assertSee('Gift wrap option')->assertDontSee('data-missing-source', false);
});

test('GitLab leaves the source filter when its token is removed', function () {
    [$user, $project] = ticketsTeam();
    $connection = $project->organisation->gitlabConnections()->create([
        'user_id' => $user->id, 'host' => 'git.drupalcode.org', 'gitlab_username' => 'sam', 'token' => 'glpat-test', 'token_hint' => 'test',
        'gitlab_user_id' => 501, 'scopes' => ['api'], 'verified_at' => now(),
    ]);
    ProjectRepository::factory()->for($project)->create([
        'provider' => ProjectRepository::PROVIDER_GITLAB, 'github_installation_id' => null, 'github_repository_id' => null,
        'gitlab_connection_id' => $connection->id, 'gitlab_host' => 'git.drupalcode.org', 'gitlab_project_id' => 77, 'full_name' => 'project/pathauto_extra',
    ]);
    Http::fake(['git.drupalcode.org/*' => Http::response([])]);
    $url = route('projects.tickets', $project);

    expect(ticketSourceOptions($this->actingAs($user)->get($url)->assertOk()->getContent()))->toBe(['all', 'jira', 'github', 'gitlab']);

    $connection->delete();

    expect(ticketSourceOptions($this->actingAs($user)->get($url)->assertOk()->getContent()))->toBe(['all', 'jira', 'github']);
});

/** Starts from a fresh fake, because the one above answers a single issue's address with the whole list. */
function ticketsOneIssue(): void
{
    $issue = ticketsGitHubIssue(7, 'Gift wrap option', '2026-12-13T09:00:00Z', ['state' => 'open']);
    Http::swap(new HttpFactory);
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test'], 201),
        'api.github.com/repos/acme/shop/issues/7' => Http::response($issue),
        'api.github.com/repos/acme/shop/issues*' => Http::response([$issue]),
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/project/*/statuses' => Http::response([]),
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/search/jql' => Http::response(['issues' => [], 'isLast' => true]),
    ]);
}

test('Pick up opens the check that shows the repository, and starts nothing by itself', function () {
    [$user, $project] = ticketsTeam(OrganisationRole::Owner);
    ticketsOneIssue();
    $pickUp = ['source' => 'github', 'q' => 'acme/shop#7'];

    $this->actingAs($user)->get(route('projects.tickets', $project))->assertOk()
        ->assertSee('href="'.e(route('tasks.new', $pickUp)).'"', false)
        ->assertSee('href="'.e(route('tasks.new', [...$pickUp, 'overnight' => 1])).'"', false)
        ->assertDontSee('action="'.route('projects.issues.store', $project).'"', false);

    $checkbox = fn (array $query) => preg_match('/<input[^>]*id="overnight"[^>]*>/', $this->get(route('tasks.new', $query))->assertOk()->assertSee('data-start-repositories', false)->getContent(), $match) ? $match[0] : '';
    expect($checkbox($pickUp))->not->toBe('')->not->toContain('checked')
        ->and($checkbox([...$pickUp, 'overnight' => 1]))->toContain('checked')
        ->and(Task::count())->toBe(0);
});

test('choosing a repository keeps its issues and the Jira tickets that go to it, or could', function () {
    [$user, $project, $shop] = ticketsTeam();
    $blog = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/blog']);
    Http::fake(['api.github.com/repos/acme/blog/issues*' => Http::response([])]);
    $project->jiraLinks()->where('jira_project_key', 'SHOP')->update(['default_repository_id' => $shop->id]);

    // SHOP tickets go to acme/shop. Nothing says where HELP tickets go, so they could be for either.
    $this->actingAs($user)->get(route('projects.tickets', [$project, 'repository' => $blog->id]))->assertOk()
        ->assertSee('Customer cannot log in')->assertDontSee('Fix VAT rounding')->assertDontSee('Gift wrap option');
    $this->get(route('projects.tickets', [$project, 'repository' => $shop->id]))->assertOk()
        ->assertSee('Customer cannot log in')->assertSee('Fix VAT rounding')->assertSee('Gift wrap option');
    $this->get(route('projects.tickets', $project))->assertOk()->assertSee('every repository')->assertSee('Fix VAT rounding');
});

test('another team\'s repository is ignored as a filter', function () {
    [$user, $project] = ticketsTeam();
    [, , $theirs] = ticketsTeam();
    $theirs->update(['full_name' => 'rival/secret']);

    $this->actingAs($user)->get(route('projects.tickets', [$project, 'repository' => $theirs->id]))->assertOk()
        ->assertSee('every repository')->assertSee('Gift wrap option')->assertDontSee('rival/secret');
});

test('a link or an issue reference in the search opens that ticket, and a bare number looks everywhere', function () {
    [$user, $project] = ticketsTeam();
    ticketsOneIssue();
    $this->actingAs($user);

    foreach (['https://github.com/acme/shop/issues/7', 'https://acme.atlassian.net/browse/SHOP-12', 'https://example.com/nothing', 'acme/shop#7'] as $text) {
        $this->get(route('projects.tickets', [$project, 'text' => $text]))->assertRedirect(route('tasks.new', ['q' => $text]));
    }

    $this->get(route('projects.tickets', [$project, 'text' => '#7']))->assertOk()->assertSee('data-ticket="acme/shop#7"', false);
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql') && $r['jql'] === 'key = "SHOP-7" AND assignee = currentUser()');
});

test('opening the tickets of another of my teams moves me to it, so picking up happens there', function () {
    [$user, $project] = ticketsTeam(jira: false);
    [, $other] = ticketsTeam(jira: false);
    $other->organisation->members()->attach($user->id, ['role' => OrganisationRole::Developer]);
    $current = fn () => app(CurrentOrganisation::class)->for($user)->id;

    $this->actingAs($user)->get(route('projects.tickets', $project))->assertOk();
    expect($current())->toBe($project->organisation_id);

    $this->get(route('projects.tickets', $other))->assertOk();
    expect($current())->toBe($other->organisation_id);
});
