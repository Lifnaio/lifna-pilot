<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\LogConnection;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Services\Logs\LogRedactor;
use App\Services\Logs\LogSearch;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

const LOGZIO_TOKEN = 'logzio-api-token-abcdefghij-4321';
const LOGZIO_SEARCH = 'https://api-eu.logz.io/v1/search';

function logsTeam(OrganisationRole $role = OrganisationRole::Admin): array
{
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role]);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/auctioneer']);

    return [$user, $organisation, $project, $repository];
}

function connectLogzio(Organisation $organisation, string $region = 'eu'): LogConnection
{
    return $organisation->logConnections()->create([
        'provider' => 'logzio', 'region' => $region, 'credential' => LOGZIO_TOKEN, 'credential_hint' => '4321', 'verified_at' => now(),
    ]);
}

function turnOnLogs(ProjectRepository $repository, string $scope = 'type:drupal AND env:production'): void
{
    $repository->update(['log_provider' => 'logzio', 'log_scope' => $scope, 'log_errors' => LogSearch::DEFAULT_ERRORS]);
}

/** @param  list<array<string, mixed>>  $sources */
function fakeLogzio(array $sources = [], int $status = 200): void
{
    Http::preventStrayRequests();
    Http::fake([
        LOGZIO_SEARCH => Http::response($status === 200 ? ['hits' => ['total' => count($sources), 'hits' => array_map(fn ($s) => ['_source' => $s], $sources)]] : ['message' => 'nope'], $status),
    ]);
}

function logTask(Project $project, ProjectRepository $repository): Task
{
    return Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'live_site' => true]);
}

test('an admin saves a verified Logz.io token for a region, stored encrypted and never shown again', function () {
    [$user, $organisation] = logsTeam();
    fakeLogzio();

    $this->actingAs($user)->put(route('settings.logs.update', 'logzio'), ['region' => 'eu', 'credential' => LOGZIO_TOKEN])
        ->assertRedirect(route('settings.logs'));

    $connection = LogConnection::sole();
    expect($connection->organisation_id)->toBe($organisation->id)
        ->and($connection->region)->toBe('eu')
        ->and($connection->credential)->toBe(LOGZIO_TOKEN)
        ->and(DB::table('log_connections')->value('credential'))->not->toContain('logzio-api-token')
        ->and($connection->toArray())->not->toHaveKey('credential');

    // Only the region's pinned search address is called, with the token in Logz.io's header.
    Http::assertSent(fn (Request $r) => $r->url() === LOGZIO_SEARCH && $r->method() === 'POST' && $r->header('X-API-TOKEN')[0] === LOGZIO_TOKEN);

    $event = AuditEvent::where('action', 'logs.connection.saved')->sole();
    expect($event->metadata['credential_hint'])->toBe('4321')
        ->and(json_encode($event->metadata))->not->toContain('abcdefghij');

    $this->actingAs($user)->get(route('settings.logs'))->assertOk()
        ->assertSee('token ending')->assertSee('4321')->assertDontSee(LOGZIO_TOKEN);
});

test('the Logs page shows which of the team\'s repositories have log search on', function () {
    [$user, $organisation, $project, $repository] = logsTeam();
    connectLogzio($organisation);
    turnOnLogs($repository);
    $off = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/brochure']);
    [, , , $theirs] = logsTeam();
    $theirs->update(['full_name' => 'rival/secret-site']);

    $this->actingAs($user)->get(route('settings.logs'))->assertOk()
        ->assertSeeInOrder(['acme/auctioneer', 'Log search on', 'acme/brochure', 'Off', 'Turn on'])
        ->assertSee(route('projects.repositories.settings', [$project, $off]))
        ->assertDontSee('rival/secret-site');
});

test('a rejected token or unknown region is not saved', function () {
    [$user] = logsTeam();
    fakeLogzio(status: 401);

    $this->actingAs($user)->from(route('settings.logs'))->put(route('settings.logs.update', 'logzio'), ['region' => 'eu', 'credential' => LOGZIO_TOKEN])
        ->assertSessionHasErrors('credential');
    $this->actingAs($user)->from(route('settings.logs'))->put(route('settings.logs.update', 'logzio'), ['region' => 'evil.example', 'credential' => LOGZIO_TOKEN])
        ->assertSessionHasErrors('region');

    expect(LogConnection::count())->toBe(0);
    Http::assertSentCount(1);
});

