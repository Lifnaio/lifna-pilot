<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\HostingConnection;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Services\Hosting\PreviewFinder;
use App\Services\Hosting\Vallic\VallicProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

const VALLIC_TOKEN = 'vcp_abcdefghijklmnopqrstuvwx9911';

function vallicTeam(OrganisationRole $role = OrganisationRole::Admin): array
{
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role]);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);

    return [$user, $organisation, $project, $repository];
}

function connectVallic(Organisation $organisation, string $token = VALLIC_TOKEN): HostingConnection
{
    return $organisation->hostingConnections()->create([
        'provider' => 'vallic', 'credential' => $token, 'credential_hint' => substr($token, -4), 'verified_at' => now(),
    ]);
}

function linkVallic(ProjectRepository $repository): void
{
    $repository->update(['hosting_provider' => 'vallic', 'hosting_site_id' => '17', 'hosting_site_name' => 'Shop']);
}

function vallicEnvironment(array $overrides = []): array
{
    return [
        'id' => 301, 'slug' => 'shop-17-dev-feature-banner', 'name' => 'dev-feature-banner', 'type' => 'development',
        'state' => 'running', 'git_ref' => 'feature/banner', 'project' => 17, ...$overrides,
    ];
}

/**
 * @param  list<array<string, mixed>>  $environments
 * @param  list<array<string, mixed>>  $tasks
 */
function fakeVallic(array $environments = [], array $tasks = [], int $meStatus = 200, array $logs = []): void
{
    $details = collect($environments)->mapWithKeys(fn (array $e) => [
        VallicProvider::API_URL.'/environments/'.$e['id'] => Http::response(['environment' => [
            ...$e, 'hostnames' => ['platform' => 'dev-feature-banner.vallic.cloud', 'primary' => null, 'routed' => [], 'url' => $e['url'] ?? 'https://dev-feature-banner.vallic.cloud'],
        ]]),
    ])->all();

    $logFakes = collect($logs)->mapWithKeys(fn ($log, $id) => [VallicProvider::API_URL.'/tasks/'.$id.'/log*' => $log])->all();

    Http::preventStrayRequests();
    Http::fake([
        VallicProvider::API_URL.'/me' => Http::response($meStatus === 200
            ? ['user' => ['id' => 5, 'name' => 'Pilot', 'email' => 'pilot@agency.example'], 'team' => ['id' => 2, 'label' => 'Agency'], 'token' => ['id' => 9, 'label' => 'pilot', 'expires' => now()->addDays(90)->getTimestamp()]]
            : ['error' => ['code' => 'unauthenticated', 'message' => 'Sign in again.']], $meStatus),
        VallicProvider::API_URL.'/projects' => Http::response(['projects' => [
            ['id' => 17, 'label' => 'Shop', 'machine_name' => 'shop', 'default_branch' => 'main', 'repository' => ['provider' => 'github', 'full_name' => 'acme/shop']],
        ]]),
        VallicProvider::API_URL.'/environments' => Http::response(['environments' => $environments]),
        ...$details,
        ...$logFakes,
        VallicProvider::API_URL.'/tasks*' => Http::response(['tasks' => $tasks, 'next_before' => null]),
    ]);
}

function vallicTask(array $overrides = []): array
{
    return [
        'id' => 900, 'type' => 'deploy', 'state' => 'succeeded', 'attempts' => 1, 'max_attempts' => 1, 'message' => 'Deployed release 12',
        'exit_code' => 0, 'created' => now()->subMinutes(10)->getTimestamp(), 'started' => now()->subMinutes(10)->getTimestamp(),
        'finished' => now()->subMinutes(8)->getTimestamp(), 'environment' => ['id' => 301, 'slug' => 'shop-17-dev-feature-banner'], 'server' => null,
        ...$overrides,
    ];
}

function vallicLog(string $content, int $offset = 0, ?int $size = null): array
{
    $size ??= $offset + strlen($content);

    return ['log' => [], 'offset' => $offset, 'content' => $content, 'next_offset' => $offset + strlen($content), 'size' => $size, 'truncated' => false, 'state' => 'succeeded', 'complete' => true];
}

