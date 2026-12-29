<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\SiteFinding;
use App\Models\Task;
use App\Models\User;
use App\Services\Hosting\SiteSignals;
use App\Services\Hosting\SiteWatch\SiteWatcher;
use App\Services\Hosting\SiteWatch\SiteWatchRules;
use App\Services\Hosting\Upsun\UpsunProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

const WATCH_PROJECT = 'wat123ch456site';

beforeEach(function () {
    Carbon::setTestNow('2026-12-14 12:00:00');
    $GLOBALS['watchedSite'] = null;
});

/** @return array{User, Organisation, Project, ProjectRepository} */
function watchTeam(OrganisationRole $role = OrganisationRole::Admin, bool $watching = true): array
{
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role]);
    $organisation->hostingConnections()->create([
        'provider' => 'upsun', 'credential' => 'watch-token-123456', 'credential_hint' => '3456', 'verified_at' => now(),
    ]);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create([
        'hosting_provider' => 'upsun', 'hosting_site_id' => WATCH_PROJECT, 'hosting_site_name' => 'Atelier', 'watch_site' => $watching,
    ]);

    return [$user, $organisation, $project, $repository];
}

/**
 * Fakes Upsun with the production environment's numbers. Requests for the last hour get $recent,
 * requests for the day before it get $baseline.
 *
 * @param  array{requests?: int, errors?: int, ms?: float, logs?: array<string, int>}  $recent
 * @param  array{requests?: int, errors?: int, ms?: float, logs?: array<string, int>}  $baseline
 * @param  array{memory?: float, cpu?: float, disk?: float, disk_low?: float}  $resources  shares of the limit
 */
function fakeWatchedSite(array $recent = [], array $baseline = [], array $resources = [], array $environments = [], int $observabilityStatus = 200): void
{
    $environments = $environments ?: [
        ['id' => 'main', 'name' => 'main', 'type' => 'production', 'status' => 'active'],
        ['id' => 'pr-4', 'name' => 'pr-4', 'type' => 'development', 'status' => 'active'],
    ];
    // Http::fake stubs stack and the first match wins, so later calls in a test only change what the one stub answers.
    $faked = $GLOBALS['watchedSite'] !== null;
    $GLOBALS['watchedSite'] = compact('recent', 'baseline', 'resources', 'environments', 'observabilityStatus');

    if ($faked) {
        return;
    }

    Http::preventStrayRequests();
    Http::fake(function (Request $request) {
        ['recent' => $recent, 'baseline' => $baseline, 'resources' => $resources, 'environments' => $environments, 'observabilityStatus' => $observabilityStatus] = $GLOBALS['watchedSite'];
        $hourAgo = now()->subHour()->getTimestamp();
        $url = $request->url();
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $window = (int) ($query['from'] ?? 0) >= $hourAgo ? $recent : $baseline;

        if ($url === UpsunProvider::AUTH_URL) {
            return Http::response(['access_token' => 'short-lived', 'expires_in' => 900]);
        }

        if ($url === UpsunProvider::API_URL.'/projects/'.WATCH_PROJECT.'/environments') {
            return Http::response($environments);
        }

        if (str_contains($url, '/observability/') && $observabilityStatus !== 200) {
            return Http::response(['title' => 'Server error'], $observabilityStatus);
        }

        if (str_contains($url, '/environments/main/observability/http/breakdown/urls?')) {
            $requests = $window['requests'] ?? 1000;

            return Http::response([
                'breakdown' => ['kind' => 'url', 'total' => $requests, 'data' => [
                    ['url' => '/search?q=someone@example.com', 'method' => 'GET', 'average' => $window['ms'] ?? 200, 'p_50' => 150, 'p_96' => ($window['ms'] ?? 200) * 3, 'count' => intdiv($requests, 2), 'top_hit' => true],
                    ['url' => '/node/1', 'method' => 'GET', 'average' => $window['ms'] ?? 200, 'p_50' => 150, 'p_96' => $window['ms'] ?? 200, 'count' => intdiv($requests, 2), 'top_hit' => true],
                ]],
                'top_hits_timeline' => ['data' => [
                    ['timestamp' => $hourAgo, '_total_count' => $requests, 'codes' => ['2XX' => $requests - ($window['errors'] ?? 0), '5XX' => $window['errors'] ?? 0]],
                ]],
            ]);
        }

        if (str_contains($url, '/environments/main/observability/logs/overview?')) {
            return Http::response(['data' => [[
                'timestamp' => $hourAgo,
                'values' => collect($window['logs'] ?? ['INFO' => 500])->map(fn ($count, $severity) => ['severity' => $severity, 'count' => $count])->values()->all(),
            ]]]);
        }

        if (str_contains($url, '/environments/main/observability/resources/summary?')) {
            $gb = 1024 ** 3;

            return Http::response(['data' => ['services' => ['app' => ['app.0' => [
                'cpu_used' => ['p95' => ($resources['cpu'] ?? 0.2) * 2],
                'cpu_limit' => ['max' => 2],
                'memory_used' => ['p95' => ($resources['memory'] ?? 0.4) * $gb],
                'memory_limit' => ['max' => $gb],
                'mountpoints' => ['/web/sites/default/files' => [
                    'disk_used' => ['min' => ($resources['disk_low'] ?? $resources['disk'] ?? 0.3) * 10 * $gb, 'max' => ($resources['disk'] ?? 0.3) * 10 * $gb],
                    'disk_limit' => ['max' => 10 * $gb],
                ]],
            ]]]]]);
        }

        return Http::response(['message' => 'Not found'], 404);
    });
}