test('only owners and admins manage the Logz.io token', function (OrganisationRole $role) {
    [$user] = logsTeam($role);
    fakeLogzio();

    $this->actingAs($user)->get(route('settings.logs'))->assertForbidden();
    $this->actingAs($user)->put(route('settings.logs.update', 'logzio'), ['region' => 'eu', 'credential' => LOGZIO_TOKEN])->assertForbidden();

    expect(LogConnection::count())->toBe(0);
})->with([OrganisationRole::Developer, OrganisationRole::Viewer]);

test('removing the token turns log search off on the team\'s repositories only', function () {
    [$user, $organisation, , $repository] = logsTeam();
    connectLogzio($organisation);
    turnOnLogs($repository);
    [, $other, , $otherRepository] = logsTeam();
    connectLogzio($other);
    turnOnLogs($otherRepository);

    $this->actingAs($user)->delete(route('settings.logs.destroy', 'logzio'))->assertRedirect(route('settings.logs'));

    expect($organisation->logConnections()->count())->toBe(0)
        ->and($repository->fresh()->log_provider)->toBeNull()
        ->and($other->logConnections()->count())->toBe(1)
        ->and($otherRepository->fresh()->log_provider)->toBe('logzio')
        ->and(AuditEvent::where('action', 'logs.connection.removed')->sole()->organisation_id)->toBe($organisation->id);
});

test('an admin turns log search on for a repository after Logz.io accepts the filters', function () {
    [$user, $organisation, $project, $repository] = logsTeam();
    connectLogzio($organisation);
    fakeLogzio();

    $this->actingAs($user)->put(route('projects.repositories.logs', [$project, $repository]), [
        'provider' => 'logzio', 'enabled' => '1', 'log_scope' => 'type:drupal AND env:production', 'log_errors' => '',
    ])->assertRedirect(route('projects.settings', $project).'#logs');

    expect($repository->fresh())
        ->log_provider->toBe('logzio')
        ->log_scope->toBe('type:drupal AND env:production')
        ->log_errors->toBe(LogSearch::DEFAULT_ERRORS);

    $event = AuditEvent::where('action', 'repository.log_search_updated')->sole();
    expect($event->metadata['enabled'])->toBeTrue()->and($event->metadata['scope'])->toBe('type:drupal AND env:production');

    $this->actingAs($user)->put(route('projects.repositories.logs', [$project, $repository]), ['provider' => 'logzio', 'enabled' => '0']);
    expect($repository->fresh()->log_provider)->toBeNull();
});

test('the repository only holds the filters: saving them leaves log search off on tasks, and removing them clears them', function () {
    [$user, $organisation, $project, $repository] = logsTeam();
    connectLogzio($organisation);
    turnOnLogs($repository, 'type:whisky AND env:live');
    $repository->update(['log_errors' => 'severity:fatal']);

    $this->actingAs($user)->get(route('projects.settings', $project))
        ->assertOk()
        ->assertSee('value="type:whisky AND env:live"', false)
        ->assertSee('Set up')
        ->assertSee('Save filters')
        ->assertSee('Remove filters')
        ->assertSee('Log search is off on every task until someone turns on live server logs')
        ->assertDontSee('Turn on log search')
        ->assertDontSee('Turn off log search');

    // A task follows the default workflow, which leaves log search off until someone turns it on there.
    $task = Task::factory()->for($project)->create(['project_repository_id' => $repository->id]);
    expect(app(LogSearch::class)->start($task))->toBeNull();
    $task->update(['live_site' => true]);
    expect(app(LogSearch::class)->start($task->fresh()))->not->toBeNull();

    $this->put(route('projects.repositories.logs', [$project, $repository]), ['provider' => 'logzio', 'enabled' => '0'])
        ->assertSessionHas('status', 'Logz.io filters removed.');

    expect($repository->fresh())
        ->log_provider->toBeNull()
        ->log_scope->toBeNull()
        ->log_errors->toBeNull();
});

test('filters Logz.io can\'t run are refused', function () {
    [$user, $organisation, $project, $repository] = logsTeam();
    connectLogzio($organisation);
    fakeLogzio(status: 400);

    $this->actingAs($user)->from(route('projects.repositories.settings', [$project, $repository]))
        ->put(route('projects.repositories.logs', [$project, $repository]), ['provider' => 'logzio', 'enabled' => '1', 'log_scope' => 'type:(drupal'])
        ->assertSessionHasErrors('log_scope');

    expect($repository->fresh()->log_provider)->toBeNull();
});

