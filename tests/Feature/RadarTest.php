<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\RepositoryVulnerability;
use App\Models\Task;
use App\Models\User;
use App\Services\Repositories\RepositoryAccess;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** @return array{0: User, 1: Organisation, 2: Project, 3: ProjectRepository} */
function radarTeam(OrganisationRole $role = OrganisationRole::Developer): array
{
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role]);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop', 'security_scanned_at' => now()->subHour()]);

    return [$user, $organisation, $project, $repository];
}

function radarAlert(ProjectRepository $repository, string $package, string $severity = 'high', array $extra = []): RepositoryVulnerability
{
    return $repository->vulnerabilities()->create([
        'advisory_id' => 'GHSA-'.md5($package), 'package' => $package, 'severity' => $severity, 'summary' => "Problem in {$package}", 'patched_version' => '2.0.0',
        'url' => 'https://github.com/acme/shop/security/dependabot/1', 'first_seen_at' => now()->subDays(3), 'last_seen_at' => now(), ...$extra,
    ]);
}

function radarGitHub(int $status = 200, array $alerts = []): void
{
    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $pem);
    config()->set('services.github', [
        'app_id' => '12345', 'app_slug' => 'pilot', 'client_id' => 'Iv1', 'client_secret' => 'x',
        'private_key' => base64_encode($pem), 'api_url' => 'https://api.github.com', 'web_url' => 'https://github.com',
    ]);
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test'], 201),
        'api.github.com/repos/acme/broken/dependabot/alerts*' => Http::response(['message' => 'no'], 403),
        'api.github.com/repos/*/dependabot/alerts*' => Http::response($alerts, $status),
    ]);
}

test('Radar lists the open alerts of every repository, worst first, and counts them', function () {
    [$user, , $project, $shop] = radarTeam();
    $blog = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/blog', 'security_scanned_at' => now()]);
    radarAlert($shop, 'vendor/low', 'low');
    radarAlert($blog, 'vendor/critical', 'critical');
    radarAlert($shop, 'vendor/newer-high', 'high', ['first_seen_at' => now()]);
    radarAlert($shop, 'vendor/older-high', 'high');
    radarAlert($shop, 'vendor/gone', 'critical', ['state' => RepositoryVulnerability::STATE_RESOLVED]);

    $this->actingAs($user)->get(route('radar'))->assertOk()
        ->assertSeeInOrder(['Critical', '1', 'High', '2', 'Medium', '0', 'Low', '1'])
        ->assertSeeInOrder(['vendor/critical', 'acme/blog', 'vendor/older-high', 'vendor/newer-high', 'vendor/low'])
        ->assertDontSee('vendor/gone')
        ->assertDontSee('data-radar-clear', false);

    $this->get(route('dashboard'))->assertSee('href="'.route('radar').'"', false);
});

test('the filters narrow the list, and an unknown value is ignored', function () {
    Bus::fake();
    [$user, , $project, $shop] = radarTeam();
    $blog = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/blog', 'security_scanned_at' => now()]);
    $task = Task::factory()->for($project)->create(['project_repository_id' => $shop->id]);
    radarAlert($shop, 'vendor/started', 'critical', ['task_id' => $task->id]);
    radarAlert($shop, 'vendor/waiting', 'high');
    radarAlert($blog, 'vendor/blog', 'high');
    radarAlert($blog, 'vendor/gone', 'low', ['state' => RepositoryVulnerability::STATE_RESOLVED]);

    $sees = function (array $query, array $packages) use ($user) {
        $page = $this->actingAs($user)->get(route('radar', $query))->assertOk();
        foreach (['vendor/started', 'vendor/waiting', 'vendor/blog', 'vendor/gone'] as $package) {
            in_array($package, $packages, true) ? $page->assertSee($package) : $page->assertDontSee($package);
        }
    };

    $sees(['show' => 'not-started'], ['vendor/waiting', 'vendor/blog']);
    $sees(['show' => 'in-a-task'], ['vendor/started']);
    $sees(['show' => 'resolved'], ['vendor/gone']);
    $sees(['severity' => 'high', 'repository' => $blog->id], ['vendor/blog']);
    $sees(['show' => 'nonsense', 'severity' => 'nonsense', 'repository' => 'nonsense'], ['vendor/started', 'vendor/waiting', 'vendor/blog']);
    $sees(['show' => ['a'], 'severity' => ['b']], ['vendor/started', 'vendor/waiting', 'vendor/blog']);
    $sees(['severity' => 'medium'], []);
});

