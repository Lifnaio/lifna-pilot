<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\GitHubInstallation;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\User;
use App\Services\GitHub\GitHubApp;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    $this->publicKey = openssl_pkey_get_details($key)['key'];

    config()->set('services.github', [
        'app_id' => '12345',
        'app_slug' => 'lifna-pilot-test',
        'client_id' => 'Iv1.test',
        'client_secret' => 'shh',
        'private_key' => base64_encode($pem),
        'api_url' => 'https://api.github.com',
        'web_url' => 'https://github.com',
    ]);

    Http::preventStrayRequests();
});

function adminOf(?Organisation $organisation = null, OrganisationRole $role = OrganisationRole::Admin): array
{
    $user = User::factory()->create();
    $organisation ??= Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role]);

    return [$user, $organisation];
}

function fakeGitHub(array $userInstallations = [], array $repositories = [], ?string $orgRole = 'admin', int $userId = 1): void
{
    Http::fake([
        'api.github.com/user/memberships/orgs/*' => $orgRole
            ? Http::response(['state' => 'active', 'role' => $orgRole])
            : Http::response(['message' => 'Not Found'], 404),
        'api.github.com/user' => Http::response(['id' => $userId, 'login' => 'ada']),
        'github.com/login/oauth/access_token' => Http::response(['access_token' => 'ghu_test', 'token_type' => 'bearer']),
        'api.github.com/user/installations*' => Http::response(['total_count' => count($userInstallations), 'installations' => $userInstallations]),
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test'], 201),
        'api.github.com/installation/repositories*' => Http::response(['total_count' => count($repositories), 'repositories' => $repositories]),
    ]);
}

function ghInstallation(int $id, string $login = 'acme', string $type = 'Organization', int $accountId = 500): array
{
    return ['id' => $id, 'account' => ['id' => $accountId, 'login' => $login, 'type' => $type]];
}

function ghRepo(int $id, string $name): array
{
    return ['id' => $id, 'full_name' => $name, 'default_branch' => 'main', 'private' => true];
}

/** Walks start → setup → callback, returning the callback response. */
function connectInstallation($test, User $user, int $installationId)
{
    $test->actingAs($user)->post(route('github.connect'));
    $state = session('github_connect.install_state');
    $test->get(route('github.setup', ['installation_id' => $installationId, 'setup_action' => 'install', 'state' => $state]));

    return $test->get(route('github.callback', ['code' => 'abc', 'state' => session('github_connect.oauth_state')]));
}

test('the app JWT is RS256-signed with the configured key and a short expiry', function () {
    [$header, $payload, $signature] = explode('.', app(GitHubApp::class)->jwt());
    $decode = fn ($s) => base64_decode(strtr($s, '-_', '+/'));

    $claims = json_decode($decode($payload), true);
    expect(json_decode($decode($header), true)['alg'])->toBe('RS256')
        ->and($claims['iss'])->toBe('12345')
        ->and($claims['exp'] - time())->toBeLessThanOrEqual(600)
        ->and(openssl_verify("$header.$payload", $decode($signature), $this->publicKey, OPENSSL_ALGO_SHA256))->toBe(1);
});

test('connect sends an admin to the GitHub install page with a state', function () {
    [$user] = adminOf();

    $response = $this->actingAs($user)->post(route('github.connect'));

    $response->assertRedirectContains('https://github.com/apps/lifna-pilot-test/installations/new?state=');
});

test('developers and viewers cannot connect GitHub', function (OrganisationRole $role) {
    [$user] = adminOf(role: $role);

    $this->actingAs($user)->post(route('github.connect'))->assertForbidden();
})->with([OrganisationRole::Developer, OrganisationRole::Viewer]);

test('connect is unavailable when no GitHub App is configured', function () {
    config()->set('services.github.app_id', null);
    [$user] = adminOf();

    $this->actingAs($user)->post(route('github.connect'))->assertNotFound();
});