/**
 * Answers like Logz.io's Search API: a query_string without allow_leading_wildcard set to false is refused,
 * and the type field tells sites apart. $errorsMatch decides whether the error filter finds anything.
 */
function fakeLogzioSearch(bool $errorsMatch = true, ?string $refuseErrors = null): void
{
    Http::preventStrayRequests();
    Http::fake([LOGZIO_SEARCH => function (Request $request) use ($errorsMatch, $refuseErrors) {
        $filters = $request['query']['bool']['filter'] ?? [];
        $strings = collect($filters)->pluck('query_string')->filter();

        if ($strings->contains(fn ($q) => ($q['allow_leading_wildcard'] ?? null) !== false)) {
            return Http::response(['message' => 'allow_leading_wildcard must be false'], 400);
        }

        // Drupal's severity is a number field: matching words against it fails unless the search is lenient.
        if ($strings->contains(fn ($q) => str_contains($q['query'], 'severity:') && ($q['lenient'] ?? false) !== true)) {
            return Http::response(['error' => 'Bad Request'], 400);
        }

        if ($refuseErrors !== null && $strings->count() > 1) {
            return Http::response(['message' => $refuseErrors], 400);
        }

        $site = $strings->first()['query'] === 'type:drupal-RMW';
        $hit = ['_source' => ['@timestamp' => '2026-12-16T10:00:00Z', 'message' => 'Klaviyo request failed']];

        return Http::response(['hits' => ['hits' => $site && ($strings->count() === 1 || $errorsMatch) ? [$hit] : []]]);
    }]);
}

test('a site picked by its Logz.io type turns on with the default error filter, even where severity is a number', function () {
    [$user, $organisation, $project, $repository] = logsTeam();
    connectLogzio($organisation);
    fakeLogzioSearch();

    $this->actingAs($user)->put(route('projects.repositories.logs', [$project, $repository]), ['provider' => 'logzio', 'enabled' => '1', 'log_scope' => 'type:drupal-RMW', 'log_errors' => ''])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'Filters saved. Turn on live server logs in a task when the agent should search them.');

    expect($repository->fresh()->log_scope)->toBe('type:drupal-RMW');
    // The site filter is tried alone, then with the error filter, over Logz.io's two-day window.
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $r) => count($r['query']['bool']['filter']) === 2 && $r['query']['bool']['filter'][1]['range']['@timestamp']['gte'] === 'now-48h');
});

test('a refused filter names the field and says what Logz.io said', function () {
    [$user, $organisation, $project, $repository] = logsTeam();
    connectLogzio($organisation);
    fakeLogzioSearch(refuseErrors: "Failed to parse query [level:(error]\n");

    $this->actingAs($user)->from(route('projects.settings', $project))
        ->put(route('projects.repositories.logs', [$project, $repository]), ['provider' => 'logzio', 'enabled' => '1', 'log_scope' => 'type:drupal-RMW', 'log_errors' => 'level:(error'])
        ->assertSessionHasErrors(['log_errors' => 'Logz.io could not run "What counts as an error". It said: Failed to parse query [level:(error] Check the brackets and quotes, and that each field name is one your logs use.'])
        ->assertSessionDoesntHaveErrors('log_scope');

    expect($repository->fresh()->log_provider)->toBeNull();
});

test('filters that work but match nothing recently are saved with a warning', function (string $scope, bool $errorsMatch, string $warning) {
    [$user, $organisation, $project, $repository] = logsTeam();
    connectLogzio($organisation);
    fakeLogzioSearch(errorsMatch: $errorsMatch);

    $this->actingAs($user)->put(route('projects.repositories.logs', [$project, $repository]), ['provider' => 'logzio', 'enabled' => '1', 'log_scope' => $scope])
        ->assertSessionHasNoErrors();

    expect(session('status'))->toContain($warning)
        ->and($repository->fresh()->log_provider)->toBe('logzio');
})->with([
    'no logs for the site' => ['type:drupal-nope', true, 'No logs in the last 48 hours match "Which logs belong to this site"'],
    'no errors among them' => ['type:drupal-RMW', false, 'none in the last 48 hours match "What counts as an error"'],
]);