function signals(array $overrides = []): SiteSignals
{
    return new SiteSignals(...array_merge([
        'environment' => 'main',
        'recentRequests' => 1000, 'recentServerErrors' => 0, 'recentResponseMs' => 200.0,
        'baselineRequests' => 24000, 'baselineServerErrors' => 0, 'baselineResponseMs' => 200.0,
        'recentLogs' => ['info' => 100], 'baselineLogs' => ['info' => 2400],
        'instances' => [], 'disks' => [], 'slowestPages' => [],
    ], $overrides));
}

function ruleKeys(SiteSignals $signals, string $level = 'error', string $sensitivity = 'normal'): array
{
    return array_map(fn ($result) => $result->rule, app(SiteWatchRules::class)->evaluate($signals, $level, $sensitivity));
}

test('a healthy site matches no rules', function () {
    expect(ruleKeys(signals()))->toBe([]);
});

test('memory near its limit is raised, and sensitivity moves the line', function () {
    $site = signals(['instances' => [['service' => 'app', 'instance' => 'app.0', 'cpu_p95' => 0.2, 'cpu_limit' => 2.0, 'memory_p95' => 0.88 * 1024 ** 3, 'memory_limit' => 1024.0 ** 3]]]);

    expect(ruleKeys($site, sensitivity: 'normal'))->toBe(['memory:app'])
        ->and(ruleKeys($site, sensitivity: 'low'))->toBe([])
        ->and(ruleKeys($site, sensitivity: 'high'))->toBe(['memory:app']);
});

test('a disk that will fill within two weeks is raised before it is nearly full', function () {
    $gb = 1024.0 ** 3;
    $growing = signals(['disks' => [['service' => 'app', 'instance' => 'app.0', 'mount' => '/files', 'used' => 5 * $gb, 'lowest_in_day' => 4.5 * $gb, 'limit' => 10 * $gb]]]);
    $steady = signals(['disks' => [['service' => 'app', 'instance' => 'app.0', 'mount' => '/files', 'used' => 5 * $gb, 'lowest_in_day' => 5 * $gb, 'limit' => 10 * $gb]]]);

    $result = app(SiteWatchRules::class)->evaluate($growing, 'error', 'normal')[0];

    expect($result->rule)->toBe('disk:app:/files')
        ->and($result->summary)->toContain('fills in about 10 days')
        ->and(ruleKeys($steady))->toBe([]);
});

