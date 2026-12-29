<?php

use App\Enums\OrganisationRole;
use App\Models\AiCredential;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\RepositoryVulnerability;
use App\Models\Task;
use App\Models\User;
use App\Services\Security\SecurityUpdates;
use App\Services\Workflows\WorkflowService;
use App\Services\Workflows\WorkflowSettings;
use App\Services\Workflows\WorkflowTemplates;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

const SECURITY_JIRA = 'api.atlassian.com/ex/jira/cloud-1/rest/api/3';

/** @return array{0: User, 1: Organisation, 2: Project, 3: ProjectRepository} */
function securityTeam(OrganisationRole $role = OrganisationRole::Admin, bool $jira = true): array
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    config()->set('services.github', [
        'app_id' => '12345', 'app_slug' => 'pilot', 'client_id' => 'Iv1', 'client_secret' => 'x',
        'private_key' => base64_encode($pem), 'api_url' => 'https://api.github.com', 'web_url' => 'https://github.com',
    ]);

    $user = User::factory()->create(['name' => 'Sam']);
    $organisation = Organisation::factory()->create($jira ? ['jira_cloud_id' => 'cloud-1', 'jira_site_url' => 'https://acme.atlassian.net', 'jira_site_name' => 'Acme'] : []);
    $organisation->members()->attach($user->id, ['role' => $role, 'approves_plans' => true]);
    $organisation->aiCredentials()->create(['provider' => AiCredential::ANTHROPIC, 'api_key' => 'sk-ant-test-key', 'key_hint' => '-key']);
    if ($jira) {
        $organisation->jiraConnections()->create(['user_id' => $user->id, 'access_token' => 'at-live', 'refresh_token' => 'rt-1', 'expires_at' => now()->addHour()]);
    }
    $project = Project::factory()->for($organisation)->create(['name' => 'Shop']);
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);

    return [$user, $organisation, $project, $repository];
}

function securityAlert(int $number, string $ghsa, string $package, string $severity = 'high', ?string $cve = null): array
{
    return [
        'number' => $number, 'state' => 'open', 'html_url' => "https://github.com/acme/shop/security/dependabot/{$number}",
        'dependency' => ['package' => ['ecosystem' => 'composer', 'name' => $package], 'manifest_path' => 'composer.lock'],
        'security_advisory' => ['ghsa_id' => $ghsa, 'cve_id' => $cve, 'summary' => "Access bypass in {$package}", 'severity' => $severity],
        'security_vulnerability' => ['vulnerable_version_range' => '< 11.3.2', 'first_patched_version' => ['identifier' => '11.3.2']],
    ];
}

/** GitHub answers with whatever alerts the test has put in config; Jira hands out SEC-1, SEC-2, … */
function securityFakes(array $alerts, int $status = 200): void
{
    config()->set('testing.alerts', $alerts);
    config()->set('testing.alerts_status', $status);
    config()->set('testing.tickets', 0);

    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test'], 201),
        'api.github.com/repos/*/dependabot/alerts*' => fn () => Http::response(config('testing.alerts_status') === 200 ? config('testing.alerts') : ['message' => 'no'], config('testing.alerts_status')),
        SECURITY_JIRA.'/issue' => function () {
            config()->set('testing.tickets', config('testing.tickets') + 1);

            return Http::response(['key' => 'SEC-'.config('testing.tickets')], 201);
        },
    ]);
}

function securityWorkflow(ProjectRepository $repository, User $user, array $security): void
{
    changeWorkflow($repository, $user, ['security' => $security]);
}

test('a scan records each vulnerability once, however often it is reported, and marks fixed ones resolved', function () {
    [$user, , $project, $repository] = securityTeam();
    securityFakes([securityAlert(1, 'GHSA-aaaa', 'drupal/core', 'critical', 'CVE-2026-1111'), securityAlert(2, 'GHSA-bbbb', 'twig/twig', 'medium')]);

    $this->actingAs($user)->post(route('projects.repositories.security.scan', [$project, $repository]))
        ->assertSessionHas('status', '2 open vulnerabilities in acme/shop, 2 new.');
    $this->post(route('projects.repositories.security.scan', [$project, $repository]))->assertSessionHas('status', '2 open vulnerabilities in acme/shop.');

    expect($repository->vulnerabilities()->count())->toBe(2)
        ->and(AuditEvent::where('action', 'security.repository_scanned')->count())->toBe(2);

    $this->get(route('projects.repositories.health', [$project, $repository]))
        ->assertSee('data-security-updates', false)
        ->assertSee('drupal/core')->assertSee('CVE-2026-1111')->assertSee('Fixed in 11.3.2.')
        ->assertSee('GHSA-bbbb')->assertSee('Start the update');

    // twig is fixed upstream; drupal/core is still reported.
    config()->set('testing.alerts', [securityAlert(1, 'GHSA-aaaa', 'drupal/core', 'critical', 'CVE-2026-1111')]);
    app(SecurityUpdates::class)->scan($repository);

    expect($repository->vulnerabilities()->open()->pluck('package')->all())->toBe(['drupal/core'])
        ->and($repository->vulnerabilities()->where('package', 'twig/twig')->sole()->state)->toBe(RepositoryVulnerability::STATE_RESOLVED);
});

