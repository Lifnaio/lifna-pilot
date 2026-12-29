<?php

use App\Enums\OrganisationRole;
use App\Models\GitHubInstallation;
use App\Models\JiraProjectLink;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Services\ProjectService;
use App\Services\Repositories\RepositoryAccess;
use App\Services\Tasks\TaskRepositories;
use App\Services\Tasks\TicketPicker;
use App\Services\Tasks\TicketReference;
use App\Services\Workflows\WorkflowService;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** A team on Jira, GitHub and gitlab.com, with Sam signed in to each. */
function pickerTeam(OrganisationRole $role = OrganisationRole::Developer): array
{
    $sam = User::factory()->create(['name' => 'Sam Okafor', 'github_username' => 'sam-dev', 'github_user_id' => fake()->unique()->numberBetween(1000, 999999)]);
    $organisation = Organisation::factory()->create(['jira_cloud_id' => 'cloud-1', 'jira_site_url' => 'https://acme.atlassian.net', 'jira_site_name' => 'Acme']);
    $organisation->members()->attach($sam->id, ['role' => $role]);
    $organisation->jiraConnections()->create(['user_id' => $sam->id, 'access_token' => 'at', 'refresh_token' => 'rt', 'expires_at' => now()->addHour()]);
    $project = Project::factory()->for($organisation)->create();
    $project->jiraLinks()->create(['jira_project_key' => 'SHOP']);
    $shop = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);
    $api = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/api']);
    $connection = $organisation->gitlabConnections()->create([
        'user_id' => $sam->id, 'host' => 'gitlab.com', 'token' => 'glpat-abcdefghijklmnop-1', 'token_hint' => '1',
        'gitlab_user_id' => 9, 'gitlab_username' => 'sam', 'scopes' => ['api'], 'verified_at' => now(),
    ]);
    $site = $project->repositories()->create([
        'provider' => ProjectRepository::PROVIDER_GITLAB, 'gitlab_connection_id' => $connection->id, 'gitlab_host' => 'gitlab.com',
        'gitlab_project_id' => 77, 'full_name' => 'acme/web/site', 'default_branch' => 'main', 'private' => true,
    ]);

    return [$sam, $project, $shop, $api, $site];
}

function pickerJira(string $key, array $fields = []): array
{
    return ['key' => $key, 'fields' => array_replace([
        'summary' => 'Fix VAT rounding', 'status' => ['name' => 'To Do', 'statusCategory' => ['key' => 'new']], 'issuetype' => ['name' => 'Bug'],
        'project' => ['key' => explode('-', $key)[0]], 'assignee' => ['displayName' => 'Samuel O.'], 'reporter' => ['displayName' => 'Priya'],
        'priority' => ['name' => 'High'], 'labels' => [], 'updated' => '2026-12-20T10:00:00.000+0000', 'description' => null, 'attachment' => [],
    ], $fields)];
}