test('server errors are raised against the site\'s usual rate, not on a quiet site', function () {
    expect(ruleKeys(signals(['recentServerErrors' => 40])))->toBe(['server_errors'])
        // Already failing this often all day: no new alarm.
        ->and(ruleKeys(signals(['recentServerErrors' => 40, 'baselineServerErrors' => 960])))->toBe([])
        // Too few requests to judge.
        ->and(ruleKeys(signals(['recentRequests' => 30, 'recentServerErrors' => 25])))->toBe([]);
});

test('log entries count from the chosen level up', function () {
    $site = signals(['recentLogs' => ['warning' => 80, 'error' => 5], 'baselineLogs' => ['warning' => 48, 'error' => 24]]);

    expect(ruleKeys($site, level: 'warning'))->toBe(['log_errors'])
        ->and(ruleKeys($site, level: 'error'))->toBe([])
        ->and(ruleKeys(signals(['recentLogs' => ['critical' => 30]]), level: 'critical'))->toBe(['log_errors']);
});

test('slow pages are raised only when slower than usual and over the floor', function () {
    expect(ruleKeys(signals(['recentResponseMs' => 1500.0, 'baselineResponseMs' => 500.0])))->toBe(['slow_responses'])
        ->and(ruleKeys(signals(['recentResponseMs' => 1500.0, 'baselineResponseMs' => 1200.0])))->toBe([])
        ->and(ruleKeys(signals(['recentResponseMs' => 800.0, 'baselineResponseMs' => 200.0])))->toBe([]);
});

test('a check reads Upsun\'s production numbers with GET requests only and opens findings', function () {
    [, $organisation, , $repository] = watchTeam();
    fakeWatchedSite(recent: ['ms' => 1500, 'logs' => ['ERROR' => 60]], baseline: ['ms' => 400, 'logs' => ['ERROR' => 48]], resources: ['memory' => 0.9]);

    $opened = app(SiteWatcher::class)->check($repository);

    expect($opened->pluck('rule')->sort()->values()->all())->toBe(['log_errors', 'memory:app', 'slow_responses']);

    $finding = SiteFinding::where('rule', 'slow_responses')->sole();
    expect($finding->organisation_id)->toBe($organisation->id)
        ->and($finding->environment)->toBe('main')
        ->and($finding->evidence['slowest_pages'][0]['path'])->toBe('/search')
        ->and(json_encode($finding->evidence))->not->toContain('example.com')
        ->and($repository->fresh()->watch_checked_at)->not->toBeNull();

    Http::assertNotSent(fn (Request $request) => $request->url() !== UpsunProvider::AUTH_URL && $request->method() !== 'GET');
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/environments/pr-4/'));
    Http::assertSent(fn (Request $request) => str_contains(urldecode($request->url()), 'types[]=cpu&types[]=memory'));
});

test('a problem that continues stays one finding, and closes after a quiet day', function () {
    [, , , $repository] = watchTeam();
    $watcher = app(SiteWatcher::class);

    fakeWatchedSite(resources: ['memory' => 0.9]);
    $watcher->check($repository);
    Carbon::setTestNow(now()->addMinutes(15));
    $watcher->check($repository);

    expect(SiteFinding::count())->toBe(1)
        ->and(SiteFinding::sole()->last_seen_at->equalTo(now()))->toBeTrue();

    fakeWatchedSite();
    Carbon::setTestNow(now()->addHours(23));
    $watcher->check($repository);
    expect(SiteFinding::sole()->status)->toBe(SiteFinding::STATUS_OPEN);

    Carbon::setTestNow(now()->addHours(2));
    $watcher->check($repository);
    expect(SiteFinding::sole()->status)->toBe(SiteFinding::STATUS_RESOLVED);
});

test('Upsun errors are shown on the repository and open nothing', function () {
    [, , , $repository] = watchTeam();
    fakeWatchedSite(observabilityStatus: 500);

    app(SiteWatcher::class)->check($repository);

    expect(SiteFinding::count())->toBe(0)
        ->and($repository->fresh()->watch_error)->toContain('Upsun returned an error (500)');
});