test('an admin saves a verified Vallic Cloud token, stored encrypted and never shown again', function () {
    [$user, $organisation] = vallicTeam();
    fakeVallic();

    $this->actingAs($user)->put(route('settings.hosting.update', 'vallic'), ['credential' => VALLIC_TOKEN])
        ->assertRedirect(route('settings.hosting'));

    $connection = HostingConnection::sole();
    expect($connection->organisation_id)->toBe($organisation->id)
        ->and($connection->provider)->toBe('vallic')
        ->and($connection->credential)->toBe(VALLIC_TOKEN)
        ->and($connection->credential_hint)->toBe('9911')
        ->and(DB::table('hosting_connections')->value('credential'))->not->toContain('vcp_');

    Http::assertSent(fn (Request $request) => $request->url() === VallicProvider::API_URL.'/me' && $request->hasHeader('Authorization', 'Bearer '.VALLIC_TOKEN));
    $this->get(route('settings.hosting'))->assertOk()->assertSee('Vallic Cloud')->assertSee('9911')->assertDontSee(VALLIC_TOKEN);
});

test('a token Vallic Cloud rejects is not saved', function () {
    [$user] = vallicTeam();
    fakeVallic(meStatus: 401);

    $this->actingAs($user)->put(route('settings.hosting.update', 'vallic'), ['credential' => VALLIC_TOKEN])
        ->assertSessionHasErrors('credential');

    expect(HostingConnection::count())->toBe(0);
});

test('a repository links to a Vallic Cloud project by machine name, stored by its number', function () {
    [$user, $organisation, $project, $repository] = vallicTeam();
    connectVallic($organisation);
    fakeVallic();

    $this->actingAs($user)->put(route('projects.repositories.hosting', [$project, $repository]), ['provider' => 'vallic', 'site_id' => 'shop'])
        ->assertSessionHasNoErrors();

    expect($repository->fresh())
        ->hosting_provider->toBe('vallic')
        ->hosting_site_id->toBe('17')
        ->hosting_site_name->toBe('Shop');

    $this->put(route('projects.repositories.hosting', [$project, $repository]), ['provider' => 'vallic', 'site_id' => 'someone-elses'])
        ->assertSessionHasErrors('site_id');
    $this->put(route('projects.repositories.hosting', [$project, $repository]), ['provider' => 'vallic', 'site_id' => '../me'])
        ->assertSessionHasErrors('site_id');
    Http::assertSentCount(2);
});

test('a task shows the development environment for its branch, with only GET requests', function () {
    [, $organisation, $project, $repository] = vallicTeam();
    connectVallic($organisation);
    linkVallic($repository);
    $task = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'branch' => 'feature/banner', 'pull_request_number' => 42]);
    fakeVallic([
        vallicEnvironment(['id' => 300, 'name' => 'production', 'type' => 'production', 'git_ref' => 'feature/banner']),
        vallicEnvironment(['id' => 299, 'project' => 99]),
        vallicEnvironment(),
    ], [vallicTask(['state' => 'failed'])]);

    $preview = app(PreviewFinder::class)->for($task);

    expect($preview['state'])->toBe(PreviewFinder::FOUND)
        ->and($preview['environment']->id)->toBe('301')
        ->and($preview['environment']->name)->toBe('dev-feature-banner')
        ->and($preview['environment']->url)->toBe('https://dev-feature-banner.vallic.cloud')
        ->and($preview['environment']->status)->toBe('active')
        ->and($preview['environment']->lastDeploySucceeded)->toBeFalse();

    Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/tasks?') && str_contains($request->url(), 'environment=301'));
});

test('a branch with no Vallic Cloud environment, or none yet, reads clearly', function () {
    [$user, $organisation, $project, $repository] = vallicTeam();
    connectVallic($organisation);
    linkVallic($repository);
    $other = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'branch' => 'feature/other']);
    fakeVallic([vallicEnvironment()]);

    expect(app(PreviewFinder::class)->for($other)['state'])->toBe(PreviewFinder::NOT_FOUND);

    Http::fake([VallicProvider::API_URL.'/*' => fn () => throw new ConnectionException('down')]);
    $unreachable = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'branch' => 'feature/x']);
    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $unreachable]))->assertOk()->assertSee('couldn\'t reach Vallic Cloud', false);
});