/** GitHub's own paging for alerts: a hundred at a time, with the next page's cursor in the Link header. */
function pagedAlerts(int $total, ?int $failFrom = null): void
{
    $alerts = array_map(fn (int $i) => securityAlert($i, "GHSA-{$i}", "vendor/package-{$i}"), range(1, $total));

    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test'], 201),
        'api.github.com/repos/*/dependabot/alerts*' => function ($request) use ($alerts, $failFrom) {
            $from = (int) base64_decode($request->data()['after'] ?? '');

            if ($failFrom !== null && $from >= $failFrom) {
                return Http::response(['message' => 'no'], 502);
            }

            $next = $from + 100 < count($alerts)
                ? '<https://api.github.com/repositories/1/dependabot/alerts?state=open&per_page=100&after='.rawurlencode(base64_encode((string) ($from + 100))).'>; rel="next", ' : '';

            return Http::response(array_slice($alerts, $from, 100), 200, ['Link' => $next.'<https://api.github.com/repositories/1/dependabot/alerts?before=x>; rel="prev"']);
        },
    ]);
}

test('a scan reads every page of alerts, and opens again the ones an earlier scan never reached', function () {
    [$user, , , $repository] = securityTeam();
    pagedAlerts(230);

    expect(app(SecurityUpdates::class)->scan($repository, $user))->toBe(230)
        ->and($repository->vulnerabilities()->open()->count())->toBe(230);

    // What a scan that stopped at the first hundred left behind.
    $repository->vulnerabilities()->where('advisory_id', 'GHSA-150')->update(['state' => RepositoryVulnerability::STATE_RESOLVED]);

    expect(app(SecurityUpdates::class)->scan($repository))->toBe(0)
        ->and($repository->vulnerabilities()->open()->count())->toBe(230)
        ->and($repository->vulnerabilities()->count())->toBe(230);
});

test('a scan that can\'t read the whole list marks nothing as resolved', function (int $total, ?int $failFrom, string $why) {
    [$user, , , $repository] = securityTeam();
    $known = $repository->vulnerabilities()->create([
        'advisory_id' => 'GHSA-known', 'package' => 'drupal/core', 'url' => 'https://github.com/acme/shop', 'first_seen_at' => now(), 'last_seen_at' => now(),
    ]);
    pagedAlerts($total, $failFrom);

    expect(fn () => app(SecurityUpdates::class)->scan($repository, $user))->toThrow(InvalidArgumentException::class, $why)
        ->and($known->fresh()->state)->toBe(RepositoryVulnerability::STATE_OPEN)
        ->and($repository->vulnerabilities()->count())->toBe(1)
        ->and($repository->fresh()->security_scan_error)->toContain($why)
        ->and($repository->fresh()->security_scanned_at)->toBeNull();
})->with([
    'GitHub fails on the second page' => [230, 100, 'couldn\'t be asked'],
    'more alerts than one scan reads' => [2001, null, 'more open Dependabot alerts than Pilot can read'],
]);

test('a scan that GitHub refuses says what to change and keeps what was known', function () {
    [$user, , $project, $repository] = securityTeam();
    securityFakes([securityAlert(1, 'GHSA-aaaa', 'drupal/core')]);
    app(SecurityUpdates::class)->scan($repository);

    config()->set('testing.alerts_status', 403);
    $this->actingAs($user)->post(route('projects.repositories.security.scan', [$project, $repository]))
        ->assertSessionHas('error', fn (string $error) => str_contains($error, 'Dependabot alerts'));

    expect($repository->vulnerabilities()->open()->count())->toBe(1);
    $this->get(route('projects.repositories.health', [$project, $repository]))->assertSee('data-security-scan-error', false);
});

