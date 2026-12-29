<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\GitLabConnection;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Services\OrganisationService;
use App\Services\Repositories\RepositoryHealthScanner;
use App\Services\Tasks\RepositoryContext;
use App\Services\Tasks\RepositoryTools;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

const GITLAB_TOKEN = 'glpat-abcdefghijklmnop-9911';
const GITLAB_API = 'https://git.drupalcode.org/api/v4';

function gitlabTeam(OrganisationRole $role = OrganisationRole::Admin): array
{
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role]);
    $project = Project::factory()->for($organisation)->create(['name' => 'Modules']);

    return [$user, $organisation, $project];
}

function connectGitLab(Organisation $organisation, User $user, string $host = 'git.drupalcode.org'): GitLabConnection
{
    return $organisation->gitlabConnections()->create([
        'user_id' => $user->id, 'host' => $host, 'token' => GITLAB_TOKEN, 'token_hint' => '9911',
        'gitlab_user_id' => 501, 'gitlab_username' => 'chris', 'scopes' => ['api'], 'verified_at' => now(),
    ]);
}

function linkGitLabProject(Project $project, GitLabConnection $connection): ProjectRepository
{
    return $project->repositories()->create([
        'provider' => ProjectRepository::PROVIDER_GITLAB, 'gitlab_connection_id' => $connection->id, 'gitlab_host' => $connection->host,
        'gitlab_project_id' => 77, 'full_name' => 'project/pathauto_extra', 'default_branch' => '2.x', 'private' => false,
    ]);
}

function fakeGitLab(int $userStatus = 200, ?array $scopes = ['api']): void
{
    Http::preventStrayRequests();
    Http::fake([
        GITLAB_API.'/user' => Http::response($userStatus === 200 ? ['id' => 501, 'username' => 'chris'] : ['message' => '401 Unauthorized'], $userStatus),
        GITLAB_API.'/personal_access_tokens/self' => $scopes === null
            ? Http::response(['message' => '404 Not Found'], 404)
            : Http::response(['scopes' => $scopes, 'expires_at' => '2027-03-01']),
        GITLAB_API.'/projects?*' => Http::response([
            ['id' => 77, 'path_with_namespace' => 'project/pathauto_extra', 'default_branch' => '2.x'],
            ['id' => 78, 'path_with_namespace' => 'issue/pathauto_extra-3456789', 'default_branch' => '2.x'],
            ['id' => 79, 'path_with_namespace' => 'project/empty_module', 'default_branch' => null],
        ]),
        GITLAB_API.'/projects/77/repository/tree?*path=src*' => Http::response([
            ['name' => 'Form', 'type' => 'tree', 'path' => 'src/Form'],
            ['name' => 'Helper.php', 'type' => 'blob', 'path' => 'src/Helper.php'],
        ]),
        GITLAB_API.'/projects/77/repository/tree?*recursive=true*' => Http::response([
            ['name' => 'README.md', 'type' => 'blob', 'path' => 'README.md'],
            ['name' => 'pathauto_extra.info.yml', 'type' => 'blob', 'path' => 'pathauto_extra.info.yml'],
            ['name' => 'src', 'type' => 'tree', 'path' => 'src'],
            ['name' => 'Helper.php', 'type' => 'blob', 'path' => 'src/Helper.php'],
        ]),
        GITLAB_API.'/projects/77/repository/tree?*' => Http::response([
            ['name' => 'README.md', 'type' => 'blob', 'path' => 'README.md'],
            ['name' => 'pathauto_extra.info.yml', 'type' => 'blob', 'path' => 'pathauto_extra.info.yml'],
            ['name' => 'src', 'type' => 'tree', 'path' => 'src'],
        ]),
        GITLAB_API.'/projects/77/repository/files/README.md/raw?*' => Http::response("# Pathauto extra\nMore patterns."),
        GITLAB_API.'/projects/77/repository/files/pathauto_extra.info.yml/raw?*' => Http::response("name: Pathauto extra\ntype: module\ncore_version_requirement: ^10 || ^11\n"),
        GITLAB_API.'/projects/77/repository/files/*' => Http::response(['message' => '404 File Not Found'], 404),
        GITLAB_API.'/projects/77/search?*' => Http::response([
            ['path' => 'src/Helper.php', 'data' => 'function pathauto_extra_alias()', 'startline' => 12],
        ], 200, ['X-Total' => '1']),
    ]);
}