test('a site with no production environment says so', function () {
    [, , , $repository] = watchTeam();
    fakeWatchedSite(environments: [['id' => 'staging', 'name' => 'staging', 'type' => 'staging', 'status' => 'active']]);

    app(SiteWatcher::class)->check($repository);

    expect($repository->fresh()->watch_error)->toBe('No active production environment was found on Upsun.');
});

test('the scheduled run checks only watched repositories linked to a site', function () {
    [, , $project, $watched] = watchTeam();
    ProjectRepository::factory()->for($project)->create(['hosting_provider' => 'upsun', 'hosting_site_id' => WATCH_PROJECT, 'watch_site' => false]);
    ProjectRepository::factory()->for($project)->create(['watch_site' => true]);
    fakeWatchedSite(resources: ['memory' => 0.9]);

    $this->artisan('pilot:watch-sites')->expectsOutput('1 sites queued for a check.')->assertSuccessful();

    expect(SiteFinding::pluck('project_repository_id')->all())->toBe([$watched->id]);
});

test('an admin turns site watching on with a level and sensitivity, and it is audited', function () {
    [$user, , $project, $repository] = watchTeam(watching: false);

    $this->actingAs($user)->get(route('projects.settings', $project))
        ->assertOk()->assertSee('Watch the live site')->assertSee('Errors and above');

    $this->put(route('projects.repositories.watch', [$project, $repository]), ['watch_site' => '1', 'watch_log_level' => 'warning', 'watch_sensitivity' => 'high'])
        ->assertRedirect(route('projects.settings', $project).'#site-watch');

    $repository->refresh();
    expect($repository->watch_site)->toBeTrue()
        ->and($repository->watch_log_level)->toBe('warning')
        ->and($repository->watch_sensitivity)->toBe('high')
        ->and(AuditEvent::where('action', 'repository.site_watch_updated')->sole()->metadata)->toMatchArray(['watch_site' => true, 'watch_log_level' => 'warning']);
});

test('site watching needs a linked hosting project and valid settings', function () {
    [$user, , $project, $repository] = watchTeam(watching: false);
    $repository->update(['hosting_provider' => null, 'hosting_site_id' => null]);

    $this->actingAs($user)->get(route('projects.settings', $project))->assertSee('Link this repository to an Upsun project above first.');

    $this->put(route('projects.repositories.watch', [$project, $repository]), ['watch_site' => '1', 'watch_log_level' => 'error', 'watch_sensitivity' => 'normal'])
        ->assertSessionHasErrors('watch_site');
    $this->put(route('projects.repositories.watch', [$project, $repository]), ['watch_site' => '0', 'watch_log_level' => 'debug', 'watch_sensitivity' => 'extreme'])
        ->assertSessionHasErrors(['watch_log_level', 'watch_sensitivity']);

    expect($repository->fresh()->watch_site)->toBeFalse();
});

test('only owners and admins change site watching', function (OrganisationRole $role) {
    [$user, , $project, $repository] = watchTeam($role, watching: false);

    $this->actingAs($user)->put(route('projects.repositories.watch', [$project, $repository]), ['watch_site' => '1', 'watch_log_level' => 'error', 'watch_sensitivity' => 'normal'])
        ->assertForbidden();

    expect($repository->fresh()->watch_site)->toBeFalse();
})->with([OrganisationRole::Developer, OrganisationRole::Viewer]);

test('open findings show on the project page with a check now button', function () {
    [$user, , $project, $repository] = watchTeam(OrganisationRole::Developer);
    SiteFinding::factory()->for($repository, 'repository')->create(['title' => 'Memory is nearly full on app']);
    SiteFinding::factory()->for($repository, 'repository')->create(['title' => 'An old problem', 'status' => SiteFinding::STATUS_RESOLVED]);
    fakeWatchedSite();

    $this->actingAs($user)->get(route('projects.repositories.health', [$project, $repository]))
        ->assertOk()->assertSee('Live site')->assertSee('Atelier · ')->assertSee('Memory is nearly full on app')->assertDontSee('An old problem');

    $this->post(route('projects.repositories.watch.check', [$project, $repository]))->assertSessionHas('status', 'Checked the live site: nothing new.');
});