test('starting the update makes one task for the vulnerability, and a second press opens the same task', function () {
    Bus::fake();
    [$user, , $project, $repository] = securityTeam();
    securityFakes([securityAlert(1, 'GHSA-aaaa', 'drupal/core', 'critical', 'CVE-2026-1111')]);
    app(SecurityUpdates::class)->scan($repository);
    $vulnerability = $repository->vulnerabilities()->sole();

    $this->actingAs($user)->post(route('projects.repositories.security.task', [$project, $repository, $vulnerability]))->assertRedirect();
    $task = Task::sole();

    expect($task->source)->toBe(Task::SOURCE_SECURITY)
        ->and($task->title)->toBe('Update drupal/core (CVE-2026-1111)')
        ->and($task->description)->toContain('first patched version is 11.3.2')->toContain('smallest update')
        ->and($task->project_repository_id)->toBe($repository->id)
        ->and($vulnerability->fresh()->task_id)->toBe($task->id)
        ->and(AuditEvent::where('action', 'security.task_started')->sole()->metadata)->toMatchArray(['advisory' => 'GHSA-aaaa', 'package' => 'drupal/core']);

    $this->post(route('projects.repositories.security.task', [$project, $repository, $vulnerability]))->assertRedirect(route('projects.tasks.show', [$project, $task]));
    app(SecurityUpdates::class)->scan($repository);
    app(SecurityUpdates::class)->start($vulnerability->fresh(), $user);

    expect(Task::count())->toBe(1);
    $this->get(route('projects.tasks.show', [$project, $task]))->assertOk()->assertSee('Update drupal/core');

    // Pilot's own dedupe key ("{repository}:{advisory}:{package}") never reaches a page; people see "Security alert".
    expect($task->ticketRef())->toBe('Security alert');
    foreach ([route('dashboard'), route('tasks.index', ['scope' => 'all']), route('projects.tasks.show', [$project, $task])] as $url) {
        $this->get($url)->assertOk()->assertDontSee($repository->id.':GHSA-aaaa');
    }
});

test('the scheduled scan starts tasks only where the workflow asks, worst first and a few at a time', function () {
    Bus::fake();
    [$user, , , $repository] = securityTeam();
    securityFakes([
        securityAlert(1, 'GHSA-low1', 'a/low', 'low'), securityAlert(2, 'GHSA-crit', 'b/critical', 'critical'),
        securityAlert(3, 'GHSA-high', 'c/high', 'high'), securityAlert(4, 'GHSA-med1', 'd/medium', 'medium'),
    ]);

    // No schedule in the workflow: nothing is read and nothing starts.
    expect(app(SecurityUpdates::class)->runScheduled())->toBe(0)
        ->and($repository->vulnerabilities()->count())->toBe(0);

    securityWorkflow($repository, $user, ['scan' => 'daily']);
    config()->set('pilot.security.tasks_per_scan', 2);

    expect(app(SecurityUpdates::class)->runScheduled())->toBe(2)
        ->and(Task::orderBy('id')->pluck('title')->all())->toBe(['Update b/critical (GHSA-crit)', 'Update c/high (GHSA-high)'])
        ->and(Task::first()->created_by)->toBe($user->id);

    // The next night carries on down the list and never repeats a task.
    expect(app(SecurityUpdates::class)->runScheduled())->toBe(2)
        ->and(app(SecurityUpdates::class)->runScheduled())->toBe(0)
        ->and(Task::count())->toBe(4);

    $this->artisan('pilot:scan-vulnerabilities')->assertSuccessful();
});

test('scheduled scans are opt-in and daily: the template starts with them off, and an old weekly choice scans daily', function () {
    Bus::fake();
    [$user, , , $repository] = securityTeam();
    securityFakes([securityAlert(1, 'GHSA-aaaa', 'drupal/core')]);

    expect(WorkflowTemplates::all()['security']['settings']->securityScan)->toBe('off')
        ->and(array_keys(WorkflowSettings::SECURITY_SCANS))->toBe(['off', 'daily'])
        ->and(WorkflowSettings::fromArray(['security' => ['scan' => 'weekly']])->securityScan)->toBe('daily');

    securityWorkflow($repository, $user, ['scan' => 'off']);
    expect(app(SecurityUpdates::class)->runScheduled())->toBe(0);

    securityWorkflow($repository, $user, ['scan' => 'daily']);
    $this->travelTo(now()->next('Tuesday'));
    expect(app(SecurityUpdates::class)->runScheduled())->toBe(1);
});

