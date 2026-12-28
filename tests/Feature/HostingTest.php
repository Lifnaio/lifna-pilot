<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\HostingConnection;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Services\Hosting\HostingDeployment;
use App\Services\Hosting\PreviewFinder;
use App\Services\Hosting\Upsun\UpsunProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

const UPSUN_TOKEN = 'upsun-api-token-abcdefghij-7788';
const UPSUN_PROJECT = 'abc123def456g';

function upsunTeam(OrganisationRole $role = OrganisationRole::Admin): array
{
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role]);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/atelier']);

    return [$user, $organisation, $project, $repository];
}

function connectUpsun(Organisation $organisation, string $token = UPSUN_TOKEN): HostingConnection
{
    return $organisation->hostingConnections()->create([
        'provider' => 'upsun', 'credential' => $token, 'credential_hint' => substr($token, -4), 'verified_at' => now(),
    ]);
}

function linkUpsun(ProjectRepository $repository): void
{
    $repository->update(['hosting_provider' => 'upsun', 'hosting_site_id' => UPSUN_PROJECT, 'hosting_site_name' => 'Atelier']);
}

/** @param  list<array<string, mixed>>  $environments */
function fakeUpsun(array $environments = [], int $authStatus = 200, array $activities = [], int $organisationStatus = 200): void
{
    Http::preventStrayRequests();
    Http::fake([
        UpsunProvider::AUTH_URL => Http::response($authStatus === 200 ? ['access_token' => 'short-lived', 'expires_in' => 900] : ['error' => 'invalid_grant'], $authStatus),
        UpsunProvider::API_URL.'/projects/'.UPSUN_PROJECT => Http::response(['id' => UPSUN_PROJECT, 'title' => 'Atelier', 'organization' => '01ACMEORG']),
        UpsunProvider::API_URL.'/organizations/01ACMEORG' => Http::response($organisationStatus === 200 ? ['id' => '01ACMEORG', 'name' => 'acme-agency'] : ['message' => 'Forbidden'], $organisationStatus),
        UpsunProvider::API_URL.'/projects/'.UPSUN_PROJECT.'/environments' => Http::response($environments),
        UpsunProvider::API_URL.'/projects/'.UPSUN_PROJECT.'/environments/*/activities' => Http::response($activities),
        UpsunProvider::API_URL.'/projects/*' => Http::response(['message' => 'Not found'], 404),
    ]);
}

function upsunEnvironment(array $overrides = []): array
{
    return array_replace_recursive([
        'id' => 'pr-42', 'name' => 'pr-42', 'status' => 'active', 'is_pr' => true, 'type' => 'development',
        'default_domain' => null,
        '_links' => ['public-url' => ['href' => 'https://pr-42-xyz-abc123def456g.eu-5.platformsh.site/']],
        'deployment_state' => ['last_deployment_successful' => true, 'last_deployment_at' => now()->subMinutes(5)->toIso8601String()],
        'http_access' => ['is_enabled' => false, 'addresses' => [], 'basic_auth' => []],
    ], $overrides);
}

test('an admin saves a verified Upsun token, stored encrypted and never shown again', function () {
    [$user, $organisation] = upsunTeam();
    fakeUpsun();

    $this->actingAs($user)->put(route('settings.hosting.update', 'upsun'), ['credential' => UPSUN_TOKEN])
        ->assertRedirect(route('settings.hosting'));

    $connection = HostingConnection::sole();
    expect($connection->organisation_id)->toBe($organisation->id)
        ->and($connection->credential)->toBe(UPSUN_TOKEN)
        ->and($connection->credential_hint)->toBe('7788')
        ->and(DB::table('hosting_connections')->value('credential'))->not->toContain('upsun-api-token')
        ->and($connection->toArray())->not->toHaveKey('credential');

    $this->get(route('settings.hosting'))->assertOk()->assertSee('7788')->assertDontSee(UPSUN_TOKEN);

    $audit = AuditEvent::where('action', 'hosting.connection.saved')->sole();
    expect(json_encode($audit->metadata))->not->toContain('upsun-api-token');

    Http::assertSent(fn (Request $request) => $request->url() === UpsunProvider::AUTH_URL && $request['api_token'] === UPSUN_TOKEN);
});