test('setup sends the user through OAuth with PKCE', function () {
    [$user] = adminOf();
    $this->actingAs($user)->post(route('github.connect'));

    $response = $this->get(route('github.setup', ['installation_id' => 42, 'setup_action' => 'install']));

    $response->assertRedirectContains('https://github.com/login/oauth/authorize?client_id=Iv1.test');
    expect($response->headers->get('Location'))->toContain('code_challenge_method=S256');
});

test('an installation the GitHub user can access is connected and audited', function () {
    [$user, $organisation] = adminOf();
    fakeGitHub([ghInstallation(42, 'acme')]);

    connectInstallation($this, $user, 42)->assertRedirect(route('repositories.index'));

    $installation = GitHubInstallation::sole();
    expect($installation->organisation_id)->toBe($organisation->id)
        ->and($installation->installation_id)->toBe(42)
        ->and($installation->account_login)->toBe('acme')
        ->and(AuditEvent::where('action', 'github.installation.connected')->exists())->toBeTrue();

    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'access_token') && $r['code_verifier'] !== null);
});

test('a forged installation id the GitHub user cannot access is refused', function () {
    [$user] = adminOf();
    fakeGitHub([ghInstallation(42)]);

    connectInstallation($this, $user, 999)->assertSessionHas('error');

    expect(GitHubInstallation::count())->toBe(0);
});

test('an org installation is refused unless the GitHub user is an org admin', function (?string $role) {
    [$user] = adminOf();
    fakeGitHub([ghInstallation(42)], orgRole: $role);

    connectInstallation($this, $user, 42)->assertSessionHas('error');

    expect(GitHubInstallation::count())->toBe(0);
})->with(['member' => 'member', 'not a member' => null]);

test('a personal installation can only be connected by that GitHub user', function () {
    [$user] = adminOf();
    fakeGitHub([ghInstallation(42, 'someone-else', 'User', accountId: 77)], userId: 1);

    connectInstallation($this, $user, 42)->assertSessionHas('error');
    expect(GitHubInstallation::count())->toBe(0);
});

test('the GitHub user can connect their own personal installation', function () {
    [$user] = adminOf();
    fakeGitHub([ghInstallation(42, 'ada', 'User', accountId: 1)], userId: 1);

    connectInstallation($this, $user, 42)->assertSessionHas('status');
    expect(GitHubInstallation::sole()->account_type)->toBe('User');
});

test('the callback rejects a wrong state', function () {
    [$user] = adminOf();
    fakeGitHub([ghInstallation(42)]);
    $this->actingAs($user)->post(route('github.connect'));
    $this->get(route('github.setup', ['installation_id' => 42]));

    $this->get(route('github.callback', ['code' => 'abc', 'state' => 'forged']))->assertSessionHas('error');

    expect(GitHubInstallation::count())->toBe(0);
    Http::assertNothingSent();
});

test('setup without a connect in progress does nothing', function () {
    [$user] = adminOf();

    $this->actingAs($user)->get(route('github.setup', ['installation_id' => 42]))->assertSessionHas('error');
});

test('an admin can add a repository the installation can see', function () {
    [$user, $organisation] = adminOf();
    $project = Project::factory()->for($organisation)->create();
    $installation = GitHubInstallation::factory()->for($organisation)->create(['installation_id' => 42]);
    fakeGitHub(repositories: [ghRepo(7, 'acme/shop'), ghRepo(8, 'acme/blog')]);

    $this->actingAs($user)->get(route('projects.repositories.create', $project))
        ->assertOk()->assertSee('acme/shop')->assertSee('acme/blog');

    $this->post(route('projects.repositories.store', $project), ['source' => 'github:'.$installation->id.':7'])
        ->assertRedirect(route('projects.repositories.index', $project));

    $repo = ProjectRepository::sole();
    expect($repo->full_name)->toBe('acme/shop')
        ->and($repo->project_id)->toBe($project->id)
        ->and(AuditEvent::where('action', 'project.repository.added')->exists())->toBeTrue();
});

