<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\HostingConnection;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\User;
use App\Services\CurrentOrganisation;
use App\Services\Hosting\HostAddresses;
use App\Services\Hosting\HostingDeployment;
use App\Services\Hosting\HostingEnvironment;
use App\Services\Hosting\HostingUnavailable;
use App\Services\Hosting\Lifna\LifnaCredential;
use App\Services\Hosting\Lifna\LifnaProvider;
use App\Services\Hosting\PublicHttp;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const LIFNA_URL = 'https://lifna.example.com';

/** Says what every name looked up resolves to; several lists are successive answers. */
function lifnaResolvesTo(array ...$answers): void
{
    test()->mock(HostAddresses::class)->shouldReceive('for')->andReturn(...$answers);
}

// No test asks real DNS.
beforeEach(fn () => lifnaResolvesTo(['93.184.215.14']));

function lifnaTeam(OrganisationRole $role = OrganisationRole::Admin): array
{
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role]);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);

    return [$user, $organisation, $project, $repository];
}

function connectLifna(Organisation $organisation, array $overrides = []): HostingConnection
{
    $credential = new LifnaCredential(
        LIFNA_URL,
        LIFNA_URL.'/api/oauth/token',
        'lmc_client1234',
        $overrides['access'] ?? 'lmcp_access',
        $overrides['refresh'] ?? 'lmcr_refresh',
        $overrides['expires'] ?? now()->toImmutable()->addHour(),
    );

    return $organisation->hostingConnections()->create([
        'provider' => 'lifna', 'credential' => $credential->toJson(), 'credential_hint' => '1234', 'label' => 'Acme Agency on lifna.example.com', 'verified_at' => now(),
    ]);
}

/** @param  array<string, mixed>  $results  structured results by tool name, or 'error' */
function fakeLifna(array $results, array $extra = []): void
{
    Http::preventStrayRequests();
    Http::fake($extra + [
        LIFNA_URL.'/api/mcp' => function (Request $request) use ($results) {
            $tool = $request['params']['name'];
            $result = $results[$tool] ?? 'error';
            // Like Lifna, answer "not available" for any site other than the one this team shares.
            if ((json_decode($request->body(), true)['params']['arguments']['site'] ?? 'acme-shop') !== 'acme-shop') {
                $result = 'error';
            }

            return Http::response(['jsonrpc' => '2.0', 'id' => $request['id'], 'result' => $result === 'error'
                ? ['content' => [['type' => 'text', 'text' => 'No site']], 'isError' => true]
                : ['content' => [], 'structuredContent' => $result, 'isError' => false]]);
        },
    ]);
}

function lifnaSite(array $environments = []): array
{
    return ['site' => ['slug' => 'acme-shop', 'name' => 'Acme Shop', 'environments' => $environments]];
}