test('a person saves their own GitLab token for a listed host, verified and stored encrypted', function () {
    [$user, $organisation, $project] = gitlabTeam();
    fakeGitLab();

    $this->actingAs($user)->put(route('projects.gitlab.connect', $project), ['host' => 'git.drupalcode.org', 'token' => GITLAB_TOKEN])
        ->assertRedirect(route('projects.repositories.create', $project));

    $connection = GitLabConnection::sole();
    expect($connection->organisation_id)->toBe($organisation->id)
        ->and($connection->user_id)->toBe($user->id)
        ->and($connection->token)->toBe(GITLAB_TOKEN)
        ->and($connection->gitlab_username)->toBe('chris')
        ->and($connection->expires_at->toDateString())->toBe('2027-03-01')
        ->and(DB::table('gitlab_connections')->value('token'))->not->toContain('glpat-')
        ->and($connection->toArray())->not->toHaveKey('token');

    $event = AuditEvent::where('action', 'gitlab.connection.saved')->sole();
    expect($event->metadata)->toEqualCanonicalizing(['host' => 'git.drupalcode.org', 'gitlab_username' => 'chris', 'token_hint' => '9911'])
        ->and(json_encode($event->metadata))->not->toContain('glpat-');

    Http::assertSent(fn (Request $r) => $r->url() === GITLAB_API.'/user' && $r->header('PRIVATE-TOKEN') === [GITLAB_TOKEN]);
});

test('a token GitLab rejects, or one without API access, is not saved', function (int $status, ?array $scopes, string $message) {
    [$user, , $project] = gitlabTeam();
    fakeGitLab($status, $scopes);

    $this->actingAs($user)->from(route('projects.repositories.create', $project))
        ->put(route('projects.gitlab.connect', $project), ['host' => 'git.drupalcode.org', 'token' => GITLAB_TOKEN])
        ->assertSessionHasErrors(['token' => $message]);

    expect(GitLabConnection::count())->toBe(0);
})->with([
    'revoked' => [401, ['api'], 'GitLab rejected that token. Check it was copied in full and has not expired or been revoked.'],
    'wrong scope' => [200, ['read_repository'], 'That token can\'t read the GitLab API. Create one with the read_api or api scope. Check it was copied in full and has not expired or been revoked.'],
]);

test('a host that does not expose token details still accepts a working token', function () {
    [$user, , $project] = gitlabTeam();
    fakeGitLab(scopes: null);

    $this->actingAs($user)->put(route('projects.gitlab.connect', $project), ['host' => 'git.drupalcode.org', 'token' => GITLAB_TOKEN])
        ->assertSessionHasNoErrors();

    expect(GitLabConnection::sole()->scopes)->toBeNull();
});

test('Pilot never calls a GitLab host the operator did not list', function () {
    [$user, , $project] = gitlabTeam();
    Http::preventStrayRequests();
    Http::fake();

    $this->actingAs($user)->put(route('projects.gitlab.connect', $project), ['host' => '169.254.169.254', 'token' => GITLAB_TOKEN])
        ->assertSessionHasErrors('host');

    config()->set('pilot.gitlab.hosts', ['gitlab.com']);
    $this->put(route('projects.gitlab.connect', $project), ['host' => 'git.drupalcode.org', 'token' => GITLAB_TOKEN])
        ->assertSessionHasErrors('host');

    Http::assertNothingSent();
    expect(GitLabConnection::count())->toBe(0);
});

test('developers cannot connect GitLab or add repositories', function () {
    [$user, , $project] = gitlabTeam(OrganisationRole::Developer);
    fakeGitLab();

    $this->actingAs($user)->put(route('projects.gitlab.connect', $project), ['host' => 'git.drupalcode.org', 'token' => GITLAB_TOKEN])->assertForbidden();
    $this->post(route('projects.repositories.store', $project), ['source' => 'gitlab:git.drupalcode.org:77'])->assertForbidden();
});