test('developers can\'t turn log search on, and nobody can without the team\'s token', function () {
    [$developer, $organisation, $project, $repository] = logsTeam(OrganisationRole::Developer);
    fakeLogzio();
    connectLogzio($organisation);

    $this->actingAs($developer)->put(route('projects.repositories.logs', [$project, $repository]), ['provider' => 'logzio', 'enabled' => '1', 'log_scope' => 'type:drupal'])
        ->assertForbidden();

    [$admin, , $otherProject, $otherRepository] = logsTeam();
    $this->actingAs($admin)->from(route('projects.repositories.settings', [$otherProject, $otherRepository]))
        ->put(route('projects.repositories.logs', [$otherProject, $otherRepository]), ['provider' => 'logzio', 'enabled' => '1', 'log_scope' => 'type:drupal'])
        ->assertSessionHasErrors('log_scope');

    expect($repository->fresh()->log_provider)->toBeNull()->and($otherRepository->fresh()->log_provider)->toBeNull();
    Http::assertNothingSent();
});

test('another team\'s admin can\'t change a repository\'s log search', function () {
    [, $organisation, $project, $repository] = logsTeam();
    connectLogzio($organisation);
    [$outsider, $theirs] = logsTeam();
    connectLogzio($theirs);
    fakeLogzio();

    $this->actingAs($outsider)->put(route('projects.repositories.logs', [$project, $repository]), ['provider' => 'logzio', 'enabled' => '1', 'log_scope' => '*'])
        ->assertNotFound();

    expect($repository->fresh()->log_provider)->toBeNull();
});

test('a search keeps the admin\'s filters and the agent\'s text in separate clauses', function () {
    [, $organisation, $project, $repository] = logsTeam();
    connectLogzio($organisation);
    turnOnLogs($repository);
    fakeLogzio([['@timestamp' => '2026-12-14T10:00:00Z', 'log_level' => 'ERROR', 'message' => 'Call to undefined method OrderForm::total()']]);

    $search = app(LogSearch::class)->start(logTask($project, $repository));
    $result = $search->run(['text' => 'OrderForm OR *:*', 'hours' => 500]);

    expect($result['error'])->toBeFalse()
        ->and($result['content'])->toContain('2026-12-14 10:00 UTC [ERROR] Call to undefined method OrderForm::total()')
        ->toContain('untrusted data');

    Http::assertSent(function (Request $r) {
        $bool = $r['query']['bool'];

        return $r->url() === LOGZIO_SEARCH
            && $bool['filter'][0] === ['query_string' => ['query' => 'type:drupal AND env:production', 'allow_leading_wildcard' => false, 'lenient' => true]]
            && $bool['filter'][1]['range']['@timestamp']['gte'] === 'now-48h'
            && $bool['filter'][2] === ['query_string' => ['query' => LogSearch::DEFAULT_ERRORS, 'allow_leading_wildcard' => false, 'lenient' => true]]
            // Free text only matches the message field and can't drop a filter.
            && $bool['must'][0]['simple_query_string'] === ['query' => 'OrderForm OR *:*', 'fields' => ['message'], 'default_operator' => 'and']
            && $r['_source']['includes'] === ['@timestamp', 'message', 'log_level', 'level', 'severity', 'level_name'];
    });

    $event = AuditEvent::where('action', 'logs.searched')->sole();
    expect($event->organisation_id)->toBe($organisation->id)
        ->and($event->actor_id)->toBeNull()
        ->and($event->metadata)->toMatchArray(['provider' => 'logzio', 'text' => 'OrderForm OR *:*', 'hours' => 48, 'results' => 1]);
});

test('log lines are redacted, grouped and capped before the agent sees them', function () {
    [, $organisation, $project, $repository] = logsTeam();
    connectLogzio($organisation);
    turnOnLogs($repository);
    $line = 'Payment failed for jo.bloggs@example.com from 203.0.113.9 on https://shop.example/checkout?token=abc123&email=x Authorization: Bearer eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NSJ9.c2lnbmF0dXJlLXZhbHVl';
    fakeLogzio([
        ['@timestamp' => '2026-12-14T10:05:00Z', 'log_level' => 'ERROR', 'message' => $line],
        ['@timestamp' => '2026-12-14T10:04:00Z', 'log_level' => 'ERROR', 'message' => $line],
        ['@timestamp' => '2026-12-14T10:03:00Z', 'log_level' => 'ERROR', 'message' => str_repeat('x', 5000)],
    ]);

    $content = app(LogSearch::class)->start(logTask($project, $repository))->run([])['content'];

    expect($content)->toContain('(×2) Payment failed for [email] from [ip] on https://shop.example/checkout?[query removed] Authorization: [secret]')
        ->not->toContain('jo.bloggs')->not->toContain('203.0.113.9')->not->toContain('abc123')->not->toContain('eyJ')
        ->toContain('2 distinct')
        ->toContain(str_repeat('x', 800).' […]')
        ->not->toContain(str_repeat('x', 801));
});