test('connecting sends the admin to Lifna with PKCE and read-only scope, and the callback stores the team connection', function (): void {
    [$user, $organisation] = lifnaTeam();
    Http::preventStrayRequests();
    Http::fake([
        LIFNA_URL.'/.well-known/oauth-authorization-server' => Http::response([
            'authorization_endpoint' => LIFNA_URL.'/oauth/authorize',
            'token_endpoint' => LIFNA_URL.'/api/oauth/token',
            'registration_endpoint' => LIFNA_URL.'/api/oauth/register',
        ]),
        LIFNA_URL.'/api/oauth/register' => Http::response(['client_id' => 'lmc_client1234'], 201),
        LIFNA_URL.'/api/oauth/token' => Http::response(['access_token' => 'lmcp_new', 'refresh_token' => 'lmcr_new', 'expires_in' => 3600, 'token_type' => 'Bearer']),
        LIFNA_URL.'/api/mcp' => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['structuredContent' => ['team' => ['name' => 'Acme Agency', 'slug' => 'acme-agency'], 'sites' => []], 'isError' => false]]),
    ]);

    $location = $this->actingAs($user)->post(route('settings.hosting.lifna.connect'), ['lifna_url' => LIFNA_URL.'/'])
        ->assertRedirect()->headers->get('Location');

    expect($location)->toStartWith(LIFNA_URL.'/oauth/authorize?');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    expect($query['scope'])->toBe('mcp:read')
        ->and($query['code_challenge_method'])->toBe('S256')
        ->and($query['client_id'])->toBe('lmc_client1234')
        ->and($query['redirect_uri'])->toBe(route('settings.hosting.lifna.callback'));

    Http::assertSent(fn (Request $request) => $request->url() === LIFNA_URL.'/api/oauth/register' && $request['client_name'] === 'Lifna Pilot');

    $this->get(route('settings.hosting.lifna.callback', ['code' => 'lmca_code', 'state' => $query['state']]))
        ->assertRedirect(route('settings.hosting'))
        ->assertSessionHas('status', 'Lifna connected: Acme Agency on lifna.example.com.');

    Http::assertSent(fn (Request $request) => $request->url() === LIFNA_URL.'/api/oauth/token'
        && $request['grant_type'] === 'authorization_code' && is_string($request['code_verifier']) && strlen($request['code_verifier']) === 64);

    $connection = $organisation->hostingConnections()->where('provider', 'lifna')->sole();
    $credential = LifnaCredential::fromConnection($connection);
    expect($connection->label)->toBe('Acme Agency on lifna.example.com')
        ->and($credential->accessToken)->toBe('lmcp_new')
        ->and($credential->refreshToken)->toBe('lmcr_new')
        ->and(DB::table('hosting_connections')->value('credential'))->not->toContain('lmcr_new')
        ->and(AuditEvent::where('action', 'hosting.connection.saved')->exists())->toBeTrue();

    $this->get(route('settings.hosting'))->assertOk()->assertSee('Connected to Acme Agency on lifna.example.com');
});

test('the callback refuses a state from another session', function (): void {
    [$user, $organisation] = lifnaTeam();
    Http::preventStrayRequests();

    $this->actingAs($user)->withSession(['lifna_connect' => ['state' => 'expected', 'organisation_id' => (string) $organisation->id]])
        ->get(route('settings.hosting.lifna.callback', ['code' => 'x', 'state' => 'forged']))
        ->assertRedirect(route('settings.hosting'))
        ->assertSessionHasErrors('lifna_url');

    expect($organisation->hostingConnections()->count())->toBe(0);
});

test('a callback cannot land on a different team than the one that started it', function (): void {
    [$user, $organisation] = lifnaTeam();
    $other = Organisation::factory()->create();
    $other->members()->attach($user->id, ['role' => OrganisationRole::Owner]);
    app(CurrentOrganisation::class)->switch($user, $organisation);
    Http::preventStrayRequests();

    $this->actingAs($user)->withSession(['lifna_connect' => ['state' => 's', 'organisation_id' => (string) $other->id], 'current_organisation_id' => $organisation->id])
        ->get(route('settings.hosting.lifna.callback', ['code' => 'x', 'state' => 's']))
        ->assertSessionHasErrors('lifna_url');

    expect(HostingConnection::count())->toBe(0);
});

test('only https Lifna addresses on public hosts are accepted, and endpoints must stay on that host', function (): void {
    [$user] = lifnaTeam();
    Http::preventStrayRequests();
    Http::fake([
        LIFNA_URL.'/.well-known/oauth-authorization-server' => Http::response([
            'authorization_endpoint' => 'https://evil.example.net/authorize',
            'token_endpoint' => LIFNA_URL.'/api/oauth/token',
            'registration_endpoint' => LIFNA_URL.'/api/oauth/register',
        ]),
    ]);

    $this->actingAs($user)->post(route('settings.hosting.lifna.connect'), ['lifna_url' => 'http://lifna.example.com'])->assertSessionHasErrors('lifna_url');
    $this->post(route('settings.hosting.lifna.connect'), ['lifna_url' => LIFNA_URL])->assertSessionHasErrors('lifna_url');

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'register'));
});

test('an address that leads inside the network is refused before anything is sent', function (array $addresses): void {
    [$user] = lifnaTeam();
    lifnaResolvesTo($addresses);
    Http::fake();

    $this->actingAs($user)->post(route('settings.hosting.lifna.connect'), ['lifna_url' => LIFNA_URL])->assertSessionHasErrors('lifna_url');

    Http::assertNothingSent();
})->with([
    'loopback' => [['127.0.0.1']],
    'private' => [['10.0.0.4']],
    'cloud metadata' => [['169.254.169.254']],
    'carrier-grade NAT, used inside clouds' => [['100.64.0.1']],
    'one public address and one private' => [['93.184.215.14', '10.0.0.4']],
    'private IPv6 only' => [['fd00::1']],
    'IPv4 inside IPv6' => [['::ffff:169.254.169.254']],
    'IPv4 through NAT64' => [['64:ff9b::a9fe:a9fe']],
    'nothing' => [[]],
]);