test('the add repository page lists GitLab projects you can push to, without issue forks', function () {
    [$user, $organisation, $project] = gitlabTeam();
    connectGitLab($organisation, $user);
    fakeGitLab();

    $this->actingAs($user)->get(route('projects.repositories.create', $project))
        ->assertOk()
        ->assertSee('<optgroup label="GitLab · git.drupalcode.org">', false)
        ->assertSee('value="gitlab:git.drupalcode.org:77"', false)
        ->assertSee('project/pathauto_extra')
        ->assertDontSee('issue/pathauto_extra-3456789')
        ->assertDontSee('project/empty_module')
        ->assertSee('chris · token ending')
        ->assertSee('data-gitlab-site="gitlab.com"', false)
        ->assertSee('Add your token');

    Http::assertSent(fn (Request $r) => str_starts_with($r->url(), GITLAB_API.'/projects?') && str_contains($r->url(), 'min_access_level=30') && str_contains($r->url(), 'membership=true'));
});

test('a read-only token is marked on the add repository page and can be replaced', function () {
    [$user, $organisation, $project] = gitlabTeam();
    connectGitLab($organisation, $user)->update(['scopes' => ['read_api']]);
    fakeGitLab();

    $this->actingAs($user)->get(route('projects.repositories.create', $project))
        ->assertOk()
        ->assertSee('read only, so no merge requests')
        ->assertSee('Replace token')
        ->assertSee('Tick the api scope so Pilot can open draft merge requests as you');
});

test('adding a GitLab project links it to the Pilot project and scans it', function () {
    [$user, $organisation, $project] = gitlabTeam();
    $connection = connectGitLab($organisation, $user);
    fakeGitLab();

    $this->actingAs($user)->post(route('projects.repositories.store', $project), ['source' => 'gitlab:git.drupalcode.org:77'])
        ->assertRedirect(route('dashboard'));

    $repository = ProjectRepository::sole();
    expect($repository->isGitLab())->toBeTrue()
        ->and($repository->gitlab_connection_id)->toBe($connection->id)
        ->and($repository->gitlab_project_id)->toBe(77)
        ->and($repository->full_name)->toBe('project/pathauto_extra')
        ->and($repository->default_branch)->toBe('2.x')
        ->and($repository->github_installation_id)->toBeNull()
        ->and($repository->webUrl())->toBe('https://git.drupalcode.org/project/pathauto_extra')
        ->and($repository->fresh()->health_report['file_count'])->toBe(3)
        ->and(AuditEvent::where('action', 'project.repository.added')->value('metadata'))->toEqualCanonicalizing(['full_name' => 'project/pathauto_extra', 'host' => 'git.drupalcode.org']);

    $this->get(route('projects.repositories.index', $project))->assertSee('project/pathauto_extra')->assertSee('data-brand-logo="gitlab"', false);

    $this->post(route('projects.repositories.store', $project), ['source' => 'gitlab:git.drupalcode.org:77'])
        ->assertSessionHasErrors(['gitlab_project_id' => 'That repository is already connected to this team.']);
});

test('a GitLab project your token cannot push to, or an issue fork, cannot be added', function (int $projectId) {
    [$user, $organisation, $project] = gitlabTeam();
    connectGitLab($organisation, $user);
    fakeGitLab();

    $this->actingAs($user)->post(route('projects.repositories.store', $project), ['source' => 'gitlab:git.drupalcode.org:'.$projectId])
        ->assertSessionHasErrors('gitlab_project_id');

    expect(ProjectRepository::count())->toBe(0);
})->with(['not a member' => 999, 'issue fork' => 78]);