test('starting an update from Radar opens its task, and Radar links to it afterwards', function () {
    Bus::fake();
    [$user, , $project, $shop] = radarTeam();
    $alert = radarAlert($shop, 'drupal/core', 'critical');
    $start = route('projects.repositories.security.task', [$project, $shop, $alert]);

    $this->actingAs($user)->get(route('radar'))->assertSee($start, false);
    $this->post($start)->assertRedirect();
    $task = Task::sole();

    $this->get(route('radar'))->assertDontSee($start, false)->assertSee(route('projects.tasks.show', [$project, $task]), false);

    // Merging isn't proof: the alert stays open until a scan no longer finds it.
    $task->update(['status' => Task::STATUS_MERGED]);
    $this->get(route('radar'))->assertSee('drupal/core')->assertSee('data-awaiting-scan', false);
});

test('Radar says all is well only when every GitHub repository\'s last scan worked', function () {
    [$user, , $project, $shop] = radarTeam();

    $this->actingAs($user)->get(route('radar'))->assertSee('data-radar-clear', false);

    $blog = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/blog']);
    $this->get(route('radar'))->assertSee('data-radar-partial', false)->assertDontSee('data-radar-clear', false)->assertSee('Not scanned yet');

    $blog->update(['security_scanned_at' => now()->subWeek(), 'security_scan_error' => 'GitHub said no.']);
    $this->get(route('radar'))->assertSee('data-radar-partial', false)->assertSee('data-radar-failed', false)->assertSee('GitHub said no.');

    ProjectRepository::query()->update(['security_scanned_at' => null, 'security_scan_error' => null]);
    $this->get(route('radar'))->assertSee('data-radar-unscanned', false)->assertDontSee('data-radar-counts', false);
});

test('scanning every repository reads each one, and one that fails doesn\'t stop the rest', function () {
    [$user, $organisation, $project, $shop] = radarTeam();
    ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/broken']);
    $legacy = ProjectRepository::factory()->for($project)->create(['provider' => ProjectRepository::PROVIDER_GITLAB, 'full_name' => 'acme/legacy', 'github_installation_id' => null, 'github_repository_id' => null, 'gitlab_host' => 'gitlab.com', 'gitlab_project_id' => 9]);
    $theirs = ProjectRepository::factory()->create(['full_name' => 'other/site']);
    radarGitHub(alerts: [[
        'number' => 1, 'html_url' => 'https://github.com/acme/shop/security/dependabot/1',
        'dependency' => ['package' => ['ecosystem' => 'composer', 'name' => 'twig/twig'], 'manifest_path' => 'composer.lock'],
        'security_advisory' => ['ghsa_id' => 'GHSA-aaaa', 'cve_id' => null, 'summary' => 'Sandbox bypass', 'severity' => 'medium'],
        'security_vulnerability' => ['vulnerable_version_range' => '< 3', 'first_patched_version' => ['identifier' => '3.0']],
    ]]);

    $this->actingAs($user)->from(route('radar'))->post(route('radar.scan'))->assertRedirect(route('radar'))
        ->assertSessionHas('status', fn (string $status) => str_starts_with($status, 'Scanning 2 repositories.'));

    // Before another request: in a test, work queued for after a response runs again after the next one.
    expect(AuditEvent::where('action', 'security.repository_scanned')->where('organisation_id', $organisation->id)->where('actor_id', $user->id)->count())->toBe(1);

    $this->get(route('radar'))->assertSee('twig/twig')->assertSee('Dependabot alerts&quot; read permission', false)->assertSee('GitLab repositories can\'t be scanned yet', false);
    expect($shop->vulnerabilities()->open()->count())->toBe(1)
        ->and($legacy->fresh()->security_scanned_at)->toBeNull()
        ->and($theirs->fresh()->security_scanned_at)->toBeNull()
        ->and(Task::count())->toBe(0);
});

test('Radar shows which repositories their workflow scans every day', function () {
    [$user, , , $shop] = radarTeam(OrganisationRole::Admin);

    $this->actingAs($user)->get(route('radar'))->assertSee('only when someone asks');
    changeWorkflow($shop, $user, ['security' => ['scan' => 'daily']]);
    $this->get(route('radar'))->assertSee('every day')->assertDontSee('only when someone asks');
});

test('reviewers and viewers can read Radar but not scan or start anything', function (OrganisationRole $role) {
    [$user, , $project, $shop] = radarTeam($role);
    $alert = radarAlert($shop, 'drupal/core', 'critical', ['ticket_state' => RepositoryVulnerability::TICKET_SUGGESTED]);

    $this->actingAs($user)->get(route('radar'))->assertOk()->assertSee('drupal/core')
        ->assertDontSee('Start the update')->assertDontSee('Scan now')->assertDontSee(route('radar.scan'), false)->assertDontSee('data-ticket-suggestion', false);
    $this->post(route('radar.scan'))->assertForbidden();
    $this->post(route('projects.repositories.security.task', [$project, $shop, $alert]))->assertForbidden();
})->with([OrganisationRole::Reviewer, OrganisationRole::Viewer]);