test('a token Upsun rejects is not saved and not flashed back', function () {
    [$user] = upsunTeam();
    fakeUpsun(authStatus: 400);

    $this->actingAs($user)->from(route('settings.hosting'))
        ->put(route('settings.hosting.update', 'upsun'), ['credential' => UPSUN_TOKEN])
        ->assertSessionHasErrors('credential')
        ->assertSessionMissing('_old_input.credential');

    expect(HostingConnection::count())->toBe(0);
});

test('an unknown provider is a 404', function () {
    [$user] = upsunTeam();

    $this->actingAs($user)->put(route('settings.hosting.update', 'heroku'), ['credential' => UPSUN_TOKEN])->assertNotFound();
});

test('only owners and admins manage hosting tokens', function (OrganisationRole $role) {
    [$user, $organisation] = upsunTeam($role);
    connectUpsun($organisation);

    $this->actingAs($user)->get(route('settings.hosting'))->assertForbidden();
    $this->put(route('settings.hosting.update', 'upsun'), ['credential' => UPSUN_TOKEN])->assertForbidden();
    $this->delete(route('settings.hosting.destroy', 'upsun'))->assertForbidden();

    expect(HostingConnection::count())->toBe(1);
})->with([OrganisationRole::Developer, OrganisationRole::Viewer]);

test('removing the token is audited', function () {
    [$user, $organisation] = upsunTeam();
    connectUpsun($organisation);

    $this->actingAs($user)->delete(route('settings.hosting.destroy', 'upsun'))->assertRedirect(route('settings.hosting'));

    expect(HostingConnection::count())->toBe(0)
        ->and(AuditEvent::where('action', 'hosting.connection.removed')->value('metadata'))->toMatchArray(['credential_hint' => '7788']);
});

test('a repository links to an Upsun project its team token can see', function () {
    [$user, $organisation, $project, $repository] = upsunTeam();
    connectUpsun($organisation);
    fakeUpsun();

    $this->actingAs($user)->put(route('projects.repositories.hosting', [$project, $repository]), ['provider' => 'upsun', 'site_id' => strtoupper(UPSUN_PROJECT)])
        ->assertRedirect(route('projects.settings', $project).'#hosting');

    $repository->refresh();
    expect($repository->hosting_site_id)->toBe(UPSUN_PROJECT)
        ->and($repository->hosting_site_name)->toBe('Atelier')
        ->and(AuditEvent::where('action', 'repository.hosting_linked')->value('metadata'))->toEqual(['from' => null, 'to' => 'upsun:'.UPSUN_PROJECT]);

    $this->get(route('projects.settings', $project))->assertOk()->assertSee('Atelier on Upsun');

    $this->put(route('projects.repositories.hosting', [$project, $repository]), ['provider' => 'upsun', 'site_id' => ''])->assertRedirect();
    expect($repository->refresh()->hosting_site_id)->toBeNull();
});

test('a project the token cannot see, or a malformed ID, is refused without a call for the malformed one', function () {
    [$user, $organisation, $project, $repository] = upsunTeam();
    connectUpsun($organisation);
    fakeUpsun();

    $this->actingAs($user)->put(route('projects.repositories.hosting', [$project, $repository]), ['provider' => 'upsun', 'site_id' => 'zzzzzzzz9999'])
        ->assertSessionHasErrors('site_id');
    $this->put(route('projects.repositories.hosting', [$project, $repository]), ['provider' => 'upsun', 'site_id' => '../organizations'])
        ->assertSessionHasErrors('site_id');

    expect($repository->refresh()->hosting_site_id)->toBeNull();
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'organizations'));
});

test('linking needs the team to have connected Upsun', function () {
    [$user, , $project, $repository] = upsunTeam();
    fakeUpsun();

    $this->actingAs($user)->put(route('projects.repositories.hosting', [$project, $repository]), ['provider' => 'upsun', 'site_id' => UPSUN_PROJECT])
        ->assertSessionHasErrors('site_id');

    Http::assertNothingSent();
});