test('tickets are created automatically only where the team enabled it, once for each vulnerability', function () {
    Bus::fake();
    [$user, , $project, $repository] = securityTeam();
    securityFakes([securityAlert(1, 'GHSA-aaaa', 'drupal/core', 'critical', 'CVE-2026-1111')]);
    securityWorkflow($repository, $user, ['tickets' => 'create', 'ticket_project' => 'SEC', 'ticket_type' => 'Bug', 'ticket_labels' => 'security, drupal core', 'ticket_priority' => 'High', 'ticket_assignee' => 'acc-42']);
    app(SecurityUpdates::class)->scan($repository);
    $vulnerability = $repository->vulnerabilities()->sole();

    app(SecurityUpdates::class)->start($vulnerability, $user);

    Http::assertSent(function ($request) {
        $fields = $request->data()['fields'] ?? [];

        return str_ends_with($request->url(), '/rest/api/3/issue')
            && $fields['project'] === ['key' => 'SEC'] && $fields['issuetype'] === ['name' => 'Bug']
            && $fields['labels'] === ['security', 'drupal-core'] && $fields['priority'] === ['name' => 'High'] && $fields['assignee'] === ['accountId' => 'acc-42']
            && str_contains($fields['summary'], 'CVE-2026-1111') && str_contains($fields['summary'], 'acme/shop');
    });

    expect($vulnerability->fresh()->ticket_key)->toBe('SEC-1')
        ->and($vulnerability->fresh()->ticket_url)->toBe('https://acme.atlassian.net/browse/SEC-1')
        ->and(AuditEvent::where('action', 'security.ticket_created')->sole()->metadata)->toMatchArray(['key' => 'SEC-1']);

    // Asked again, fixed and reported again: still the one ticket.
    $this->actingAs($user)->post(route('projects.repositories.security.ticket', [$project, $repository, $vulnerability]), ['decision' => 'create'])->assertSessionHas('status', 'Ticket SEC-1 created.');
    config()->set('testing.alerts', []);
    app(SecurityUpdates::class)->scan($repository);
    config()->set('testing.alerts', [securityAlert(9, 'GHSA-aaaa', 'drupal/core', 'critical', 'CVE-2026-1111')]);
    app(SecurityUpdates::class)->scan($repository);

    expect(config('testing.tickets'))->toBe(1)
        ->and($repository->vulnerabilities()->count())->toBe(1)
        ->and($repository->vulnerabilities()->sole()->ticket_key)->toBe('SEC-1');
});

test('by default a ticket is only suggested, and a person creates or declines it', function () {
    Bus::fake();
    [$user, , $project, $repository] = securityTeam();
    securityFakes([securityAlert(1, 'GHSA-aaaa', 'drupal/core'), securityAlert(2, 'GHSA-bbbb', 'twig/twig')]);
    securityWorkflow($repository, $user, ['ticket_project' => 'SEC']);
    app(SecurityUpdates::class)->scan($repository);
    [$core, $twig] = $repository->vulnerabilities()->orderBy('alert_number')->get()->all();

    app(SecurityUpdates::class)->start($core, $user);
    app(SecurityUpdates::class)->start($twig, $user);

    expect(config('testing.tickets'))->toBe(0)
        ->and($core->fresh()->ticket_state)->toBe(RepositoryVulnerability::TICKET_SUGGESTED);

    $this->actingAs($user)->get(route('projects.repositories.health', [$project, $repository]))->assertSee('data-ticket-suggestion', false)->assertSee('Create a ticket for this vulnerability?');

    $this->post(route('projects.repositories.security.ticket', [$project, $repository, $core]), ['decision' => 'create'])->assertSessionHas('status', 'Ticket SEC-1 created.');
    $this->post(route('projects.repositories.security.ticket', [$project, $repository, $twig]), ['decision' => 'decline'])->assertSessionHas('status');

    expect($core->fresh()->ticket_key)->toBe('SEC-1')
        ->and($twig->fresh()->ticket_state)->toBe(RepositoryVulnerability::TICKET_DECLINED)
        ->and($twig->fresh()->ticket_key)->toBeNull()
        ->and(AuditEvent::where('action', 'security.ticket_declined')->exists())->toBeTrue();
});