test('a repository id the installation cannot see is rejected', function () {
    [$user, $organisation] = adminOf();
    $project = Project::factory()->for($organisation)->create();
    $installation = GitHubInstallation::factory()->for($organisation)->create();
    fakeGitHub(repositories: [ghRepo(7, 'acme/shop')]);

    $this->actingAs($user)->post(route('projects.repositories.store', $project), ['source' => 'github:'.$installation->id.':999'])
        ->assertSessionHasErrors('repository_id');

    expect(ProjectRepository::count())->toBe(0);
});

test('another organisation\'s installation cannot be used', function () {
    [$user, $organisation] = adminOf();
    $project = Project::factory()->for($organisation)->create();
    $foreign = GitHubInstallation::factory()->create();
    fakeGitHub(repositories: [ghRepo(7, 'victim/secret')]);

    $this->actingAs($user)->post(route('projects.repositories.store', $project), ['source' => 'github:'.$foreign->id.':7'])
        ->assertNotFound();

    expect(ProjectRepository::count())->toBe(0);
    Http::assertNothingSent();
});

test('developers cannot add or remove repositories', function () {
    [$user, $organisation] = adminOf(role: OrganisationRole::Developer);
    $project = Project::factory()->for($organisation)->create();
    $installation = GitHubInstallation::factory()->for($organisation)->create();
    $repo = ProjectRepository::factory()->for($project)->create(['github_installation_id' => $installation->id]);

    $this->actingAs($user)->get(route('projects.repositories.create', $project))->assertForbidden();
    $this->post(route('projects.repositories.store', $project), ['source' => 'github:'.$installation->id.':1'])->assertForbidden();
    $this->delete(route('projects.repositories.destroy', [$project, $repo]))->assertForbidden();
});

test('a repository can only be removed through its own project', function () {
    [$user, $organisation] = adminOf();
    $project = Project::factory()->for($organisation)->create();
    $other = Project::factory()->create();
    $foreignRepo = ProjectRepository::factory()->for($other)->create();

    $this->actingAs($user)->delete(route('projects.repositories.destroy', [$project, $foreignRepo]))->assertNotFound();

    expect(ProjectRepository::count())->toBe(1);
});

test('removing a repository is audited', function () {
    [$user, $organisation] = adminOf();
    $project = Project::factory()->for($organisation)->create();
    $installation = GitHubInstallation::factory()->for($organisation)->create();
    $repo = ProjectRepository::factory()->for($project)->create(['github_installation_id' => $installation->id]);

    $this->actingAs($user)->delete(route('projects.repositories.destroy', [$project, $repo]))->assertRedirect(route('projects.repositories.index', $project));

    expect(ProjectRepository::count())->toBe(0)
        ->and(AuditEvent::where('action', 'project.repository.removed')->exists())->toBeTrue();
});

test('users only see installations from their own organisations', function () {
    [$alice, $aliceOrg] = adminOf();
    GitHubInstallation::factory()->for($aliceOrg)->create(['account_login' => 'alice-co']);
    GitHubInstallation::factory()->create(['account_login' => 'bob-co']);

    expect($aliceOrg->githubInstallations()->pluck('account_login')->all())->toBe(['alice-co']);
});