test('only https addresses from Vallic Cloud become links', function () {
    [, $organisation, $project, $repository] = vallicTeam();
    connectVallic($organisation);
    linkVallic($repository);
    $task = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'branch' => 'feature/banner']);
    fakeVallic([vallicEnvironment(['url' => 'javascript:alert(1)'])]);

    expect(app(PreviewFinder::class)->for($task)['environment']->url)->toBeNull();
});

test('a developer reads the environment\'s builds and deploys with the end of each log, and it is audited', function () {
    [$user, $organisation, $project, $repository] = vallicTeam(OrganisationRole::Developer);
    connectVallic($organisation);
    linkVallic($repository);
    $task = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'branch' => 'feature/banner']);
    $long = implode("\n", array_map(fn ($i) => 'step '.$i, range(1, 8000)));
    fakeVallic([vallicEnvironment()], [
        vallicTask(),
        vallicTask(['id' => 905, 'type' => 'build', 'state' => 'failed', 'message' => 'Build of feature/banner failed']),
    ], logs: [
        900 => Http::response(vallicLog("Deploying\nDone")),
        905 => Http::sequence()
            ->push(vallicLog(substr($long, 0, 1000), 0, strlen($long)))
            ->push(vallicLog("partial line\n<script>alert(1)</script>\n".substr($long, -30000), strlen($long) - 40000, strlen($long))),
    ]);

    $this->actingAs($user)->get(route('projects.tasks.deploys', [$project, $task]))
        ->assertOk()
        ->assertSeeInOrder(['Failed', 'Build of feature/banner failed', 'step 8000', 'Succeeded', 'Deployed release 12', 'Done'])
        ->assertDontSee('<script>alert(1)</script>', false);

    expect(AuditEvent::where('action', 'hosting.deploy_logs_viewed')->value('metadata'))->toEqual(['provider' => 'vallic', 'environment' => 'dev-feature-banner']);
    Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/tasks/905/log?offset='.(strlen($long) - 40000)));
});

test('an expired Vallic Cloud token shows the platform as unavailable rather than failing the page', function () {
    [$user, $organisation, $project, $repository] = vallicTeam();
    connectVallic($organisation);
    linkVallic($repository);
    $task = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'branch' => 'feature/banner']);
    Http::preventStrayRequests();
    Http::fake([VallicProvider::API_URL.'/*' => Http::response(['error' => ['code' => 'unauthenticated']], 401)]);

    expect(app(PreviewFinder::class)->for($task)['state'])->toBe(PreviewFinder::UNAVAILABLE);
});

test('a team never uses another team\'s Vallic Cloud token', function () {
    [, $teamA] = vallicTeam();
    [$userB, , $projectB, $repositoryB] = vallicTeam();
    connectVallic($teamA, 'vcp_teamaaaaaaaaaaaaaaaaaaaa1111');
    linkVallic($repositoryB);
    $task = Task::factory()->for($projectB)->create(['project_repository_id' => $repositoryB->id, 'branch' => 'feature/banner']);
    fakeVallic([vallicEnvironment()]);

    expect(app(PreviewFinder::class)->for($task)['state'])->toBe(PreviewFinder::NOT_CONNECTED);
    $this->actingAs($userB)->put(route('projects.repositories.hosting', [$projectB, $repositoryB]), ['provider' => 'vallic', 'site_id' => 'shop'])
        ->assertSessionHasErrors('site_id');
    // The label shown beside a connected token's last characters. Those four digits alone can turn up in the page's random ids and CSRF tokens.
    $this->get(route('settings.hosting'))->assertOk()->assertDontSee('token ending');
    $this->delete(route('settings.hosting.destroy', 'vallic'))->assertNotFound();
    Http::assertNothingSent();
});

test('site watching says Vallic Cloud is not supported yet', function () {
    [$user, $organisation, $project, $repository] = vallicTeam();
    connectVallic($organisation);
    linkVallic($repository);

    $this->actingAs($user)->get(route('projects.settings', $project))
        ->assertOk()
        ->assertSee('Vallic Cloud project ID')
        ->assertSee('Pilot can\'t read live site numbers from Vallic Cloud yet', false);
});