test('IPv6 and IPv4 addresses typed as they are get the same check', function (): void {
    $addresses = new HostAddresses;

    expect($addresses->for('[::1]'))->toBe(['::1'])
        ->and($addresses->for('127.0.0.1'))->toBe(['127.0.0.1']);
});

test('a name that starts pointing inside the network after connecting is not called', function (): void {
    [, $organisation] = lifnaTeam();
    $connection = connectLifna($organisation);
    lifnaResolvesTo(['169.254.169.254']);
    Http::fake();

    expect(fn () => app(LifnaProvider::class)->site($connection, 'acme-shop'))->toThrow(HostingUnavailable::class);
    Http::assertNothingSent();
});

test('requests are pinned to the addresses that were checked and never follow a redirect', function (): void {
    lifnaResolvesTo(['93.184.215.14', '2606:2800:21f:cb07::1']);

    expect(app(PublicHttp::class)->to(LIFNA_URL.'/api/mcp')->getOptions())
        ->toMatchArray(['allow_redirects' => false, 'curl' => [CURLOPT_RESOLVE => ['lifna.example.com:443:93.184.215.14,2606:2800:21f:cb07::1']]]);
});

test('developers cannot connect Lifna', function (): void {
    [$user] = lifnaTeam(OrganisationRole::Developer);
    Http::preventStrayRequests();

    $this->actingAs($user)->post(route('settings.hosting.lifna.connect'), ['lifna_url' => LIFNA_URL])->assertForbidden();
});

test('a repository links to a Lifna site the connection can see', function (): void {
    [$user, $organisation, $project, $repository] = lifnaTeam();
    connectLifna($organisation);
    fakeLifna(['get_site' => lifnaSite()]);

    $this->actingAs($user)->put(route('projects.repositories.hosting', [$project, $repository]), ['provider' => 'lifna', 'site_id' => 'acme-shop'])
        ->assertRedirect();

    expect($repository->fresh()->hosting_site_name)->toBe('Acme Shop');

    $this->put(route('projects.repositories.hosting', [$project, $repository]), ['provider' => 'lifna', 'site_id' => 'someone-else'])
        ->assertSessionHasErrors('site_id');
});

test('the preview is the environment built for the task branch', function (): void {
    [, $organisation] = lifnaTeam();
    $connection = connectLifna($organisation);
    fakeLifna(['get_site' => lifnaSite([
        ['slug' => 'main', 'name' => 'Production', 'branch' => 'main', 'status' => 'active', 'url' => 'https://acme.example.com'],
        ['slug' => 'feature-cart', 'name' => 'feature/cart', 'branch' => 'feature/cart', 'status' => 'active', 'url' => 'https://feature-cart.acme.lifna.example.com',
            'latest_deployment' => ['status' => 'success', 'finished_at' => '2026-12-15T09:00:00Z']],
        ['slug' => 'feature-js', 'branch' => 'feature/js', 'status' => 'provisioning', 'url' => 'javascript:alert(1)'],
    ])]);

    $provider = app(LifnaProvider::class);
    $preview = $provider->preview($connection, 'acme-shop', 'feature/cart', 12);

    expect($preview->id)->toBe('feature-cart')
        ->and($preview->status)->toBe(HostingEnvironment::STATUS_ACTIVE)
        ->and($preview->url)->toBe('https://feature-cart.acme.lifna.example.com')
        ->and($preview->lastDeploySucceeded)->toBeTrue()
        ->and($preview->consoleUrl)->toBe(LIFNA_URL.'/sites/acme-shop/environments/feature-cart')
        ->and($provider->preview($connection, 'acme-shop', 'feature/js', null)->url)->toBeNull()
        ->and($provider->preview($connection, 'acme-shop', 'nope', null))->toBeNull()
        ->and($provider->preview($connection, '../etc', 'main', null))->toBeNull();
});