test('GitLab tokens belong to one person in one team', function () {
    [$user, $organisation, $project] = gitlabTeam();
    [$other, $otherOrganisation, $otherProject] = gitlabTeam();
    connectGitLab($otherOrganisation, $other);
    $colleague = User::factory()->create();
    $organisation->members()->attach($colleague->id, ['role' => OrganisationRole::Admin]);
    connectGitLab($organisation, $colleague);
    fakeGitLab();

    // Nobody can add through a colleague's token, or reach another team's project or token.
    $this->actingAs($user)->post(route('projects.repositories.store', $project), ['source' => 'gitlab:git.drupalcode.org:77'])->assertNotFound();
    $this->delete(route('projects.gitlab.disconnect', $project), ['host' => 'git.drupalcode.org'])->assertNotFound();
    $this->post(route('projects.repositories.store', $otherProject), ['source' => 'gitlab:git.drupalcode.org:77'])->assertForbidden();
    $this->get(route('projects.repositories.create', $project))->assertDontSee('token ending');

    expect(ProjectRepository::count())->toBe(0)
        ->and(GitLabConnection::count())->toBe(2);
});

test('removing your token is recorded, and the repositories it linked stop being read', function () {
    [$user, $organisation, $project] = gitlabTeam();
    $repository = linkGitLabProject($project, connectGitLab($organisation, $user));
    fakeGitLab();

    $this->actingAs($user)->delete(route('projects.gitlab.disconnect', $project), ['host' => 'git.drupalcode.org'])
        ->assertRedirect(route('projects.repositories.create', $project));

    expect(GitLabConnection::count())->toBe(0)
        ->and($repository->fresh()->gitlab_connection_id)->toBeNull()
        ->and(AuditEvent::where('action', 'gitlab.connection.removed')->value('metadata'))->toEqualCanonicalizing(['host' => 'git.drupalcode.org', 'token_hint' => '9911']);

    $this->get(route('projects.repositories.index', $project))->assertSee('the GitLab token that linked it was removed');

    $result = app(RepositoryTools::class)->start($repository->fresh())->run('read_file', ['path' => 'README.md']);
    expect($result['error'])->toBeTrue()->and($result['content'])->toContain("Nobody's GitLab token is linked to project/pathauto_extra");
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/repository/'));
});

test('leaving the team removes your GitLab tokens there', function () {
    [$owner, $organisation, $project] = gitlabTeam(OrganisationRole::Owner);
    $member = User::factory()->create();
    $organisation->members()->attach($member->id, ['role' => OrganisationRole::Admin]);
    $repository = linkGitLabProject($project, connectGitLab($organisation, $member));
    [, $elsewhere] = gitlabTeam();
    $elsewhere->members()->attach($member->id, ['role' => OrganisationRole::Admin]);
    connectGitLab($elsewhere, $member);

    app(OrganisationService::class)->removeMember($organisation, $owner, $member);

    expect($organisation->gitlabConnections()->count())->toBe(0)
        ->and($elsewhere->gitlabConnections()->count())->toBe(1)
        ->and($repository->fresh()->gitlab_connection_id)->toBeNull();
});

test('a token is not used once its owner is no longer on the team', function () {
    [$user, $organisation, $project] = gitlabTeam();
    $repository = linkGitLabProject($project, connectGitLab($organisation, $user));
    fakeGitLab();
    // Simulates a membership removed outside OrganisationService, such as directly in the database.
    $organisation->members()->detach($user->id);

    $result = app(RepositoryTools::class)->start($repository)->run('list_directory', ['path' => '']);

    expect($result['error'])->toBeTrue();
    Http::assertNothingSent();
});

test('the agent reads a GitLab repository with the linking person\'s token', function () {
    [$user, $organisation, $project] = gitlabTeam();
    $repository = linkGitLabProject($project, connectGitLab($organisation, $user));
    fakeGitLab();
    $tools = app(RepositoryTools::class)->start($repository);

    $file = $tools->run('read_file', ['path' => 'pathauto_extra.info.yml']);
    expect($file['error'])->toBeFalse()->and($file['content'])->toContain('2: type: module');

    $missing = $tools->run('read_file', ['path' => 'nope.php']);
    expect($missing['content'])->toContain('nope.php does not exist on 2.x');

    $dir = $tools->run('list_directory', ['path' => 'src']);
    expect($dir['content'])->toContain("Form/\nHelper.php")->not->toContain('bytes');

    $found = $tools->run('find_files', ['pattern' => '*.info.yml']);
    expect($found['content'])->toContain('pathauto_extra.info.yml');

    $search = $tools->run('search_code', ['query' => 'pathauto_extra_alias']);
    expect($search['content'])->toContain('src/Helper.php')->toContain('function pathauto_extra_alias()');

    $secret = $tools->run('read_file', ['path' => '.env']);
    expect($secret['error'])->toBeTrue();

    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/repository/files/pathauto_extra.info.yml/raw') && $r['ref'] === '2.x' && $r->header('PRIVATE-TOKEN') === [GITLAB_TOKEN]);
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '.env'));
});