test('starting a task from a finding writes the evidence into the task once', function () {
    [$user, , $project, $repository] = watchTeam(OrganisationRole::Developer);
    $finding = SiteFinding::factory()->for($repository, 'repository')->create([
        'rule' => 'slow_responses', 'title' => 'Pages are getting slower', 'summary' => 'Pages took 1,500 ms on average in the last hour.',
        'evidence' => ['slowest_pages' => [['method' => 'GET', 'path' => '/search', 'p96_ms' => 4500, 'count' => 500]]],
    ]);

    $response = $this->actingAs($user)->post(route('projects.findings.task', [$project, $finding]));

    $task = Task::sole();
    $response->assertRedirect(route('projects.tasks.show', [$project, $task]));
    expect($task->title)->toBe('Pages are getting slower')
        ->and($task->project_repository_id)->toBe($repository->id)
        ->and($task->description)->toContain('Pages took 1,500 ms')->toContain('GET /search: 4,500 ms')
        ->and($finding->fresh()->task_id)->toBe($task->id);

    $this->post(route('projects.findings.task', [$project, $finding]))->assertRedirect(route('projects.tasks.show', [$project, $task]));
    expect(Task::count())->toBe(1);
});

test('a dismissed finding stays dismissed while the problem continues', function () {
    [$user, , $project, $repository] = watchTeam();
    fakeWatchedSite(resources: ['memory' => 0.9]);
    app(SiteWatcher::class)->check($repository);

    $this->actingAs($user)->post(route('projects.findings.dismiss', [$project, SiteFinding::sole()]))->assertSessionHas('status');
    expect(SiteFinding::sole()->status)->toBe(SiteFinding::STATUS_DISMISSED)
        ->and(AuditEvent::where('action', 'site_finding.dismissed')->exists())->toBeTrue();

    Carbon::setTestNow(now()->addHour());
    app(SiteWatcher::class)->check($repository);
    expect(SiteFinding::count())->toBe(1);

    fakeWatchedSite();
    Carbon::setTestNow(now()->addHours(25));
    app(SiteWatcher::class)->check($repository);
    fakeWatchedSite(resources: ['memory' => 0.9]);
    app(SiteWatcher::class)->check($repository);
    expect(SiteFinding::open()->count())->toBe(1);
});

test('viewers can see findings but not act on them', function () {
    [$user, , $project, $repository] = watchTeam(OrganisationRole::Viewer);
    $finding = SiteFinding::factory()->for($repository, 'repository')->create();

    $this->actingAs($user)->get(route('projects.repositories.health', [$project, $repository]))->assertSee($finding->title)->assertDontSee('Start a task');
    $this->post(route('projects.findings.task', [$project, $finding]))->assertForbidden();
    $this->post(route('projects.findings.dismiss', [$project, $finding]))->assertForbidden();
});

test('another team can\'t see or act on a team\'s findings', function () {
    [, , , $repository] = watchTeam();
    $finding = SiteFinding::factory()->for($repository, 'repository')->create(['title' => 'Secret team problem']);
    [$outsider, , $ownProject] = watchTeam(OrganisationRole::Owner);

    // Through the other team's own project URL, and through their project with this finding's id.
    $this->actingAs($outsider)->post(route('projects.findings.task', [$repository->project, $finding]))->assertNotFound();
    $this->post(route('projects.findings.task', [$ownProject, $finding]))->assertNotFound();
    $this->post(route('projects.findings.dismiss', [$ownProject, $finding]))->assertNotFound();
    $this->get(route('tasks.index', ['scope' => 'all']))->assertDontSee('Secret team problem');

    expect($finding->fresh()->status)->toBe(SiteFinding::STATUS_OPEN)
        ->and(Task::count())->toBe(0);
});