test('developers cannot change the repository link', function () {
    [$user, $organisation, $project, $repository] = upsunTeam(OrganisationRole::Developer);
    connectUpsun($organisation);

    $this->actingAs($user)->put(route('projects.repositories.hosting', [$project, $repository]), ['provider' => 'upsun', 'site_id' => UPSUN_PROJECT])
        ->assertForbidden();
});

test('a task shows its pull request preview with only GET requests to Upsun', function () {
    [$user, $organisation, $project, $repository] = upsunTeam();
    connectUpsun($organisation);
    linkUpsun($repository);
    $task = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'branch' => 'pilot/42-fix', 'pull_request_number' => 42]);
    fakeUpsun([upsunEnvironment(['id' => 'main', 'name' => 'main', 'is_pr' => false, '_links' => ['public-url' => ['href' => 'https://main.example.com/']]]), upsunEnvironment()]);

    $preview = app(PreviewFinder::class)->for($task);

    expect($preview['state'])->toBe(PreviewFinder::FOUND)
        ->and($preview['environment']->name)->toBe('pr-42')
        ->and($preview['environment']->url)->toBe('https://pr-42-xyz-abc123def456g.eu-5.platformsh.site/')
        ->and($preview['environment']->lastDeploySucceeded)->toBeTrue();

    Http::assertSent(fn (Request $request) => $request->method() === 'GET' && $request->hasHeader('Authorization', 'Bearer short-lived'));
    Http::assertNotSent(fn (Request $request) => str_starts_with($request->url(), UpsunProvider::API_URL) && $request->method() !== 'GET');
});

test('the task page links the preview, caches it, and never shows access passwords', function () {
    [$user, $organisation, $project, $repository] = upsunTeam();
    connectUpsun($organisation);
    linkUpsun($repository);
    $task = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'branch' => 'feature/AUC-7-banner']);
    fakeUpsun([upsunEnvironment(['id' => 'feature/AUC-7-banner', 'name' => 'feature/AUC-7-banner', 'is_pr' => false,
        'http_access' => ['is_enabled' => true, 'basic_auth' => ['client' => 'hunter2-secret']]])]);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()
        ->assertSee('Open preview')
        ->assertSee('https://pr-42-xyz-abc123def456g.eu-5.platformsh.site/', false)
        ->assertSee('Password protected')
        ->assertDontSee('hunter2-secret');

    $this->get(route('projects.tasks.show', [$project, $task]))->assertOk()->assertSee('Open preview');
    Http::assertSentCount(4); // a token exchange, the environment list and the project and organisation for the Console link, then the cache answers
});

test('a failed deploy, a missing environment and an unreachable Upsun each read clearly', function () {
    [$user, $organisation, $project, $repository] = upsunTeam();
    connectUpsun($organisation);
    linkUpsun($repository);
    $failed = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'pull_request_number' => 42]);
    $missing = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'pull_request_number' => 99]);
    $waiting = Task::factory()->for($project)->create(['project_repository_id' => $repository->id]);
    fakeUpsun([upsunEnvironment(['deployment_state' => ['last_deployment_successful' => false]])]);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $failed]))->assertSee('Last deploy failed');
    $this->get(route('projects.tasks.show', [$project, $missing]))->assertSee("Upsun hasn't built a preview for pull request #99", false);
    $this->get(route('projects.tasks.show', [$project, $waiting]))->assertSee('builds the preview once Pilot opens one');

    Http::fake([UpsunProvider::AUTH_URL => fn () => throw new ConnectionException('down')]);
    $unreachable = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'pull_request_number' => 7]);
    $this->get(route('projects.tasks.show', [$project, $unreachable]))->assertOk()->assertSee('couldn\'t reach Upsun', false);
});