test('planning context for a GitLab repository has its folders and README', function () {
    [$user, $organisation, $project] = gitlabTeam();
    $repository = linkGitLabProject($project, connectGitLab($organisation, $user));
    fakeGitLab();

    $overview = app(RepositoryContext::class)->overview($repository);

    expect($overview)->toContain('Repository: project/pathauto_extra (branch 2.x)')
        ->toContain('src')
        ->toContain('More patterns.');
});

test('a large GitLab tree is read page by page', function () {
    [$user, $organisation, $project] = gitlabTeam();
    $repository = linkGitLabProject($project, connectGitLab($organisation, $user));
    Http::preventStrayRequests();
    Http::fake([
        GITLAB_API.'/projects/77/repository/tree?*&page=1' => Http::response([['type' => 'blob', 'path' => 'a.php', 'name' => 'a.php']], 200, ['X-Next-Page' => '2']),
        GITLAB_API.'/projects/77/repository/tree?*&page=2' => Http::response([['type' => 'blob', 'path' => 'b.php', 'name' => 'b.php']], 200, ['X-Next-Page' => '']),
    ]);

    app(RepositoryHealthScanner::class)->scan($repository);

    expect($repository->fresh()->health_report['file_count'])->toBe(2);
});

test('GitLab repositories are left out of GitHub issue lists', function () {
    [$user, $organisation, $project] = gitlabTeam();
    linkGitLabProject($project, connectGitLab($organisation, $user));
    Http::preventStrayRequests();
    Http::fake();

    $this->actingAs($user)->get(route('projects.issues.index', $project))->assertOk();

    Http::assertNothingSent();
});

test('the repository picker refuses a source it cannot parse', function (string $source) {
    [$user, , $project] = gitlabTeam();
    Http::preventStrayRequests();
    Http::fake();

    $this->actingAs($user)->post(route('projects.repositories.store', $project), ['source' => $source])
        ->assertSessionHasErrors(['source' => 'Choose a repository.']);

    Http::assertNothingSent();
    expect(ProjectRepository::count())->toBe(0);
})->with(['empty' => '', 'unknown forge' => 'bitbucket:x:1', 'host with a path' => 'gitlab:evil.example/x:1', 'no id' => 'gitlab:gitlab.com']);

test('a GitLab token form opens again with its error after a rejected token', function () {
    [$user, , $project] = gitlabTeam();
    fakeGitLab(401);

    $this->actingAs($user)->from(route('projects.repositories.create', $project))
        ->followingRedirects()
        ->put(route('projects.gitlab.connect', $project), ['host' => 'git.drupalcode.org', 'token' => GITLAB_TOKEN])
        ->assertSee('GitLab rejected that token')
        ->assertSee('<details class="group mt-2 ml-8"  open >', false)
        ->assertDontSee(GITLAB_TOKEN);
});

function gitlabIssue(int $iid, string $title, array $extra = []): array
{
    return array_replace([
        'iid' => $iid, 'title' => $title, 'description' => 'Steps to reproduce', 'web_url' => "https://git.drupalcode.org/project/pathauto_extra/-/issues/{$iid}",
        'author' => ['username' => 'reporter'], 'labels' => ['Bug'], 'assignees' => [['username' => 'chris']],
        'user_notes_count' => 2, 'updated_at' => '2026-12-13T09:00:00Z',
    ], $extra);
}