test('deploys map to Pilot states and only the newest log is fetched', function (): void {
    [, $organisation] = lifnaTeam();
    $connection = connectLifna($organisation);
    fakeLifna([
        'list_deployments' => ['deployments' => [
            ['id' => 9, 'status' => 'failed', 'branch' => 'feature/cart', 'commit_message' => 'Add cart', 'started_at' => '2026-12-15T09:00:00Z', 'finished_at' => '2026-12-15T09:03:00Z'],
            ['id' => 8, 'status' => 'success', 'branch' => 'feature/cart', 'commit_message' => null],
        ]],
        'get_deployment_log' => ['log' => "composer install\nError: drush updb failed"],
    ]);

    $environment = new HostingEnvironment('feature-cart', 'feature/cart', HostingEnvironment::STATUS_ACTIVE, null);
    $deployments = app(LifnaProvider::class)->deployments($connection, 'acme-shop', $environment);

    expect($deployments)->toHaveCount(2)
        ->and($deployments[0]->state)->toBe(HostingDeployment::STATE_FAILED)
        ->and($deployments[0]->summary)->toBe('Add cart')
        ->and($deployments[0]->log)->toContain('drush updb failed')
        ->and($deployments[1]->state)->toBe(HostingDeployment::STATE_SUCCEEDED)
        ->and($deployments[1]->summary)->toBe('Deploy of feature/cart')
        ->and($deployments[1]->log)->toBeNull();

    Http::assertSentCount(2);
});

test('an expired access token is refreshed once and the rotated tokens are saved', function (): void {
    [, $organisation] = lifnaTeam();
    $connection = connectLifna($organisation, ['expires' => now()->toImmutable()->subMinute()]);
    fakeLifna(['get_site' => lifnaSite()], [
        LIFNA_URL.'/api/oauth/token' => Http::response(['access_token' => 'lmcp_rotated', 'refresh_token' => 'lmcr_rotated', 'expires_in' => 3600]),
    ]);

    expect(app(LifnaProvider::class)->site($connection, 'acme-shop')->name)->toBe('Acme Shop');

    $credential = LifnaCredential::fromConnection($connection->fresh());
    expect($credential->accessToken)->toBe('lmcp_rotated')
        ->and($credential->refreshToken)->toBe('lmcr_rotated');

    Http::assertSent(fn (Request $request) => $request->url() === LIFNA_URL.'/api/oauth/token' && $request['refresh_token'] === 'lmcr_refresh');
    Http::assertSent(fn (Request $request) => $request->url() === LIFNA_URL.'/api/mcp' && $request->hasHeader('Authorization', 'Bearer lmcp_rotated'));
});

test('a revoked connection asks the team to connect again', function (): void {
    [, $organisation] = lifnaTeam();
    $connection = connectLifna($organisation);
    Http::preventStrayRequests();
    Http::fake([
        LIFNA_URL.'/api/mcp' => Http::response(['error' => 'invalid_token'], 401),
        LIFNA_URL.'/api/oauth/token' => Http::response(['error' => 'invalid_grant'], 400),
    ]);

    expect(fn () => app(LifnaProvider::class)->site($connection, 'acme-shop'))
        ->toThrow(HostingUnavailable::class, 'Connect Lifna Cloud again');
});

test('a Lifna connection is never readable by another team', function (): void {
    [, $organisation] = lifnaTeam();
    connectLifna($organisation);
    [$otherUser, , $otherProject, $otherRepository] = lifnaTeam();
    Http::preventStrayRequests();

    $this->actingAs($otherUser)->put(route('projects.repositories.hosting', [$otherProject, $otherRepository]), ['provider' => 'lifna', 'site_id' => 'acme-shop'])
        ->assertSessionHasErrors('site_id');
});

test('disconnecting deletes the stored tokens', function (): void {
    [$user, $organisation] = lifnaTeam();
    connectLifna($organisation);

    $this->actingAs($user)->delete(route('settings.hosting.destroy', 'lifna'))
        ->assertRedirect(route('settings.hosting'))
        ->assertSessionHas('status', 'Lifna Cloud disconnected.');

    expect($organisation->hostingConnections()->count())->toBe(0);
});