test('the preview card names its provider, links the branch and sends deploy logs to the Upsun Console', function () {
    [$user, $organisation, $project, $repository] = upsunTeam();
    connectUpsun($organisation);
    linkUpsun($repository);
    $task = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'branch' => 'pilot/task-5-on-hold', 'pull_request_number' => 5, 'pull_request_url' => 'https://github.com/acme/atelier/pull/5']);
    fakeUpsun([upsunEnvironment(['id' => 'pilot/task-5-on-hold', 'name' => 'pilot/task-5-on-hold', 'is_pr' => false])]);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()
        ->assertSee('Upsun · Atelier')
        ->assertSee('href="https://github.com/acme/atelier/tree/pilot/task-5-on-hold"', false)
        ->assertSee('href="https://console.upsun.com/acme-agency/'.UPSUN_PROJECT.'/pilot%2Ftask-5-on-hold"', false)
        ->assertSee('Deploy logs')
        ->assertSee('Open in Upsun')
        ->assertSee(route('projects.tasks.deploys', [$project, $task]), false);
});

test('a pull request environment links to the pull request', function () {
    [$user, $organisation, $project, $repository] = upsunTeam();
    connectUpsun($organisation);
    linkUpsun($repository);
    $task = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'branch' => 'pilot/42-fix', 'pull_request_number' => 42, 'pull_request_url' => 'https://github.com/acme/atelier/pull/42']);
    fakeUpsun([upsunEnvironment()]);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()
        ->assertSeeInOrder(['Built from', 'href="https://github.com/acme/atelier/pull/42"', 'data-preview-code-link>Pull request #42</a>'], false);
});

test('the preview card gives one verdict and never says a deploying preview is ready', function (array $environment, string $verdict, ?string $explanation, bool $opens) {
    [$user, $organisation, $project, $repository] = upsunTeam();
    connectUpsun($organisation);
    linkUpsun($repository);
    $task = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'branch' => 'pilot/42-fix', 'pull_request_number' => 42, 'pull_request_url' => 'https://github.com/acme/atelier/pull/42']);
    fakeUpsun([upsunEnvironment($environment)]);

    $page = $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertOk();
    $card = str($page->getContent())->after('data-preview-state')->before('</section>')->toString();

    expect($card)->toContain($verdict)
        ->and(str_contains($card, 'Ready to open'))->toBe($verdict === 'Ready to open')
        ->and(str_contains($card, 'Open preview'))->toBe($opens)
        ->and(str_contains($card, 'data-preview-explanation'))->toBe($explanation !== null);

    if ($explanation !== null) {
        expect($card)->toContain($explanation);
    }
})->with([
    'live' => [[], 'Ready to open', null, true],
    'first deploy, no address yet' => [['status' => 'dirty', '_links' => ['public-url' => ['href' => null]], 'deployment_state' => ['last_deployment_successful' => null]], 'Deploying', 'Reload this page in a few minutes', false],
    'first deploy, address known' => [['status' => 'dirty', 'deployment_state' => ['last_deployment_successful' => null]], 'Deploying', 'may not work until it finishes', true],
    'redeploying' => [['status' => 'dirty'], 'Deploying', 'may show the previous version', true],
    'paused' => [['status' => 'paused'], 'Paused', 'Start it in Upsun', true],
    'failed' => [['deployment_state' => ['last_deployment_successful' => false]], 'Last deploy failed', 'may not have the latest change', true],
    'live without an address' => [['_links' => ['public-url' => ['href' => null]]], 'No web address', 'given it a web address', false],
]);

test('a GitLab branch links to its tree on the GitLab host', function () {
    $repository = ProjectRepository::factory()->make(['provider' => ProjectRepository::PROVIDER_GITLAB, 'gitlab_host' => 'gitlab.example.com', 'full_name' => 'acme/shop']);

    expect($repository->branchUrl('feature/cart #2'))->toBe('https://gitlab.example.com/acme/shop/-/tree/feature/cart%20%232');
});