test('the security workflow runs with no ticket provider and with tickets turned off', function (array $security, bool $jira) {
    Bus::fake();
    [$user, , $project, $repository] = securityTeam(jira: $jira);
    securityFakes([securityAlert(1, 'GHSA-aaaa', 'drupal/core')]);
    securityWorkflow($repository, $user, $security);
    app(SecurityUpdates::class)->scan($repository);
    $vulnerability = $repository->vulnerabilities()->sole();

    $task = app(SecurityUpdates::class)->start($vulnerability, $user);

    expect($task->exists)->toBeTrue()
        ->and(config('testing.tickets'))->toBe(0)
        ->and($vulnerability->fresh()->ticket_key)->toBeNull();

    $this->actingAs($user)->get(route('projects.repositories.health', [$project, $repository]))->assertOk()->assertDontSee('data-vulnerability-ticket', false);
})->with([
    'no destination named' => [['tickets' => 'suggest'], true],
    'tickets off' => [['tickets' => 'none', 'ticket_project' => 'SEC'], true],
    'automatic, but Jira not connected' => [['tickets' => 'create', 'ticket_project' => 'SEC'], false],
]);

test('a workflow that creates tickets automatically must name where they go', function () {
    [$user, $organisation] = securityTeam();
    $workflow = app(WorkflowService::class)->defaultFor($organisation);
    $form = ['name' => 'Standard', 'answer_reviews' => '1', 'fix_failed_checks' => '1', 'resolve_conflicts' => '1', 'uat' => '1', 'uat_before_merge' => '1', 'build' => '1'];

    $this->actingAs($user)->put(route('settings.workflows.update', $workflow), [...$form, 'security_tickets' => 'create', 'action' => 'publish'])
        ->assertSessionHas('error', fn (string $error) => str_contains($error, 'Choose the Jira project'));
    $this->put(route('settings.workflows.update', $workflow), [...$form, 'security_tickets' => 'create', 'security_ticket_project' => 'not a key', 'action' => 'publish'])
        ->assertSessionHas('error', fn (string $error) => str_contains($error, 'project key'));
    expect($workflow->versions()->count())->toBe(1);

    $this->put(route('settings.workflows.update', $workflow), [...$form, 'security_tickets' => 'create', 'security_ticket_project' => 'sec', 'action' => 'publish'])->assertSessionHas('status');
    expect($workflow->latestVersion()->first()->settings()->securityTicketProject)->toBe('SEC');
});

test('viewers and reviewers can\'t scan, start an update or make a ticket', function (OrganisationRole $role) {
    [$user, , $project, $repository] = securityTeam($role);
    securityFakes([securityAlert(1, 'GHSA-aaaa', 'drupal/core')]);
    app(SecurityUpdates::class)->scan($repository);
    $vulnerability = $repository->vulnerabilities()->sole();

    $this->actingAs($user)->post(route('projects.repositories.security.scan', [$project, $repository]))->assertForbidden();
    $this->post(route('projects.repositories.security.task', [$project, $repository, $vulnerability]))->assertForbidden();
    $this->post(route('projects.repositories.security.ticket', [$project, $repository, $vulnerability]))->assertForbidden();
    $this->get(route('projects.repositories.health', [$project, $repository]))->assertOk()->assertDontSee('Start the update');

    expect(Task::count())->toBe(0);
})->with([OrganisationRole::Reviewer, OrganisationRole::Viewer]);

test('another team can\'t read, scan or act on a repository\'s vulnerabilities', function () {
    [, , $project, $repository] = securityTeam();
    securityFakes([securityAlert(1, 'GHSA-aaaa', 'drupal/core')]);
    app(SecurityUpdates::class)->scan($repository);
    $vulnerability = $repository->vulnerabilities()->sole();
    [$outsider, , $theirProject, $theirRepository] = securityTeam(OrganisationRole::Owner);

    $this->actingAs($outsider)->get(route('projects.repositories.health', [$project, $repository]))->assertNotFound();
    $this->post(route('projects.repositories.security.scan', [$project, $repository]))->assertNotFound();
    $this->post(route('projects.repositories.security.task', [$project, $repository, $vulnerability]))->assertNotFound();
    // Their own project and repository in the address don't reach another team's finding.
    $this->post(route('projects.repositories.security.task', [$theirProject, $theirRepository, $vulnerability]))->assertNotFound();
    $this->post(route('projects.repositories.security.ticket', [$theirProject, $theirRepository, $vulnerability]), ['decision' => 'create'])->assertNotFound();
    $this->get(route('projects.repositories.health', [$theirProject, $theirRepository]))->assertOk()->assertDontSee('drupal/core');

    expect(Task::count())->toBe(0)
        ->and($vulnerability->fresh()->ticket_key)->toBeNull();
});