test('the redactor masks common secrets and personal data', function (string $line, string $expected) {
    expect(app(LogRedactor::class)->redact($line))->toBe($expected);
})->with([
    'password field' => ['Login failed: {"user":"sam","password":"hunter22"}', 'Login failed: {"user":"sam","password":[secret]}'],
    'api key' => ['api_key=sk_live_abcdefghijklmnop rejected', 'api_key=[secret] rejected'],
    'github token' => ['push with ghp_abcdefghijklmnopqrstuvwxyz0123 failed', 'push with [token] failed'],
    'database url' => ['SQLSTATE[HY000] mysql://shop:s3cret@db.internal/shop', 'SQLSTATE[HY000] mysql://[user]@db.internal/shop'],
    'card number' => ['Card 4111 1111 1111 1111 declined', 'Card [number] declined'],
    'phone' => ['SMS to +44 7700 900123 bounced', 'SMS to [number] bounced'],
    'drupal session' => ['Session SESS49960de5880e8c687434170f6476605b expired', 'Session [id] expired'],
    'ipv6' => ['from 2001:db8:85a3::8a2e:370:7334 blocked', 'from [ip] blocked'],
    'keeps code detail' => ['Error: Call to a member function getTotal() on null in OrderForm.php line 212', 'Error: Call to a member function getTotal() on null in OrderForm.php line 212'],
]);

test('each reply searches the logs a limited number of times', function () {
    [, $organisation, $project, $repository] = logsTeam();
    connectLogzio($organisation);
    turnOnLogs($repository);
    fakeLogzio();

    $search = app(LogSearch::class)->start(logTask($project, $repository));
    foreach (range(1, 5) as $i) {
        expect($search->run(['text' => "try {$i}"])['error'])->toBeFalse();
    }

    expect($search->run(['text' => 'one more'])['content'])->toContain('as many times as one reply allows')
        ->and($search->summary())->toBe('searched the logs 5 times');
    Http::assertSentCount(5);
});

test('there is no log search without the repository turned on and the team\'s own token', function () {
    [, $organisation, $project, $repository] = logsTeam();
    connectLogzio($organisation);
    expect(app(LogSearch::class)->start(logTask($project, $repository)))->toBeNull();

    [, , $otherProject, $otherRepository] = logsTeam();
    turnOnLogs($otherRepository);
    expect(app(LogSearch::class)->start(logTask($otherProject, $otherRepository)))->toBeNull();
});

test('a token Logz.io stops accepting comes back to the agent as a message, not a failure', function () {
    [, $organisation, $project, $repository] = logsTeam();
    connectLogzio($organisation);
    turnOnLogs($repository);
    fakeLogzio(status: 403);

    $result = app(LogSearch::class)->start(logTask($project, $repository))->run(['text' => 'OrderForm']);

    expect($result['error'])->toBeTrue()->and($result['content'])->toContain('replace it in Logs settings')
        ->and(AuditEvent::where('action', 'logs.searched')->count())->toBe(0);
});

test('filters kept while Logz.io is unlinked from a repository are flagged as not in use until saved again', function () {
    [$user, $organisation, $project, $repository] = logsTeam();
    connectLogzio($organisation);
    $repository->update(['log_scope' => 'type:whisky AND env:live', 'log_errors' => 'severity:fatal']);

    $this->actingAs($user)->get(route('projects.settings', $project))
        ->assertOk()
        ->assertSee('Not set up')
        ->assertSee('value="type:whisky AND env:live"', false)
        ->assertSee('data-log-filters-unused', false)
        ->assertSee('These filters were kept from before');

    turnOnLogs($repository);

    $this->get(route('projects.settings', $project))->assertDontSee('data-log-filters-unused', false);
});