test('a switched-off pull request environment says why there is nothing to open and how to start it', function () {
    [$user, $organisation, $project, $repository] = upsunTeam();
    connectUpsun($organisation);
    linkUpsun($repository);
    $task = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'branch' => 'pilot/7-banner', 'pull_request_number' => 7, 'pull_request_draft' => false]);
    fakeUpsun([upsunEnvironment(['id' => 'pr-7', 'name' => 'pr-7', 'status' => 'inactive'])], organisationStatus: 403);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()
        ->assertSee('Switched off')
        ->assertSee('it\'s switched off, so there\'s no site to open', false)
        ->assertSee('Activate it in Upsun')
        // The token couldn't read the organisation, so its ID stands in for the name, as the Upsun CLI does.
        ->assertSee('href="https://console.upsun.com/01ACMEORG/'.UPSUN_PROJECT.'/pr-7"', false)
        ->assertDontSee('Open preview');
});

test('a draft pull request says Upsun builds the preview once it is ready for review, and links the pull request', function () {
    [$user, $organisation, $project, $repository] = upsunTeam();
    connectUpsun($organisation);
    linkUpsun($repository);
    $task = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'branch' => 'pilot/task-5-on-hold', 'pull_request_number' => 5,
        'pull_request_url' => 'https://github.com/acme/atelier/pull/5', 'pull_request_draft' => true]);
    // Upsun keeps a switched-off environment for every branch; the pull request's own one only appears once it's built.
    fakeUpsun([upsunEnvironment(['id' => 'pilot/task-5-on-hold', 'name' => 'pilot/task-5-on-hold', 'status' => 'inactive', 'is_pr' => false])]);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()
        ->assertSee('Not built yet')
        ->assertDontSee('Switched off')
        ->assertSee('data-preview-waiting="draft"', false)
        ->assertSee('<a href="https://github.com/acme/atelier/pull/5" target="_blank" rel="noopener noreferrer" class="font-medium text-accent-fg hover:underline">Pull request #5</a> is still a draft.', false)
        ->assertSee('Upsun builds the preview once it\'s marked ready for review.', false)
        ->assertDontSee('switched off')
        ->assertDontSee('Activate it in Upsun');
});

test('without a pull request, or with one ready for review that Upsun has not built, the card says so', function () {
    [$user, $organisation, $project, $repository] = upsunTeam();
    connectUpsun($organisation);
    linkUpsun($repository);
    $none = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'branch' => 'pilot/7-banner']);
    $ready = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'branch' => 'pilot/8-footer', 'pull_request_number' => 8,
        'pull_request_url' => 'https://github.com/acme/atelier/pull/8', 'pull_request_draft' => false]);
    fakeUpsun([upsunEnvironment(['id' => 'pilot/7-banner', 'name' => 'pilot/7-banner', 'status' => 'inactive', 'is_pr' => false])]);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $none]))
        ->assertOk()
        ->assertSee('There\'s no pull request yet. Upsun builds the preview once Pilot opens one and it\'s ready for review.', false)
        ->assertDontSee('switched off');

    $this->get(route('projects.tasks.show', [$project, $ready]))
        ->assertOk()
        ->assertSee('data-preview-waiting="ready"', false)
        ->assertSee('href="https://github.com/acme/atelier/pull/8"', false)
        ->assertSee('once the pull request is ready for review');
});

test('an unreachable Upsun Console lookup still shows the preview, without the Console links', function () {
    [$user, $organisation, $project, $repository] = upsunTeam();
    connectUpsun($organisation);
    linkUpsun($repository);
    $task = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'pull_request_number' => 42]);
    Http::preventStrayRequests();
    Http::fake([
        UpsunProvider::AUTH_URL => Http::response(['access_token' => 'short-lived', 'expires_in' => 900]),
        UpsunProvider::API_URL.'/projects/'.UPSUN_PROJECT.'/environments' => Http::response([upsunEnvironment()]),
        UpsunProvider::API_URL.'/projects/'.UPSUN_PROJECT => Http::response(['message' => 'Server error'], 500),
    ]);

    $preview = app(PreviewFinder::class)->for($task);

    expect($preview['state'])->toBe(PreviewFinder::FOUND)
        ->and($preview['environment']->consoleUrl)->toBeNull();
});