function fakeGitLabIssues(): void
{
    Http::preventStrayRequests();
    Http::fake([
        GITLAB_API.'/projects/77/issues/5' => Http::response(gitlabIssue(5, 'Aliases break on save')),
        GITLAB_API.'/projects/77/issues/*' => Http::response(['message' => '404 Not found'], 404),
        GITLAB_API.'/projects/77/issues?*' => Http::response([gitlabIssue(5, 'Aliases break on save'), gitlabIssue(6, 'Add Drupal 11 support', ['assignees' => []])]),
    ]);
}

test('the tickets tab lists a GitLab repository\'s open issues, read with the linking token', function () {
    [$user, $organisation, $project] = gitlabTeam();
    linkGitLabProject($project, connectGitLab($organisation, $user));
    fakeGitLabIssues();

    $this->actingAs($user)->get(route('projects.tickets', [$project, 'scope' => 'all']))
        ->assertOk()
        ->assertSee('Aliases break on save')
        ->assertSee('Add Drupal 11 support')
        ->assertSee('data-brand-logo="gitlab"', false)
        ->assertSee('href="'.e(route('tasks.new', ['source' => 'gitlab', 'q' => 'project/pathauto_extra#5'])).'"', false)
        ->assertDontSee('Your GitHub username');

    Http::assertSent(fn (Request $r) => str_starts_with($r->url(), GITLAB_API.'/projects/77/issues?') && $r['state'] === 'opened'
        && ! isset($r['assignee_username']) && $r->header('PRIVATE-TOKEN') === [GITLAB_TOKEN]);
});

test('the tickets tab search is passed to GitLab\'s own issue search', function () {
    [$user, $organisation, $project] = gitlabTeam();
    linkGitLabProject($project, connectGitLab($organisation, $user));
    fakeGitLabIssues();

    $this->actingAs($user)->get(route('projects.tickets', [$project, 'scope' => 'all', 'text' => '  aliases   save ']))->assertOk();

    Http::assertSent(fn (Request $r) => str_starts_with($r->url(), GITLAB_API.'/projects/77/issues?') && $r['search'] === 'aliases save');
});

test('"assigned to me" uses your own GitLab username, and asks for your token when there is none', function () {
    [$owner, $organisation, $project] = gitlabTeam(OrganisationRole::Owner);
    linkGitLabProject($project, connectGitLab($organisation, $owner));
    $developer = User::factory()->create();
    $organisation->members()->attach($developer->id, ['role' => OrganisationRole::Developer]);
    fakeGitLabIssues();

    $this->actingAs($owner)->get(route('projects.tickets', [$project, 'scope' => 'mine']))->assertSee('Aliases break on save');
    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/issues?') && $r['assignee_username'] === 'chris');

    $this->actingAs($developer)->get(route('projects.tickets', $project))
        ->assertSee('add your own GitLab token')
        ->assertDontSee('Aliases break on save');
});

test('a repository\'s ticket settings choose which issues appear', function () {
    [$user, $organisation, $project] = gitlabTeam();
    $repository = linkGitLabProject($project, connectGitLab($organisation, $user));
    fakeGitLabIssues();

    $this->actingAs($user)->put(route('projects.repositories.tickets', [$project, $repository]), ['show_issues' => '1', 'issue_labels' => 'Needs work, priority::high, Needs work'])
        ->assertRedirect(route('projects.settings', $project).'#tickets');

    expect($repository->fresh()->issueLabels())->toBe(['Needs work', 'priority::high'])
        ->and(AuditEvent::where('action', 'repository.ticket_settings_updated')->exists())->toBeTrue();

    $this->get(route('projects.tickets', [$project, 'scope' => 'all', 'label' => 'Bug']))->assertOk();
    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/issues?') && $r['labels'] === 'Needs work,priority::high,Bug');

    $this->put(route('projects.repositories.tickets', [$project, $repository]), ['show_issues' => '0', 'issue_labels' => '']);
    Http::fake();
    Http::preventStrayRequests();
    $this->get(route('projects.tickets', [$project, 'scope' => 'all']))->assertDontSee('Aliases break on save');
    Http::assertNothingSent();

    $this->get(route('projects.settings', $project))->assertSee('data-ticket-settings', false)->assertSee('data-brand-logo="gitlab"', false)->assertSee($repository->full_name);
});