test('another team\'s alerts never show, whatever the address asks for', function () {
    [, , , $shop] = radarTeam();
    radarAlert($shop, 'drupal/core', 'critical');
    [$outsider] = radarTeam(OrganisationRole::Owner);

    $this->actingAs($outsider)->get(route('radar'))->assertOk()->assertDontSee('drupal/core');
    $this->get(route('radar', ['repository' => $shop->id]))->assertOk()->assertDontSee('drupal/core')->assertSee('data-radar-clear', false);
});

test('someone who can\'t read a repository on GitHub sees none of its alerts, counts or scans', function () {
    [$user, $organisation, $project, $shop] = radarTeam();
    $secret = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/payments', 'security_scanned_at' => now()]);
    radarAlert($shop, 'vendor/shop', 'high');
    $hidden = radarAlert($secret, 'vendor/payments', 'critical');
    // A task on both repositories is hidden with the one this person can't read.
    $task = Task::factory()->for($project)->create(['project_repository_id' => $secret->id, 'title' => 'Secret work']);
    $task->repositories()->syncWithoutDetaching([$shop->id]);
    radarAlert($shop, 'vendor/shared', 'low', ['task_id' => $task->id]);
    $organisation->forceFill(['repository_access' => RepositoryAccess::MODE_PROVIDER])->save();
    DB::table('repository_access')->insert(['project_repository_id' => $shop->id, 'user_id' => $user->id, 'permission' => 'write', 'allowed' => true, 'checked_at' => now()]);

    $this->actingAs($user)->get(route('radar'))->assertOk()
        ->assertSee('vendor/shop')->assertDontSee('vendor/payments')->assertDontSee('acme/payments')->assertDontSee('Secret work')
        ->assertSeeInOrder(['Critical', '0', 'High', '1'])
        ->assertSee('In a task you can\'t open', false);
    $this->get(route('radar', ['repository' => $secret->id]))->assertDontSee('vendor/payments');

    radarGitHub();
    $this->post(route('radar.scan'))->assertSessionHas('status', fn (string $status) => str_starts_with($status, 'Scanning 1 repository.'));
    expect($hidden->fresh()->state)->toBe(RepositoryVulnerability::STATE_OPEN);
});

test('a long list is split into pages that keep the filters', function () {
    [$user, , , $shop] = radarTeam();
    foreach (range(1, 51) as $i) {
        radarAlert($shop, "vendor/package-{$i}", 'high');
    }

    $this->actingAs($user)->get(route('radar', ['severity' => 'high']))->assertDontSee('vendor/package-51')->assertSee('page=2', false)->assertSee('severity=high', false);
    $this->get(route('radar', ['severity' => 'high', 'page' => 2]))->assertSee('vendor/package-51');
});

test('Radar needs a signed-in person', function () {
    $this->get(route('radar'))->assertRedirect(route('login'));
    $this->post(route('radar.scan'))->assertRedirect(route('login'));
});

test('the Repositories page never calls a repository with open vulnerabilities ready', function () {
    [$user, $organisation, $project, $shop] = radarTeam();
    $blog = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/blog', 'security_scanned_at' => now()]);
    $docs = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/docs', 'security_scanned_at' => now()]);
    radarAlert($shop, 'vendor/critical', 'critical');
    radarAlert($shop, 'vendor/low', 'low');
    radarAlert($blog, 'vendor/medium', 'medium');
    radarAlert($docs, 'vendor/gone', 'critical', ['state' => RepositoryVulnerability::STATE_RESOLVED]);
    [, , , $rival] = radarTeam();
    radarAlert($rival, 'rival/secret', 'critical');

    $html = $this->actingAs($user)->get(route('repositories.index'))->assertOk()->getContent();
    $row = fn (ProjectRepository $repository) => preg_match('/<li[^>]*data-repository="'.$repository->id.'".*?data-lifna-menu-button/s', $html, $m) ? preg_replace('/\s+/', ' ', strip_tags($m[0])) : '';

    expect($row($shop))->toContain('2 open vulnerabilities, 1 serious')->not->toContain('Ready')
        ->and($row($blog))->toContain('1 open vulnerability')->not->toContain('serious')->not->toContain('Ready')
        ->and($row($docs))->toContain('Ready')
        ->and($row($rival))->toBe('');
});