test('only https preview addresses from Upsun become links', function () {
    [, $organisation, $project, $repository] = upsunTeam();
    connectUpsun($organisation);
    linkUpsun($repository);
    $task = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'pull_request_number' => 42]);
    fakeUpsun([upsunEnvironment(['_links' => ['public-url' => ['href' => 'javascript:alert(1)']]])]);

    expect(app(PreviewFinder::class)->for($task)['environment']->url)->toBeNull();
});

test('a repository without a hosting link shows no preview card and calls nothing', function () {
    [$user, $organisation, $project, $repository] = upsunTeam();
    connectUpsun($organisation);
    $task = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'pull_request_number' => 42]);
    fakeUpsun();

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertOk()->assertDontSee('Preview site');
    Http::assertNothingSent();
});

test('a team never uses another team\'s Upsun token, even with the same project ID', function () {
    [$userA, $teamA, $projectA, $repositoryA] = upsunTeam();
    [$userB, $teamB, $projectB, $repositoryB] = upsunTeam();
    connectUpsun($teamA, 'team-a-token-aaaaaaaaaaaa-1111');
    linkUpsun($repositoryB);
    $task = Task::factory()->for($projectB)->create(['project_repository_id' => $repositoryB->id, 'pull_request_number' => 42]);
    fakeUpsun([upsunEnvironment()]);

    // Team B has a link but no token of its own: it must not fall back to team A's.
    expect(app(PreviewFinder::class)->for($task)['state'])->toBe(PreviewFinder::NOT_CONNECTED);
    $this->actingAs($userB)->put(route('projects.repositories.hosting', [$projectB, $repositoryB]), ['provider' => 'upsun', 'site_id' => UPSUN_PROJECT])
        ->assertSessionHasErrors('site_id');
    Http::assertNothingSent();

    // Team B's admin can't see or remove team A's token, or edit team A's repository link.
    // The label shown beside a connected token's last characters. Those four digits alone can turn up in the page's random ids and CSRF tokens.
    $this->get(route('settings.hosting'))->assertOk()->assertDontSee('token ending');
    $this->delete(route('settings.hosting.destroy', 'upsun'))->assertNotFound();
    $this->put(route('projects.repositories.hosting', [$projectA, $repositoryA]), ['provider' => 'upsun', 'site_id' => ''])->assertNotFound();
    expect(HostingConnection::where('organisation_id', $teamA->id)->count())->toBe(1);
});

function upsunActivity(array $overrides = []): array
{
    return [
        'id' => 'act1', 'type' => 'environment.push', 'state' => 'complete', 'result' => 'success',
        'created_at' => now()->subMinutes(10)->toIso8601String(), 'started_at' => now()->subMinutes(10)->toIso8601String(),
        'completed_at' => now()->subMinutes(8)->toIso8601String(),
        'text' => 'Pilot pushed to pr-42', 'description' => '<user>Pilot</user> pushed', 'log' => "Building application\nDone",
        ...$overrides,
    ];
}

test('a developer requests a preview environment\'s deploy activity and logs, and it is audited', function () {
    [$user, $organisation, $project, $repository] = upsunTeam(OrganisationRole::Developer);
    connectUpsun($organisation);
    linkUpsun($repository);
    $task = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'pull_request_number' => 42]);
    fakeUpsun([upsunEnvironment()], activities: [
        upsunActivity(),
        upsunActivity(['id' => 'act2', 'state' => 'complete', 'result' => 'failure', 'created_at' => now()->subMinute()->toIso8601String(),
            'text' => 'Pilot redeployed pr-42', 'type' => 'environment.redeploy', 'log' => "composer install\n<script>alert(1)</script>\nE: build hook failed"]),
        upsunActivity(['id' => 'act3', 'type' => 'environment.backup', 'text' => 'Backup taken']),
    ]);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertSee('data-preview-deploys-link', false);

    $this->get(route('projects.tasks.deploys', [$project, $task]))
        ->assertOk()
        ->assertSeeInOrder(['Failed', 'Pilot redeployed pr-42', 'E: build hook failed', 'Succeeded', 'Pilot pushed to pr-42'])
        ->assertDontSee('Backup taken')
        ->assertDontSee('<script>alert(1)</script>', false);

    expect(AuditEvent::where('action', 'hosting.deploy_logs_viewed')->value('metadata'))->toEqual(['provider' => 'upsun', 'environment' => 'pr-42']);
    Http::assertNotSent(fn (Request $request) => str_starts_with($request->url(), UpsunProvider::API_URL) && $request->method() !== 'GET');
    Http::assertSent(fn (Request $request) => $request->url() === UpsunProvider::API_URL.'/projects/'.UPSUN_PROJECT.'/environments/pr-42/activities');
});