test('ticket settings refuse labels Pilot cannot search for, and only managers can change them', function () {
    [$user, $organisation, $project] = gitlabTeam();
    $repository = linkGitLabProject($project, connectGitLab($organisation, $user));

    $this->actingAs($user)->put(route('projects.repositories.tickets', [$project, $repository]), ['show_issues' => '1', 'issue_labels' => 'ok, "quoted"'])
        ->assertSessionHasErrors('issue_labels');
    expect($repository->fresh()->issue_labels)->toBeNull();

    $developer = User::factory()->create();
    $organisation->members()->attach($developer->id, ['role' => OrganisationRole::Developer]);
    $this->actingAs($developer)->put(route('projects.repositories.tickets', [$project, $repository]), ['show_issues' => '0'])->assertForbidden();

    [$other, , $otherProject] = gitlabTeam();
    $this->actingAs($other)->put(route('projects.repositories.tickets', [$otherProject, $repository]), ['show_issues' => '0'])->assertNotFound();
    expect($repository->fresh()->show_issues)->toBeTrue();
});

test('picking up a GitLab issue starts a task with the issue as untrusted text, once', function () {
    [$user, $organisation, $project] = gitlabTeam();
    $repository = linkGitLabProject($project, connectGitLab($organisation, $user));
    fakeGitLabIssues();

    $response = $this->actingAs($user)->post(route('projects.gitlab-issues.store', $project), ['repository_id' => $repository->id, 'number' => 5]);

    $task = Task::sole();
    $response->assertRedirect(route('projects.tasks.show', [$project, $task]));
    expect($task->source)->toBe(Task::SOURCE_GITLAB_ISSUE)
        ->and($task->external_id)->toBe('project/pathauto_extra#5')
        ->and($task->external_url)->toBe('https://git.drupalcode.org/project/pathauto_extra/-/issues/5')
        ->and($task->title)->toBe('Aliases break on save')
        ->and($task->description)->toContain('Picked up from GitLab issue project/pathauto_extra#5, opened by @reporter.')->toContain('Steps to reproduce')
        ->and($task->sourceLabel())->toBe('GitLab issue project/pathauto_extra#5');

    $this->post(route('projects.gitlab-issues.store', $project), ['repository_id' => $repository->id, 'number' => 5]);
    expect(Task::count())->toBe(1);

    $this->get(route('projects.tickets', [$project, 'scope' => 'all']))->assertSee('Open task');

    $this->post(route('projects.gitlab-issues.store', $project), ['repository_id' => $repository->id, 'number' => 99])->assertSessionHas('error');
});

test('GitLab issues can only be picked up through the project\'s own GitLab repositories', function () {
    [$user, $organisation, $project] = gitlabTeam();
    [$other, $otherOrganisation, $otherProject] = gitlabTeam();
    $foreign = linkGitLabProject($otherProject, connectGitLab($otherOrganisation, $other));
    $github = ProjectRepository::factory()->for($project)->create();
    fakeGitLabIssues();

    $this->actingAs($user)->post(route('projects.gitlab-issues.store', $project), ['repository_id' => $foreign->id, 'number' => 5])->assertNotFound();
    $this->post(route('projects.gitlab-issues.store', $project), ['repository_id' => $github->id, 'number' => 5])->assertNotFound();
    $this->post(route('projects.gitlab-issues.store', $otherProject), ['repository_id' => $foreign->id, 'number' => 5])->assertNotFound();

    $viewer = User::factory()->create();
    $organisation->members()->attach($viewer->id, ['role' => OrganisationRole::Viewer]);
    $own = linkGitLabProject($project, connectGitLab($organisation, $user));
    $this->actingAs($viewer)->post(route('projects.gitlab-issues.store', $project), ['repository_id' => $own->id, 'number' => 5])->assertForbidden();

    expect(Task::count())->toBe(0);
});