test('a repository is connected once per team, and Starter stops a fourth active repository before it is added', function () {
    config(['pilot.billing.enabled' => true, 'pilot.billing.prices' => ['monthly' => 'price_monthly', 'yearly' => 'price_yearly']]);
    [$user, $organisation] = adminOf(role: OrganisationRole::Owner);
    $project = Project::factory()->for($organisation)->create();
    $other = Project::factory()->for($organisation)->create();
    $installation = GitHubInstallation::factory()->for($organisation)->create(['installation_id' => 42]);
    fakeGitHub(repositories: [ghRepo(7, 'acme/shop'), ghRepo(8, 'acme/blog'), ghRepo(9, 'acme/api'), ghRepo(10, 'acme/docs')]);

    $this->actingAs($user)->post(route('projects.repositories.store', $project), ['source' => 'github:'.$installation->id.':7'])->assertRedirect();
    // The same repository in another internal group is refused rather than counted twice.
    $this->post(route('projects.repositories.store', $other), ['source' => 'github:'.$installation->id.':7'])
        ->assertSessionHasErrors(['repository_id' => 'That repository is already connected to this team.']);
    $this->get(route('projects.repositories.create', $other))->assertDontSee('acme/shop');

    $this->post(route('projects.repositories.store', $project), ['source' => 'github:'.$installation->id.':8']);
    $this->post(route('projects.repositories.store', $other), ['source' => 'github:'.$installation->id.':9']);
    expect(ProjectRepository::count())->toBe(3);

    $this->get(route('projects.repositories.create', $project))->assertSee('This needs the Team plan')->assertSee('Starter includes 3 active repositories.');
    $this->from(route('projects.repositories.create', $project))->post(route('projects.repositories.store', $project), ['source' => 'github:'.$installation->id.':10'])
        ->assertSessionHas('plan_limit', true);
    expect(ProjectRepository::count())->toBe(3);
});

test('connecting GitHub links the person who proved the account, so they see the first repository they add', function () {
    [$user, $organisation] = adminOf(role: OrganisationRole::Owner);
    $organisation->forceFill(['repository_access' => 'provider', 'repository_access_reviewed_at' => now()])->save();
    $project = Project::factory()->for($organisation)->create();
    Http::fake([
        'api.github.com/repos/acme/shop/collaborators*' => Http::response([['id' => 1, 'login' => 'ada', 'role_name' => 'admin', 'permissions' => ['admin' => true, 'pull' => true]]]),
        'api.github.com/repos/*' => Http::response([]),
    ]);
    fakeGitHub([ghInstallation(42, 'acme')], [ghRepo(7, 'acme/shop')]);

    connectInstallation($this, $user, 42)->assertSessionHas('status', fn ($status) => str_contains($status, 'ada, is linked too'));
    expect($user->fresh()->github_user_id)->toBe(1)
        ->and(AuditEvent::where('action', 'account.github_linked')->exists())->toBeTrue();

    $this->post(route('projects.repositories.store', $project), ['source' => 'github:'.GitHubInstallation::sole()->id.':7'])->assertSessionHasNoErrors();
    $this->get(route('repositories.index'))->assertOk()->assertSee('data-repository="'.ProjectRepository::sole()->id.'"', false);
});

test('connecting GitHub leaves the account link alone when it is someone else\'s or already set', function () {
    User::factory()->create(['github_user_id' => 1, 'github_username' => 'ada']);
    [$user] = adminOf();
    fakeGitHub([ghInstallation(42, 'acme')]);

    connectInstallation($this, $user, 42)->assertSessionHas('status', 'Connected GitHub account acme.');
    expect($user->fresh()->github_user_id)->toBeNull();

    $user->forceFill(['github_user_id' => 5, 'github_username' => 'other'])->save();
    connectInstallation($this, $user, 42)->assertSessionHas('status', 'Connected GitHub account acme.');
    expect($user->fresh()->github_username)->toBe('other');
});

test('an owner whose GitHub account isn\'t linked is told to link it, and the setup never sticks', function () {
    [$user, $organisation] = adminOf(role: OrganisationRole::Owner);
    $organisation->forceFill(['repository_access' => 'provider', 'repository_access_reviewed_at' => now()])->save();
    $installation = GitHubInstallation::factory()->for($organisation)->create();
    ProjectRepository::factory()->for(Project::factory()->for($organisation))->create(['github_installation_id' => $installation->id]);

    $page = $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertSee('Link your own GitHub account')->getContent();
    expect($page)->toMatch('/data-setup-step="current" data-setup-key="account"/')
        ->and($page)->toMatch('/data-setup-step="done" data-setup-key="repository"/');

    $user->forceFill(['github_user_id' => 5, 'github_username' => 'ada'])->save();
    $this->get(route('dashboard'))->assertDontSee('Link your own GitHub account');
});