test('the task page opens deploy logs in a dialog, which asks for the logs without the rest of the page', function () {
    [$user, $organisation, $project, $repository] = upsunTeam(OrganisationRole::Developer);
    connectUpsun($organisation);
    linkUpsun($repository);
    $task = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'pull_request_number' => 42]);
    fakeUpsun([upsunEnvironment()], activities: [upsunActivity(['log' => '<script>alert(1)</script>'])]);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()
        ->assertSee('data-deploy-logs-dialog', false)
        // Hovering a link prefetches it, which would be audited as reading the logs.
        ->assertSee('data-no-prefetch data-preview-deploys-link', false);
    expect(AuditEvent::where('action', 'hosting.deploy_logs_viewed')->count())->toBe(0);

    $this->get(route('projects.tasks.deploys', [$project, $task]), ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'text/html'])
        ->assertOk()
        ->assertSee('Pilot pushed to pr-42')
        ->assertDontSee('<html', false)
        ->assertDontSee('<script>alert(1)</script>', false);
    expect(AuditEvent::where('action', 'hosting.deploy_logs_viewed')->count())->toBe(1);
});

test('branch environment ids with slashes are sent as one encoded path segment', function () {
    [$user, $organisation, $project, $repository] = upsunTeam();
    connectUpsun($organisation);
    linkUpsun($repository);
    $task = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'branch' => 'feature/AUC-7']);
    fakeUpsun([upsunEnvironment(['id' => 'feature/AUC-7', 'name' => 'feature/AUC-7', 'is_pr' => false])]);

    $this->actingAs($user)->get(route('projects.tasks.deploys', [$project, $task]))->assertOk()->assertSee('no deploys');
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/environments/feature%2FAUC-7/activities'));
});

test('long deploy logs are cut to their last lines', function () {
    $log = implode("\n", array_map(fn ($i) => 'line '.$i, range(1, 1000)));
    [$tail, $cut] = HostingDeployment::tail($log);

    expect($cut)->toBeTrue()
        ->and(substr_count($tail, "\n") + 1)->toBe(HostingDeployment::MAX_LOG_LINES)
        ->and($tail)->toEndWith('line 1000')->not->toContain("line 1\n");
});

test('viewers and other teams cannot read deploy logs', function () {
    [$viewer, $organisation, $project, $repository] = upsunTeam(OrganisationRole::Viewer);
    [$outsider] = upsunTeam();
    connectUpsun($organisation);
    linkUpsun($repository);
    $task = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'pull_request_number' => 42]);
    fakeUpsun([upsunEnvironment()], activities: [upsunActivity()]);

    $this->actingAs($viewer)->get(route('projects.tasks.deploys', [$project, $task]))->assertForbidden();
    $this->get(route('projects.tasks.deploys', [$project, $task]), ['X-Requested-With' => 'XMLHttpRequest'])->assertForbidden();
    $this->actingAs($outsider)->get(route('projects.tasks.deploys', [$project, $task]))->assertNotFound();
    $this->get(route('projects.tasks.deploys', [$project, $task]), ['X-Requested-With' => 'XMLHttpRequest'])->assertNotFound();

    Http::assertNothingSent();
    expect(AuditEvent::where('action', 'hosting.deploy_logs_viewed')->count())->toBe(0);
});