/** Answers for one Jira ticket and one issue on each Git host. $mine is what Jira says to "assigned to me". */
function pickerServices(array $jira = [], bool $mine = true, array $github = [], array $gitlab = []): void
{
    $ticket = pickerJira('SHOP-12', $jira);
    $issue = array_replace([
        'number' => 7, 'title' => 'Gift wrap option', 'body' => 'Let people add gift wrap.', 'state' => 'open', 'html_url' => 'https://github.com/acme/shop/issues/7',
        'user' => ['login' => 'octocat'], 'labels' => [['name' => 'bug']], 'assignees' => [['login' => 'sam-dev']], 'comments' => 0, 'updated_at' => '2026-12-20T09:00:00Z',
    ], $github);
    $gitlabIssue = array_replace([
        'iid' => 7, 'title' => 'Contact form', 'description' => 'It sends to the old inbox.', 'state' => 'opened', 'web_url' => 'https://gitlab.com/acme/web/site/-/issues/7',
        'author' => ['username' => 'riley'], 'labels' => [], 'assignees' => [], 'user_notes_count' => 0, 'updated_at' => '2026-12-20T08:00:00Z',
    ], $gitlab);

    Http::preventStrayRequests();
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test'], 201),
        'api.github.com/repos/acme/shop/issues/7' => Http::response($issue),
        'api.github.com/repos/*/issues/*' => Http::response(['message' => 'Not Found'], 404),
        'gitlab.com/api/v4/projects/77/issues/7' => Http::response($gitlabIssue),
        'gitlab.com/api/v4/projects/77/issues/*' => Http::response(['message' => '404 Not found'], 404),
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/SHOP-12*' => Http::response($ticket),
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/*' => Http::response(['errorMessages' => ['Issue does not exist']], 404),
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/search/jql' => Http::response(['issues' => $mine ? [$ticket] : [], 'isLast' => true]),
        '*' => Http::response([], 500),
    ]);
}

function pick(Project $project, User $user, string $text, ?string $source = null): array
{
    return app(TicketPicker::class)->find($project->load('organisation'), $user, TicketReference::parse($text), $source);
}

beforeEach(function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    config()->set('services.github', ['app_id' => '12345', 'app_slug' => 'pilot', 'client_id' => 'Iv1', 'client_secret' => 'x',
        'private_key' => base64_encode($pem), 'api_url' => 'https://api.github.com', 'web_url' => 'https://github.com']);
    config()->set('services.atlassian', ['client_id' => 'atl', 'client_secret' => 's', 'auth_url' => 'https://auth.atlassian.com', 'api_url' => 'https://api.atlassian.com']);
});

afterEach(fn () => RepositoryAccess::actAs(null));

test('links, keys and references are recognised', function (string $text, ?array $expected) {
    $reference = TicketReference::parse($text);

    expect($reference === null ? null : array_filter([$reference->source, $reference->key, $reference->repository, $reference->number, $reference->host, $reference->pullRequest ?: null]))
        ->toEqual($expected);
})->with([
    ['https://acme.atlassian.net/browse/SHOP-12', ['jira', 'SHOP-12', 4 => 'acme.atlassian.net']],
    ['https://acme.atlassian.net/browse/shop-12?focusedCommentId=9#x', ['jira', 'SHOP-12', 4 => 'acme.atlassian.net']],
    ['https://acme.atlassian.net/jira/software/projects/SHOP/boards/1?selectedIssue=SHOP-12', ['jira', 'SHOP-12', 4 => 'acme.atlassian.net']],
    ['https://acme.atlassian.net/jira/software/c/projects/SHOP/issues/SHOP-12', ['jira', 'SHOP-12', 4 => 'acme.atlassian.net']],
    [' shop-12 ', ['jira', 'SHOP-12']],
    ['https://github.com/acme/shop/issues/7#issuecomment-1', ['github', 2 => 'acme/shop', 3 => 7, 4 => 'github.com']],
    ['https://www.github.com/acme/shop/pull/7/files', ['github', 2 => 'acme/shop', 3 => 7, 4 => 'github.com', 5 => true]],
    ['https://gitlab.com/acme/web/site/-/issues/7', ['gitlab', 2 => 'acme/web/site', 3 => 7, 4 => 'gitlab.com']],
    ['https://gitlab.com/acme/web/site/-/work_items/7', ['gitlab', 2 => 'acme/web/site', 3 => 7, 4 => 'gitlab.com']],
    ['https://git.drupalcode.org/project/pathauto/issues/7', ['gitlab', 2 => 'project/pathauto', 3 => 7, 4 => 'git.drupalcode.org']],
    ['https://gitlab.com/acme/web/site/-/merge_requests/3', ['gitlab', 2 => 'acme/web/site', 3 => 3, 4 => 'gitlab.com', 5 => true]],
    ['acme/shop#7', [2 => 'acme/shop', 3 => 7]],
    ['shop#7', [2 => 'shop', 3 => 7]],
    ['https://github.com/acme/shop', null],
    ['https://example.com/anything', null],
    ['gift wrap', null],
    ['#7', null],
]);

test('a pasted Jira link finds the ticket, with its status, assignee and suggested repository', function () {
    [$sam, $project, $shop, $api] = pickerTeam();
    $api->update(['jira_labels' => ['Backend']]);
    pickerServices(['labels' => ['backend']]);

    $ticket = pick($project, $sam, 'https://acme.atlassian.net/browse/SHOP-12')['ticket'];

    expect($ticket)->toMatchArray(['reference' => 'SHOP-12', 'title' => 'Fix VAT rounding', 'status' => 'To Do', 'assignee' => 'Samuel O.', 'priority' => 'High', 'task' => null, 'pickup_blocked' => null])
        ->and($ticket['suggested']['repository']->is($api))->toBeTrue();
});

test('with no rule to go on, no repository is guessed', function () {
    [$sam, $project] = pickerTeam();
    pickerServices();

    expect(pick($project, $sam, 'SHOP-12')['ticket']['suggested'])->toBe(['repository' => null, 'reason' => null]);
});

test('a rule that sends a ticket to a repository the person cannot open suggests nothing', function () {
    [$sam, $project, $shop, $api] = pickerTeam();
    $project->organisation->forceFill(['repository_access' => 'provider'])->save();
    $project->jiraLinks()->update(['default_repository_id' => $api->id]);
    DB::table('repository_access')->insert(['project_repository_id' => $shop->id, 'user_id' => $sam->id, 'permission' => 'write', 'allowed' => true, 'checked_at' => now()]);
    pickerServices();
    RepositoryAccess::actAs($sam);

    expect(pick($project, $sam, 'SHOP-12')['ticket']['suggested'])->toBe(['repository' => null, 'reason' => null]);
});

test('GitHub and GitLab issues are found by link and reference, in their own repository', function () {
    [$sam, $project, $shop, , $site] = pickerTeam();
    pickerServices();

    foreach (['https://github.com/Acme/Shop/issues/7', 'acme/shop#7', 'shop#7'] as $text) {
        expect(pick($project, $sam, $text)['ticket'])->toMatchArray(['source' => 'github', 'reference' => 'acme/shop#7', 'status' => 'Open', 'pickup_blocked' => null]);
    }

    $gitlab = pick($project, $sam, 'https://gitlab.com/acme/web/site/-/issues/7')['ticket'];
    expect($gitlab)->toMatchArray(['source' => 'gitlab', 'reference' => 'acme/web/site#7', 'pickup_blocked' => null])
        ->and($gitlab['suggested']['repository']->is($site))->toBeTrue();
});

test('links Pilot cannot use say why', function (string $text, string $message) {
    [$sam, $project] = pickerTeam();
    pickerServices();

    $found = pick($project, $sam, $text);

    expect($found['ticket'])->toBeNull()->and($found['error'])->toContain($message);
})->with([
    'another Jira site' => ['https://other.atlassian.net/browse/SHOP-12', 'isn\'t to a ticket on your team\'s Jira site'],
    'a Jira project that isn\'t linked' => ['OPS-3', 'its Jira project isn\'t linked'],
    'a ticket that isn\'t there' => ['SHOP-99', 'SHOP-99 wasn\'t found'],
    'a pull request' => ['https://github.com/acme/shop/pull/7', 'pull request, not a ticket'],
    'a merge request' => ['https://gitlab.com/acme/web/site/-/merge_requests/7', 'merge request, not a ticket'],
    'an issue that isn\'t there' => ['acme/shop#99', 'Issue #99 wasn\'t found'],
    'a repository that isn\'t connected' => ['https://github.com/acme/secret/issues/7', 'isn\'t one of the repositories you can open'],
    'the right path on another GitLab' => ['https://git.drupalcode.org/acme/web/site/-/issues/7', 'isn\'t one of the repositories you can open'],
]);

test('a repository the person cannot open answers exactly like one that is not connected', function () {
    [$sam, $project, $shop] = pickerTeam();
    $project->organisation->forceFill(['repository_access' => 'provider'])->save();
    pickerServices();
    RepositoryAccess::actAs($sam);

    $hidden = pick($project, $sam, 'https://github.com/acme/shop/issues/7')['error'];
    $unknown = pick($project, $sam, 'https://github.com/acme/nope/issues/7')['error'];

    expect(str_replace('acme/shop', 'X', $hidden))->toBe(str_replace('acme/nope', 'X', $unknown));
    Http::assertNothingSent();
});

test('a ticket that is already a task offers that task, and picking it up opens it', function () {
    [$sam, $project, $shop] = pickerTeam();
    $task = Task::factory()->for($project)->create(['source' => Task::SOURCE_GITHUB_ISSUE, 'external_id' => 'acme/shop#7', 'project_repository_id' => $shop->id, 'created_by' => $sam->id]);
    pickerServices();

    $ticket = pick($project, $sam, 'acme/shop#7')['ticket'];

    expect($ticket['task']->is($task))->toBeTrue()
        ->and(app(TicketPicker::class)->pickUp($project, $sam, $ticket, $shop)->is($task))->toBeTrue()
        ->and(Task::query()->count())->toBe(1);
});

test('a task the person cannot open is never offered or named, and the ticket cannot be picked up twice', function () {
    [$sam, $project, $shop, $api] = pickerTeam();
    $project->organisation->forceFill(['repository_access' => 'provider'])->save();
    DB::table('repository_access')->insert(['project_repository_id' => $shop->id, 'user_id' => $sam->id, 'permission' => 'write', 'allowed' => true, 'checked_at' => now()]);
    Task::factory()->for($project)->create(['title' => 'Secret payroll work', 'source' => Task::SOURCE_JIRA, 'external_id' => 'SHOP-12', 'project_repository_id' => $api->id]);
    pickerServices();
    RepositoryAccess::actAs($sam);

    $ticket = pick($project, $sam, 'SHOP-12')['ticket'];

    expect($ticket['task'])->toBeNull()->and($ticket['task_id'])->toBeNull()
        ->and($ticket['pickup_blocked']['label'])->toBe('Already a task')
        ->and(json_encode($ticket))->not->toContain('payroll')->not->toContain('acme/api')
        ->and(fn () => app(TicketPicker::class)->pickUp($project, $sam, $ticket, $shop))->toThrow(InvalidArgumentException::class);
});

test('a Jira ticket assigned to someone else stays theirs', function () {
    pickerServices(['assignee' => ['displayName' => 'Priya Shah']], mine: false);

    [$sam, $project] = pickerTeam();
    expect(pick($project, $sam, 'SHOP-12')['ticket']['pickup_blocked']['title'])->toContain('Priya Shah');

    // Unassigned: a developer's ticket list never offers it, an admin's does.
    [$sam, $project] = pickerTeam();
    Http::swap(new Factory);
    pickerServices(['assignee' => null], mine: false);
    expect(pick($project, $sam, 'SHOP-12')['ticket']['pickup_blocked']['label'])->toBe('Not assigned to you');

    [$admin, $project] = pickerTeam(OrganisationRole::Admin);
    expect(pick($project, $admin, 'SHOP-12')['ticket']['pickup_blocked'])->toBeNull();
});

test('finished tickets and a repository\'s own issue rules are respected', function () {
    [$sam, $project, $shop] = pickerTeam();
    pickerServices(['status' => ['name' => 'Done', 'statusCategory' => ['key' => 'done']]], github: ['state' => 'closed']);
    expect(pick($project, $sam, 'SHOP-12')['ticket']['pickup_blocked']['label'])->toBe('Done in Jira')
        ->and(pick($project, $sam, 'acme/shop#7')['ticket']['pickup_blocked']['label'])->toBe('Closed');

    Http::swap(new Factory);
    pickerServices();
    $shop->update(['issue_labels' => ['pilot']]);
    expect(pick($project, $sam, 'acme/shop#7')['ticket']['pickup_blocked']['title'])->toContain('only takes issues labelled pilot');

    $shop->update(['issue_labels' => ['Bug']]);
    expect(pick($project, $sam, 'acme/shop#7')['ticket']['pickup_blocked'])->toBeNull();

    $shop->update(['show_issues' => false]);
    expect(pick($project, $sam, 'acme/shop#7')['ticket']['pickup_blocked']['label'])->toBe('Issues turned off');
});

test('picking up uses the chosen repositories and workflow, and changes nothing in Jira', function () {
    [$sam, $project, $shop, $api] = pickerTeam();
    $api->update(['jira_labels' => ['backend']]);
    pickerServices(['labels' => ['backend']]);

    $ticket = pick($project, $sam, 'SHOP-12')['ticket'];
    $task = app(TicketPicker::class)->pickUp($project, $sam, $ticket, $shop, [$api]);

    expect($task->project_repository_id)->toBe($shop->id)
        ->and($task->repositories()->pluck('full_name')->all())->toEqualCanonicalizing(['acme/shop', 'acme/api'])
        ->and($task->external_id)->toBe('SHOP-12')->and($task->created_by)->toBe($sam->id);
    // No status is set for "Picked up", so Pilot reads the ticket and leaves it alone.
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'atlassian.com') && $request->method() !== 'GET' && ! str_ends_with($request->url(), '/search/jql'));
});

test('a bare number looks in every repository and linked Jira project', function () {
    [$sam, $project] = pickerTeam();
    pickerServices();

    $list = app(TicketPicker::class)->list($project->load('organisation'), $sam, 'all', '#7');
    expect(collect($list['tickets'])->pluck('reference')->all())->toContain('acme/shop#7', 'acme/web/site#7');

    $github = app(TicketPicker::class)->list($project, $sam, 'github', '7');
    expect(collect($github['tickets'])->pluck('reference')->all())->toBe(['acme/shop#7']);
});

test('New task opens on ticket pickup, with describing the work beside it', function () {
    [$sam, $project] = pickerTeam();

    $this->actingAs($sam)->get(route('tasks.new'))->assertOk()
        ->assertSeeInOrder(['Pick up a ticket', 'Describe a new task'])
        ->assertSee('Title, number or link')
        ->assertSee('source=jira', false)->assertSee('source=github', false)->assertSee('source=gitlab', false)
        ->assertSee(e(route('tasks.new.tickets')), false);
    $this->get(route('tasks.create'))->assertOk()->assertSee('data-start-tabs', false)->assertSee('What do you want to achieve?');

    // One button in the sidebar, and it opens the choice.
    $this->get(route('tasks.index'))->assertSee('href="'.route('tasks.new').'"', false);
});

test('only connected sources are offered, and a team with none goes straight to describing the work', function () {
    [$sam, $project, $shop, $api, $site] = pickerTeam();
    $project->organisation->update(['jira_cloud_id' => null, 'jira_site_url' => null]);
    $site->delete();

    // One source left, so there is nothing to choose between.
    $this->actingAs($sam)->get(route('tasks.new'))->assertOk()->assertDontSee('aria-label="Ticket source"', false);

    ProjectRepository::query()->update(['show_issues' => false]);
    $this->get(route('tasks.new', ['repository' => $shop->id]))->assertRedirect(route('tasks.create', ['repository' => $shop->id]));
    // Asking for a ticket there says what is missing. Sam can't connect anything for the team, so gets no buttons.
    $this->get(route('tasks.create'))->assertOk()->assertSee(route('tasks.new', ['connect' => 1]), false);
    $this->get(route('tasks.new', ['connect' => 1]))->assertOk()->assertSee('An owner or admin can connect Jira')->assertDontSee('data-connect=', false);
});

test('an owner whose team has no ticket source can connect Jira from the ticket tab', function () {
    [$sam, $project] = pickerTeam(OrganisationRole::Owner);
    config()->set('services.atlassian.client_id', 'id');
    config()->set('services.atlassian.client_secret', 'secret');
    $project->organisation->update(['jira_cloud_id' => null, 'jira_site_url' => null]);
    ProjectRepository::query()->update(['show_issues' => false]);

    $this->actingAs($sam)->get(route('tasks.new', ['connect' => 1]))->assertOk()
        ->assertSee('Connect Jira')->assertSee('data-connect="issues"', false)->assertDontSee('Title, number or link');
});

test('someone with no linked account is shown how to link one, not an empty list', function () {
    [$sam, $project, $shop] = pickerTeam();
    $sam->update(['github_username' => null, 'github_user_id' => null]);
    $project->organisation->jiraConnections()->delete();
    // A teammate's GitLab token is not Sam's.
    $project->organisation->gitlabConnections()->update(['user_id' => User::factory()->create()->id]);

    $this->actingAs($sam)->get(route('tasks.new'))->assertOk()
        ->assertSeeInOrder(['data-connect="jira"', 'data-connect="github"', 'data-connect="gitlab"'], false)
        ->assertSee('Describe a new task')->assertDontSee('Title, number or link');

    // Pasting a link needs no account, and a search or link that is already under way isn't interrupted.
    $this->get(route('tasks.new', ['search' => 1]))->assertOk()->assertSee('Title, number or link');
    pickerServices();
    $this->get(route('tasks.new', ['q' => 'acme/shop#7']))->assertOk()->assertSee('Gift wrap option');

    // One linked account is enough for the list.
    $sam->update(['github_username' => 'sam-dev']);
    $this->get(route('tasks.new'))->assertOk()->assertSee('Title, number or link')->assertDontSee('data-connect-tickets', false);
});

test('linking an account from New task comes back to New task', function () {
    [$sam] = pickerTeam();
    $back = route('tasks.new', ['connect' => 1]);

    $this->actingAs($sam)->post(route('settings.account.github'), ['new_task' => 1])->assertRedirectContains('github.com');
    $this->get(route('settings.account.github.callback', ['state' => session('github_account_link.state')]))->assertRedirect($back)->assertSessionHas('error');
    $this->withSession(['jira_connect' => ['organisation_id' => 1, 'state' => 's', 'new_task' => true]])
        ->get(route('jira.callback', ['state' => 's', 'error' => 'access_denied']))->assertRedirect($back)->assertSessionHas('error');
});

test('the list shows each ticket\'s status and assignee, and opens a task that already exists', function () {
    [$sam, $project, $shop] = pickerTeam(OrganisationRole::Admin);
    $task = Task::factory()->for($project)->create(['source' => Task::SOURCE_GITHUB_ISSUE, 'external_id' => 'acme/shop#7', 'project_repository_id' => $shop->id, 'created_by' => $sam->id]);
    pickerServices();

    $this->actingAs($sam)->get(route('tasks.new.tickets', ['q' => '7']))->assertOk()
        ->assertSee('Gift wrap option')->assertSee('@sam-dev')->assertSee('Open')
        ->assertSee(route('projects.tasks.show', [$project, $task]))
        ->assertSee('Contact form')->assertSee('Unassigned');
});

test('a pasted link opens the ticket ready to pick up', function () {
    [$sam, $project, $shop, $api] = pickerTeam();
    $project->jiraLinks()->update(['default_repository_id' => $shop->id]);
    pickerServices(['labels' => []]);

    $this->actingAs($sam)->get(route('tasks.new', ['q' => 'https://acme.atlassian.net/browse/SHOP-12']))->assertOk()
        ->assertSee('data-pick-up-ticket="SHOP-12"', false)->assertSee('Fix VAT rounding')->assertSee('Samuel O.')->assertSee('High')
        ->assertSee('data-repository-chip="'.$shop->id.'"', false)
        ->assertSee('Suggested because SHOP tickets go there.')
        ->assertSee('Its status and assignee in Jira stay as they are.')
        ->assertSee('Pick up and start planning');

    $this->post(route('tasks.new.store'), ['ticket' => 'SHOP-12', 'source' => 'jira', 'repository_id' => $shop->id, 'also' => [$api->id]])
        ->assertRedirect(route('projects.tasks.show', [$project, Task::sole()]));
    expect(Task::sole()->repositories()->pluck('full_name')->all())->toBe(['acme/shop', 'acme/api']);
});

test('GitHub and GitLab issues are picked up in their own repository, with whatever else was chosen added to it', function (string $text, string $source, string $reference) {
    [$sam, $project, $shop, $api, $site] = pickerTeam();
    pickerServices();

    $this->actingAs($sam)->get(route('tasks.new', ['q' => $text]))->assertOk()->assertSee('data-main="'.($source === 'github' ? $shop : $site)->id.'"', false);
    $this->post(route('tasks.new.store'), ['ticket' => $reference, 'source' => $source, 'repository_id' => $api->id])->assertRedirect();

    $task = Task::sole();
    expect($task->external_id)->toBe($reference)->and($task->project_repository_id)->toBe(($source === 'github' ? $shop : $site)->id)
        ->and($task->repositories->contains($api))->toBeTrue();
})->with([
    'GitHub' => ['https://github.com/acme/shop/issues/7', 'github', 'acme/shop#7'],
    'GitLab' => ['https://gitlab.com/acme/web/site/-/issues/7', 'gitlab', 'acme/web/site#7'],
]);

test('the page says what will happen to the Jira ticket before it is picked up', function () {
    [$sam, $project, $shop] = pickerTeam();
    $project->jiraLinks()->update(['default_repository_id' => $shop->id, 'status_moves' => json_encode(['picked_up' => '3'])]);
    // First, because pickerServices() ends with an answer for anything else.
    Http::fake(['api.atlassian.com/ex/jira/cloud-1/rest/api/3/project/SHOP/statuses' => Http::response([['name' => 'Bug', 'statuses' => [['id' => '3', 'name' => 'Doing', 'statusCategory' => ['key' => 'indeterminate']]]]])]);
    pickerServices();
    // A move always waits for a person (A69), so the page says the same whatever the workflow does with comments.
    foreach (['suggest', 'automatic'] as $updates) {
        changeWorkflow($shop, $sam, ['tickets' => ['updates' => $updates]]);
        $this->actingAs($sam)->get(route('tasks.new', ['q' => 'SHOP-12']))->assertOk()->assertSee('Pilot suggests moving SHOP-12 to')->assertSee('Doing')->assertSee('waits for you to accept');
    }
});

test('what happens in Jira follows the workflow each repository brings', function () {
    [$sam, $project, $shop, $api] = pickerTeam();
    $project->jiraLinks()->update(['default_repository_id' => $shop->id]);
    Http::fake(['api.atlassian.com/ex/jira/cloud-1/rest/api/3/project/SHOP/statuses' => Http::response([['name' => 'Bug', 'statuses' => [['id' => '3', 'name' => 'Doing', 'statusCategory' => ['key' => 'indeterminate']]]]])]);
    pickerServices();
    $service = app(WorkflowService::class);
    $own = $service->create($project->organisation, $sam, 'By itself');
    $api->update(['workflow_id' => $own->id]);
    $step = fn (string $moves) => ['jira' => [...array_fill_keys(JiraProjectLink::STAGES, ['moves' => 'ask', 'comments' => 'ask', 'assign' => false, 'projects' => []]),
        'picked_up' => ['moves' => $moves, 'comments' => 'ask', 'assign' => $moves === 'automatic', 'projects' => ['SHOP' => ['status' => '3', 'comment' => false]]]]];
    changeWorkflow($shop, $sam, $step('ask'));
    changeWorkflow($api->fresh(), $sam, $step('automatic'));

    $asks = 'Pilot suggests moving SHOP-12 to Doing in Jira, and waits for you to accept.';
    $page = $this->actingAs($sam)->get(route('tasks.new', ['q' => 'SHOP-12']))->assertOk()->assertSee($asks);
    preg_match('/data-workflow-policies>(.*?)<\/script>/s', $page->getContent(), $json);
    $pickup = json_decode(trim($json[1]), true)['pickup'];

    expect($pickup[$service->workflowFor($shop->fresh())->id])->toStartWith($asks)
        ->and($pickup[$own->id])->toBe('Pilot moves SHOP-12 to Doing and assigns it to you in Jira by itself, and asks you first if the ticket is somewhere unexpected.');
    // Reading the page changes nothing in Jira.
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/issue/') && $request->method() !== 'GET');
});

test('an open task with a similar title is pointed out, without standing in the way of picking the ticket up', function () {
    [$sam, $project, $shop, $api] = pickerTeam();
    $project->jiraLinks()->update(['default_repository_id' => $shop->id]);
    pickerServices();
    $title = pickerJira('SHOP-12')['fields']['summary'];
    $task = fn (string $name, array $extra = []) => Task::factory()->for($extra['project'] ?? $project)->create(['title' => $name, 'project_repository_id' => $shop->id, 'created_by' => $sam->id, ...Arr::except($extra, 'project')]);
    $similar = $task("The {$title}!");
    $quiet = [
        $task('Rounding'),
        $task($title, ['source' => Task::SOURCE_JIRA, 'external_id' => 'SHOP-99']),
        $task($title, ['status' => Task::STATUS_MERGED]),
        $task($title, ['project' => Project::factory()->create(), 'project_repository_id' => null]),
    ];

    $html = $this->actingAs($sam)->get(route('tasks.new', ['q' => 'SHOP-12']))->assertOk()
        ->assertSee('A task with a similar title is already open')->assertSee('Pick up and start planning')->getContent();
    $notice = Str::between($html, 'data-similar-tasks', '<form');
    expect($notice)->toContain(route('projects.tasks.show', [$project, $similar]));
    foreach ($quiet as $other) {
        expect($notice)->not->toContain("/tasks/{$other->id}\"");
    }

    // The same title never makes it the same ticket.
    $this->post(route('tasks.new.store'), ['ticket' => 'SHOP-12', 'source' => 'jira', 'repository_id' => $shop->id])->assertSessionHasNoErrors();
    expect(Task::where('external_id', 'SHOP-12')->count())->toBe(1);
});

test('a ticket that is already a task is offered as that task, and posting again makes no second one', function () {
    [$sam, $project, $shop] = pickerTeam();
    $task = Task::factory()->for($project)->create(['source' => Task::SOURCE_JIRA, 'external_id' => 'SHOP-12', 'project_repository_id' => $shop->id, 'created_by' => $sam->id]);
    pickerServices();

    $this->actingAs($sam)->get(route('tasks.new', ['q' => 'shop-12']))->assertOk()
        ->assertSee('This ticket is already a task in Pilot')->assertSee(route('projects.tasks.show', [$project, $task]))->assertDontSee('Pick up and start planning');
    $this->post(route('tasks.new.store'), ['ticket' => 'SHOP-12', 'source' => 'jira', 'repository_id' => $shop->id])
        ->assertRedirect(route('projects.tasks.show', [$project, $task]))->assertSessionHas('status');
    expect(Task::query()->count())->toBe(1);
});

test('a plan made ahead overnight is handed over with its own repository', function () {
    [$sam, $project, $shop, $api] = pickerTeam();
    $task = Task::factory()->for($project)->create(['source' => Task::SOURCE_JIRA, 'external_id' => 'SHOP-12', 'project_repository_id' => $shop->id, 'planned_ahead_at' => now()]);
    pickerServices();

    $this->actingAs($sam)->get(route('tasks.new', ['q' => 'SHOP-12']))->assertOk()->assertSee('data-planned-ahead', false)->assertDontSee('data-start-repositories', false);
    $this->post(route('tasks.new.store'), ['ticket' => 'SHOP-12', 'source' => 'jira'])->assertRedirect(route('projects.tasks.show', [$project, $task]));
    expect($task->fresh())->picked_up_at->not->toBeNull()->created_by->toBe($sam->id)->project_repository_id->toBe($shop->id);
});

test('the server refuses what the page would not offer', function () {
    [$sam, $project, $shop, $api] = pickerTeam();
    pickerServices(['assignee' => ['displayName' => 'Priya Shah']], mine: false, github: ['state' => 'closed']);
    $from = fn () => $this->actingAs($sam)->from(route('tasks.new'));

    $from()->post(route('tasks.new.store'), ['ticket' => 'SHOP-12', 'source' => 'jira', 'repository_id' => $shop->id])->assertSessionHas('error');
    $from()->post(route('tasks.new.store'), ['ticket' => 'acme/shop#7', 'source' => 'github'])->assertSessionHas('error');
    $from()->post(route('tasks.new.store'), ['ticket' => 'acme/secret#7', 'source' => 'github'])->assertSessionHas('error');
    expect(Task::query()->count())->toBe(0);

    // A Jira ticket needs a repository, and one the person can't open doesn't exist for them.
    Http::swap(new Factory);
    pickerServices();
    $from()->post(route('tasks.new.store'), ['ticket' => 'SHOP-12', 'source' => 'jira'])->assertSessionHas('error', 'Choose at least one repository.');
    $project->organisation->forceFill(['repository_access' => 'provider'])->save();
    DB::table('repository_access')->insert(['project_repository_id' => $shop->id, 'user_id' => $sam->id, 'permission' => 'write', 'allowed' => true, 'checked_at' => now()]);
    $from()->post(route('tasks.new.store'), ['ticket' => 'SHOP-12', 'source' => 'jira', 'repository_id' => $api->id])->assertSessionHasErrors(['repository_id' => TaskRepositories::UNAVAILABLE]);
    $this->get(route('tasks.new', ['q' => 'SHOP-12']))->assertOk()->assertDontSee('acme/api');
    expect(Task::query()->count())->toBe(0);
});

test('people who cannot start tasks, and other teams, get nothing', function () {
    [$sam, $project, $shop] = pickerTeam();
    pickerServices();

    foreach ([OrganisationRole::Viewer, OrganisationRole::Reviewer] as $role) {
        $person = User::factory()->create();
        $project->organisation->members()->attach($person->id, ['role' => $role]);
        $this->actingAs($person)->get(route('tasks.new'))->assertForbidden();
        $this->get(route('tasks.new.tickets'))->assertForbidden();
        $this->post(route('tasks.new.store'), ['ticket' => 'SHOP-12', 'source' => 'jira', 'repository_id' => $shop->id])->assertForbidden();
    }

    [$rival] = pickerTeam();
    $this->actingAs($rival)->post(route('tasks.new.store'), ['ticket' => 'SHOP-12', 'source' => 'jira', 'repository_id' => $shop->id])->assertSessionHasErrors(['repository_id' => TaskRepositories::UNAVAILABLE]);
    expect(Task::query()->count())->toBe(0);
});

test('without a linked Atlassian account, a Jira link says how to link one', function () {
    [$sam, $project] = pickerTeam();
    $project->organisation->jiraConnections()->delete();
    pickerServices();

    $this->actingAs($sam)->get(route('tasks.new', ['q' => 'SHOP-12']))->assertOk()->assertSee('Link your Atlassian account')->assertSee(route('settings.jira'));
    $this->get(route('tasks.new', ['q' => 'https://example.com/x']))->assertOk()->assertSee('That isn&#039;t a link to a ticket', false);
});

test('a repository\'s menu opens pickup for that repository', function () {
    [$sam, $project, $shop] = pickerTeam();
    pickerServices();

    $this->actingAs($sam)->get(route('repositories.index'))->assertOk()->assertSee(route('tasks.new', ['repository' => $shop->id]));
    $this->get(route('tasks.new', ['repository' => $shop->id]))->assertOk()->assertSee('data-pick-up-repository', false);
    // The Jira ticket has no rule of its own, so the repository someone came from is the one offered.
    $this->get(route('tasks.new', ['repository' => $shop->id, 'q' => 'SHOP-12']))->assertSee('data-repository-chip="'.$shop->id.'"', false);
});

/** Turns on "follow GitHub and GitLab", with what the host last said about each repository. */
function pickerFollowsHosts(Project $project, User $user, array $allowed, ?DateTimeInterface $checked = null): void
{
    $project->organisation->forceFill(['repository_access' => 'provider'])->save();
    foreach ($allowed as $repository) {
        DB::table('repository_access')->insert(['project_repository_id' => $repository->id, 'user_id' => $user->id, 'permission' => 'write', 'allowed' => true, 'checked_at' => $checked ?? now()]);
    }
}

test('one repository that can no longer be used stops the pickup, and keeps the rest of the form', function (string $why) {
    [$sam, $project, $shop, $api, $site] = pickerTeam();
    [, , $theirs] = pickerTeam();
    $workflow = app(WorkflowService::class)->defaultFor($project->organisation);
    $id = $api->id;
    pickerServices();
    match ($why) {
        'removed' => $api->delete(),
        'hidden' => pickerFollowsHosts($project, $sam, [$shop, $site]),
        'another team' => $id = $theirs->id,
        'never existed' => $id = 999999,
    };

    $response = $this->actingAs($sam)->post(route('tasks.new.store'), [
        'ticket' => 'SHOP-12', 'source' => 'jira', 'repository_id' => $shop->id, 'also' => [$id, $site->id], 'workflow_id' => $workflow->id, 'overnight' => '1',
    ])->assertRedirect(route('tasks.new', ['q' => 'SHOP-12', 'source' => 'jira']));
    expect(Task::query()->count())->toBe(0);

    // The same words whatever the reason, so a hidden repository is never given away.
    $html = $this->get($response->headers->get('Location'))->assertOk()
        ->assertSee(e(TaskRepositories::UNAVAILABLE), false)
        ->assertSeeInOrder(['data-repository-chip="'.$shop->id.'"', 'data-repository-chip="'.$site->id.'"'], false)
        ->assertDontSee('data-repository-chip="'.$id.'"', false)
        ->getContent();
    expect($html)->toMatch('/name="overnight"[^>]*checked/');

    // Sent again with what is left, it starts on exactly those.
    $this->post(route('tasks.new.store'), ['ticket' => 'SHOP-12', 'source' => 'jira', 'repository_id' => $shop->id, 'also' => [$site->id]])->assertSessionHasNoErrors();
    expect(Task::sole()->repositories()->pluck('full_name')->all())->toBe(['acme/shop', 'acme/web/site']);
})->with(['removed', 'hidden', 'another team', 'never existed']);

test('a main repository that has gone is not quietly replaced by the next one', function () {
    [$sam, $project, $shop, $api] = pickerTeam();
    pickerServices();
    $gone = $shop->id;
    $shop->delete();

    $this->actingAs($sam)->post(route('tasks.new.store'), ['ticket' => 'SHOP-12', 'source' => 'jira', 'repository_id' => $gone, 'also' => [$api->id]])->assertSessionHasErrors('repository_id');
    expect(Task::query()->count())->toBe(0);
});

test('access lost while the form was open is noticed, because the host is asked again', function () {
    [$sam, $project, $shop, $api] = pickerTeam();
    foreach ([$shop, $api] as $repository) {
        $repository->update(['github_installation_id' => $repository->github_installation_id ?? GitHubInstallation::factory()->for($project->organisation)->create()->id]);
    }
    pickerFollowsHosts($project, $sam, [$shop, $api], now()->subMinutes(RepositoryAccess::VERIFY_AFTER_MINUTES + 1));
    Http::fake([
        'api.github.com/repos/acme/shop/collaborators/sam-dev/permission' => Http::response(['permission' => 'write', 'role_name' => 'write', 'user' => ['id' => $sam->github_user_id, 'login' => 'sam-dev']]),
        'api.github.com/repos/acme/api/collaborators/sam-dev/permission' => Http::response(['message' => 'Not Found'], 404),
    ]);
    pickerServices();

    $this->actingAs($sam)->post(route('tasks.new.store'), ['ticket' => 'SHOP-12', 'source' => 'jira', 'repository_id' => $shop->id, 'also' => [$api->id]])->assertSessionHasErrors('repository_id');
    expect(Task::query()->count())->toBe(0);
    $this->get(route('tasks.new', ['q' => 'SHOP-12']))->assertOk()->assertDontSee('acme/api');
});

test('a workflow that has gone, or more repositories than a task can have, is refused with the form kept', function () {
    [$sam, $project, $shop, $api, $site] = pickerTeam();
    $more = ProjectRepository::factory()->count(3)->for($project)->create()->modelKeys();
    pickerServices();
    $this->actingAs($sam)->post(route('tasks.new.store'), ['ticket' => 'SHOP-12', 'source' => 'jira', 'repository_id' => $shop->id, 'workflow_id' => 999999])
        ->assertSessionHasErrors(['workflow_id' => WorkflowService::UNAVAILABLE])->assertSessionHasInput('repository_id', $shop->id);

    // Four added to an issue's own repository, and a fifth sent as the main one.
    $this->post(route('tasks.new.store'), ['ticket' => 'acme/shop#7', 'source' => 'github', 'repository_id' => $api->id, 'also' => [$site->id, ...$more]])->assertSessionHasErrors('repository_id');
    expect(Task::query()->count())->toBe(0);
});

test('what changed after the ticket was shown is checked again when it is picked up', function (string $change) {
    [$sam, $project, $shop] = pickerTeam();
    pickerServices();
    $github = in_array($change, ['closed', 'issues off', 'label rule'], true);
    $this->actingAs($sam)->get(route('tasks.new', ['q' => $github ? 'acme/shop#7' : 'SHOP-12']))->assertOk()->assertSee('Pick up and start planning');

    Http::swap(new Factory);
    match ($change) {
        'reassigned' => pickerServices(['assignee' => ['displayName' => 'Priya Shah']], mine: false),
        'done' => pickerServices(['status' => ['name' => 'Done', 'statusCategory' => ['key' => 'done']]]),
        'closed' => pickerServices(github: ['state' => 'closed']),
        default => pickerServices(),
    };
    match ($change) {
        'issues off' => $shop->update(['show_issues' => false]),
        'label rule' => $shop->update(['issue_labels' => ['pilot']]),
        'made a viewer' => $project->organisation->members()->updateExistingPivot($sam->id, ['role' => OrganisationRole::Viewer]),
        default => null,
    };

    $response = $this->post(route('tasks.new.store'), $github
        ? ['ticket' => 'acme/shop#7', 'source' => 'github', 'repository_id' => $shop->id]
        : ['ticket' => 'SHOP-12', 'source' => 'jira', 'repository_id' => $shop->id]);
    $change === 'made a viewer' ? $response->assertForbidden() : $response->assertSessionHas('error');
    expect(Task::query()->count())->toBe(0);
})->with(['reassigned', 'done', 'closed', 'issues off', 'label rule', 'made a viewer']);

test('a plan started overnight while someone was choosing is shown to them, not swapped for their choice', function () {
    [$sam, $project, $shop, $api] = pickerTeam();
    pickerServices();
    $task = Task::factory()->for($project)->create(['source' => Task::SOURCE_JIRA, 'external_id' => 'SHOP-12', 'project_repository_id' => $shop->id, 'planned_ahead_at' => now()]);

    $this->actingAs($sam)->post(route('tasks.new.store'), ['ticket' => 'SHOP-12', 'source' => 'jira', 'repository_id' => $shop->id, 'also' => [$api->id]])->assertSessionHas('error');
    expect($task->fresh()->picked_up_at)->toBeNull();
});

test('after the upgrade, repositories that were in different groups are all searched, and tasks from each are found', function () {
    [$sam, $project, $shop, $api, $site] = pickerTeam();
    $second = Project::factory()->for($project->organisation)->create();
    $third = Project::factory()->for($project->organisation)->create();
    $api->update(['project_id' => $second->id]);
    $site->update(['project_id' => $third->id]);
    $visible = Task::factory()->for($third)->create(['source' => Task::SOURCE_GITLAB_ISSUE, 'external_id' => 'acme/web/site#7', 'project_repository_id' => $site->id, 'created_by' => $sam->id]);
    Task::factory()->for($second)->create(['source' => Task::SOURCE_JIRA, 'external_id' => 'SHOP-12', 'title' => 'Hidden work', 'project_repository_id' => $api->id]);

    $migration = require database_path('migrations/2026_12_21_000300_merge_projects_into_one_per_team.php');
    (fn () => $this->mergeTeam($project->organisation_id))->call($migration);
    pickerFollowsHosts($project, $sam, [$shop, $site]);
    pickerServices();

    expect($project->organisation->projects()->count())->toBe(1);
    $this->actingAs($sam)->get(route('tasks.new.tickets', ['q' => '7']))->assertOk()->assertSee('Gift wrap option')->assertSee('Contact form')->assertSee(route('projects.tasks.show', [$project, $visible]));
    $this->get(route('tasks.new', ['q' => 'SHOP-12']))->assertOk()->assertSee('can&#039;t open', false)->assertDontSee('Hidden work')->assertDontSee('acme/api');

    // A repository's shortcut and a task across two former groups both work.
    $this->get(route('tasks.new', ['repository' => $site->id]))->assertOk()->assertSee('data-pick-up-repository', false);
    $this->post(route('tasks.new.store'), ['ticket' => 'acme/shop#7', 'source' => 'github', 'also' => [$site->id]])->assertSessionHasNoErrors();
    expect(Task::query()->where('external_id', 'acme/shop#7')->sole()->repositories()->pluck('full_name')->all())->toBe(['acme/shop', 'acme/web/site']);
});

test('nothing in Pilot gives a team a second group', function () {
    [$sam, $project] = pickerTeam();
    $projects = app(ProjectService::class);

    expect($projects->workspaceFor($project->organisation, $sam)->is($project))->toBeTrue()
        ->and($project->organisation->projects()->count())->toBe(1);

    // workspaceFor() is the only way in: TicketPicker::project() relies on it, so a new one has to be thought about there.
    $creates = collect(File::allFiles(app_path()))->reject(fn ($file) => $file->getFilename() === 'ProjectService.php')
        ->filter(fn ($file) => preg_match('/projects\(\)->(create|save|make|restore)|\bProject::(query\(\)->)?(create|forceCreate|firstOrCreate|withTrashed|onlyTrashed)|new Project\b(?!\w)|ProjectService::class\)->create|projects->create\(/', $file->getContents()));
    expect($creates->map->getRelativePathname()->values()->all())->toBe([]);
});
