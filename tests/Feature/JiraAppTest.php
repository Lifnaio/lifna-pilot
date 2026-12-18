<?php

use App\Enums\OrganisationRole;
use App\Jobs\SubmitOvernightReply;
use App\Models\AiCredential;
use App\Models\AuditEvent;
use App\Models\JiraAppInstallation;
use App\Models\JiraProjectLink;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\User;
use App\Services\Jira\JiraApp;
use App\Services\Jira\JiraCommentService;
use App\Services\Jira\JiraFollowThrough;
use App\Services\Tasks\JiraPickup;
use App\Services\Tasks\PlanAhead;
use App\Services\Tasks\TicketAttachments;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

const APP_ID = '11111111-2222-3333-4444-555555555555';
const APP_API = 'api.atlassian.com/ex/jira/cloud-1/rest/api/3';
const APP_JWKS = 'https://forge.cdn.prod.atlassian-dev.net/.well-known/jwks.json';

beforeEach(function () {
    config()->set('services.atlassian.client_id', 'client');
    config()->set('services.atlassian.client_secret', 'secret');
    config()->set('services.atlassian.forge_app_id', APP_ID);
    Cache::flush();
});

/** @return array{0: OpenSSLAsymmetricKey, 1: array<string, string>} a signing key and its public JWK */
function forgeKey(string $kid = 'forge-1'): array
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $rsa = openssl_pkey_get_details($key)['rsa'];

    return [$key, ['kty' => 'RSA', 'kid' => $kid, 'alg' => 'RS256', 'use' => 'sig', 'n' => JWT::urlsafeB64Encode($rsa['n']), 'e' => JWT::urlsafeB64Encode($rsa['e'])]];
}

/** A Forge invocation token for cloud-1, signed with $key; $claims override the defaults. */
function invocationToken(OpenSSLAsymmetricKey $key, array $claims = [], string $kid = 'forge-1'): string
{
    return JWT::encode([
        'iss' => 'forge/invocation-token',
        'aud' => 'ari:cloud:ecosystem::app/'.APP_ID,
        'iat' => time(),
        'nbf' => time(),
        'exp' => time() + 25,
        'app' => ['id' => 'ari:cloud:ecosystem::app/'.APP_ID, 'installationId' => 'install-1', 'apiBaseUrl' => 'https://api.atlassian.com/ex/jira/cloud-1'],
        'context' => ['cloudId' => 'cloud-1'],
        ...$claims,
    ], $key, 'RS256', $kid);
}

/** An app token shaped like Forge's, expiring in $seconds. */
function appToken(int $seconds = 3 * 3600, string $marker = 'one'): string
{
    return 'eyJhbGciOiJub25lIn0.'.JWT::urlsafeB64Encode(json_encode(['exp' => time() + $seconds, 'm' => $marker])).'.sig';
}

function forgeCall($test, string $fit, ?string $token)
{
    return $test->call('POST', route('jira.forge'), [], [], [], array_filter([
        'HTTP_AUTHORIZATION' => 'Bearer '.$fit,
        'HTTP_X_FORGE_OAUTH_SYSTEM' => $token,
    ]));
}

/** A team on Acme (cloud-1) with an owner whose own Atlassian account is linked. */
function appTeam(string $cloudId = 'cloud-1', OrganisationRole $role = OrganisationRole::Owner): array
{
    $user = User::factory()->create(['name' => 'Sam Picker']);
    $organisation = Organisation::factory()->create(['jira_cloud_id' => $cloudId, 'jira_site_url' => 'https://acme.atlassian.net', 'jira_site_name' => 'Acme']);
    $organisation->members()->attach($user->id, ['role' => $role]);
    $organisation->jiraConnections()->create(['user_id' => $user->id, 'access_token' => 'person-token', 'refresh_token' => 'rt-1', 'expires_at' => now()->addHour()]);
    $project = Project::factory()->for($organisation)->create();
    ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);

    return [$user, $organisation, $project];
}

function installApp(string $cloudId = 'cloud-1', int $seconds = 3 * 3600): JiraAppInstallation
{
    return JiraAppInstallation::create(['cloud_id' => $cloudId, 'installation_id' => 'install-1', 'system_token' => 'app-token', 'token_expires_at' => now()->addSeconds($seconds)]);
}

function useApp(Organisation $organisation, User $by): void
{
    $organisation->update(['jira_app_enabled_by' => $by->id, 'jira_app_enabled_at' => now()]);
}

function appTask(Project $project, User $creator, string $key = 'SHOP-12', string $mode = Task::MODE_CHANGE): Task
{
    return $project->tasks()->create([
        'project_repository_id' => $project->repositories()->first()->id,
        'created_by' => $creator->id,
        'title' => 'Fix VAT',
        'description' => 'Picked up from Jira '.$key,
        'source' => Task::SOURCE_JIRA,
        'external_id' => $key,
        'external_url' => 'https://acme.atlassian.net/browse/'.$key,
        'mode' => $mode,
    ]);
}

test('a signed call from Forge stores the app token for that Jira site, encrypted', function () {
    [$key, $jwk] = forgeKey();
    Http::fake([APP_JWKS => Http::response(['keys' => [$jwk]])]);
    $token = appToken(3 * 3600);

    forgeCall($this, invocationToken($key), $token)->assertNoContent();

    $installation = JiraAppInstallation::sole();
    expect($installation->cloud_id)->toBe('cloud-1')
        ->and($installation->installation_id)->toBe('install-1')
        ->and($installation->system_token)->toBe($token)
        ->and($installation->token_expires_at->diffInMinutes(now()->addHours(3), true))->toBeLessThan(2)
        ->and(DB::table('jira_app_installations')->value('system_token'))->not->toContain($token);
});

test('a later call, such as after a reinstall, replaces the token and installation', function () {
    [$key, $jwk] = forgeKey();
    Http::fake([APP_JWKS => Http::response(['keys' => [$jwk]])]);

    forgeCall($this, invocationToken($key), appToken(marker: 'first'))->assertNoContent();
    forgeCall($this, invocationToken($key, ['app' => ['installationId' => 'install-2']]), $second = appToken(marker: 'second'))->assertNoContent();

    expect(JiraAppInstallation::count())->toBe(1)
        ->and(JiraAppInstallation::sole()->installation_id)->toBe('install-2')
        ->and(JiraAppInstallation::sole()->system_token)->toBe($second);
});

test('an app token is never trusted for longer than Forge promises', function () {
    [$key, $jwk] = forgeKey();
    Http::fake([APP_JWKS => Http::response(['keys' => [$jwk]])]);

    forgeCall($this, invocationToken($key), appToken(30 * 24 * 3600))->assertNoContent();

    expect(JiraAppInstallation::sole()->token_expires_at->isBefore(now()->addHours(4)->addMinute()))->toBeTrue();
});

test('calls that are not a valid invocation of this Pilot\'s app are refused and store nothing', function (Closure $call) {
    [$key, $jwk] = forgeKey();
    [$otherKey] = forgeKey();
    Http::fake([APP_JWKS => Http::response(['keys' => [$jwk]])]);

    $call($this, $key, $otherKey)->assertStatus(401);

    expect(JiraAppInstallation::count())->toBe(0);
})->with([
    'signed by someone else' => [fn ($test, $key, $other) => forgeCall($test, invocationToken($other), appToken())],
    'for another app' => [fn ($test, $key) => forgeCall($test, invocationToken($key, ['aud' => 'ari:cloud:ecosystem::app/someone-else']), appToken())],
    'not an invocation token' => [fn ($test, $key) => forgeCall($test, invocationToken($key, ['iss' => 'someone']), appToken())],
    'expired' => [fn ($test, $key) => forgeCall($test, invocationToken($key, ['iat' => time() - 120, 'nbf' => time() - 120, 'exp' => time() - 60]), appToken())],
    'unsigned' => [fn ($test, $key) => forgeCall($test, JWT::urlsafeB64Encode('{"alg":"none"}').'.'.JWT::urlsafeB64Encode(json_encode(['iss' => 'forge/invocation-token', 'aud' => 'ari:cloud:ecosystem::app/'.APP_ID, 'exp' => time() + 25, 'context' => ['cloudId' => 'cloud-1'], 'app' => ['installationId' => 'x']])).'.', appToken())],
    'without an app token' => [fn ($test, $key) => forgeCall($test, invocationToken($key), null)],
    'with an expired app token' => [fn ($test, $key) => forgeCall($test, invocationToken($key), appToken(-10))],
    'without a site' => [fn ($test, $key) => forgeCall($test, invocationToken($key, ['context' => []]), appToken())],
    'from Isolated Cloud' => [fn ($test, $key) => forgeCall($test, invocationToken($key, ['icLabel' => 'gov']), appToken())],
    'without a bearer token' => [fn ($test) => $test->post(route('jira.forge'))],
]);

test('Forge rotating its signing key is picked up without waiting for the cache', function () {
    [$old, $oldJwk] = forgeKey('old');
    [$new, $newJwk] = forgeKey('new');
    Http::fakeSequence(APP_JWKS)->push(['keys' => [$oldJwk]])->push(['keys' => [$newJwk]]);

    forgeCall($this, invocationToken($old, kid: 'old'), appToken())->assertNoContent();
    forgeCall($this, invocationToken($new, kid: 'new'), appToken())->assertNoContent();
});

test('the Forge endpoint does not exist until the operator configures the app', function () {
    config()->set('services.atlassian.forge_app_id', null);

    $this->post(route('jira.forge'))->assertNotFound();
});

test('a Jira admin who owns the team turns the Pilot app on, and it is audited', function () {
    [$owner, $organisation] = appTeam();
    installApp();
    Http::fake([APP_API.'/mypermissions*' => Http::response(['permissions' => ['ADMINISTER' => ['havePermission' => true]]])]);

    $this->actingAs($owner)->post(route('settings.jira.app'))->assertSessionHas('status', 'Pilot now works in Jira as the Pilot app.');

    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/mypermissions?permissions=ADMINISTER') && $r->header('Authorization')[0] === 'Bearer person-token');
    expect($organisation->fresh()->usesJiraApp())->toBeTrue()
        ->and($organisation->fresh()->jira_app_enabled_by)->toBe($owner->id)
        ->and(AuditEvent::where('action', 'jira.app_enabled')->sole()->actor_id)->toBe($owner->id);

    $this->actingAs($owner)->delete(route('settings.jira.app'));
    expect($organisation->fresh()->usesJiraApp())->toBeFalse()
        ->and(AuditEvent::where('action', 'jira.app_disabled')->count())->toBe(1);
});

test('only a Jira admin can hand the app to a team, and only once it is installed', function () {
    [$owner, $organisation] = appTeam();
    Http::fake([APP_API.'/mypermissions*' => Http::response(['permissions' => ['ADMINISTER' => ['havePermission' => false]]])]);

    $this->actingAs($owner)->post(route('settings.jira.app'))->assertSessionHas('error', fn ($e) => str_contains($e, 'Install the Pilot app on Acme first'));

    installApp();
    $this->actingAs($owner)->post(route('settings.jira.app'))->assertSessionHas('error', fn ($e) => str_contains($e, 'Only a Jira admin on Acme'));

    expect($organisation->fresh()->usesJiraApp())->toBeFalse()
        ->and(AuditEvent::where('action', 'jira.app_enabled')->count())->toBe(0);
});

test('developers cannot turn the Pilot app on or off', function () {
    [$developer, $organisation] = appTeam(role: OrganisationRole::Developer);
    installApp();
    Http::fake([APP_API.'/mypermissions*' => Http::response(['permissions' => ['ADMINISTER' => ['havePermission' => true]]])]);

    $this->actingAs($developer)->post(route('settings.jira.app'))->assertForbidden();
    useApp($organisation, $developer);
    $this->actingAs($developer)->delete(route('settings.jira.app'))->assertForbidden();

    expect($organisation->fresh()->usesJiraApp())->toBeTrue();
});

test('a team only ever uses the app installed on its own site, and only after turning it on', function () {
    [$owner, $organisation] = appTeam('cloud-1');
    [$otherOwner, $sameSite] = appTeam('cloud-1');
    [$elsewhereOwner, $elsewhere] = appTeam('cloud-2');
    installApp('cloud-1');
    useApp($organisation, $owner);
    useApp($elsewhere, $elsewhereOwner);
    $app = app(JiraApp::class);

    expect($app->actor($organisation, $owner))->toBeInstanceOf(JiraAppInstallation::class)
        // Another team on the same site keeps working as its people until it turns the app on itself.
        ->and($app->actor($sameSite, $otherOwner)?->access_token)->toBe('person-token')
        // A team on another site never gets this site's app, even with the app turned on.
        ->and($app->installationFor($elsewhere))->toBeNull()
        ->and($app->actor($elsewhere, $elsewhereOwner))->toBeNull();
});

test('status moves and pull request comments run as the Pilot app, and the audit says so', function () {
    [$picker, $organisation, $project] = appTeam();
    installApp();
    useApp($organisation, $picker);
    $project->jiraLinks()->create(['jira_project_key' => 'SHOP', 'purpose' => JiraProjectLink::PURPOSE_WORK, 'status_moves' => ['uat' => '10002'], 'comment_on_pull_request' => true]);
    $task = appTask($project, $picker);
    $task->update(['pull_request_url' => 'https://github.com/acme/shop/pull/5']);
    Http::fake([
        APP_API.'/issue/SHOP-12/transitions' => fn (Request $r) => $r->method() === 'GET'
            ? Http::response(['transitions' => [['id' => 't2', 'name' => 'Go', 'to' => ['id' => '10002', 'name' => 'In review']]]])
            : Http::response(null, 204),
        APP_API.'/issue/SHOP-12/comment' => Http::response(['id' => '777'], 201),
        APP_API.'/issue/SHOP-12*' => Http::response(['key' => 'SHOP-12', 'fields' => ['status' => ['id' => '10001', 'name' => 'To do']]]),
    ]);

    app(JiraFollowThrough::class)->move($task, JiraProjectLink::STAGE_PR_OPENED);
    app(JiraFollowThrough::class)->moveToUat($task, $picker);

    Http::assertSentCount(4);
    Http::assertNotSent(fn (Request $r) => $r->header('Authorization')[0] !== 'Bearer app-token');
    expect(AuditEvent::where('action', 'jira.status_moved')->sole()->metadata['as'])->toBe('pilot_app')
        ->and(AuditEvent::where('action', 'jira.pull_request_commented')->sole()->metadata['as'])->toBe('pilot_app');
});

test('when the app stops checking in, Pilot never falls back to the person and the task says why', function () {
    [$picker, $organisation, $project] = appTeam();
    installApp(seconds: -60);
    useApp($organisation, $picker);
    $project->jiraLinks()->create(['jira_project_key' => 'SHOP', 'purpose' => JiraProjectLink::PURPOSE_WORK, 'status_moves' => ['picked_up' => '10002']]);
    $task = appTask($project, $picker);
    Http::fake();

    app(JiraFollowThrough::class)->move($task, JiraProjectLink::STAGE_PICKED_UP);

    Http::assertNothingSent();
    expect($task->messages()->latest('id')->first()->body)->toContain('The Pilot app hasn\'t checked in from Acme')
        ->and(AuditEvent::where('action', 'jira.status_move_failed')->sole()->metadata['reason'])->toContain('Pilot app');
});

test('automatic pickup searches as the Pilot app and still starts tasks as the person who turned it on', function () {
    [$owner, $organisation, $project] = appTeam();
    installApp();
    useApp($organisation, $owner);
    $link = $project->jiraLinks()->create(['jira_project_key' => 'SHOP', 'purpose' => JiraProjectLink::PURPOSE_WORK, 'pickup_by' => $owner->id]);
    Http::fake([
        APP_API.'/search/jql' => Http::response(['issues' => [['key' => 'SHOP-12', 'fields' => ['summary' => 'Fix VAT', 'project' => ['key' => 'SHOP']]]], 'isLast' => true]),
        APP_API.'/issue/SHOP-12*' => Http::response(['key' => 'SHOP-12', 'fields' => ['summary' => 'Fix VAT', 'project' => ['key' => 'SHOP'], 'description' => null]]),
    ]);

    expect(app(JiraPickup::class)->run())->toBe(1)
        ->and(Task::sole()->created_by)->toBe($owner->id);
    Http::assertNotSent(fn (Request $r) => $r->header('Authorization')[0] !== 'Bearer app-token');

    JiraAppInstallation::query()->update(['token_expires_at' => now()->subMinute()]);
    expect(app(JiraPickup::class)->blocker($link->fresh()))->toContain('The Pilot app hasn\'t checked in');
});

test('an approved triage reply is posted as the Pilot app, with the approver in the audit log', function () {
    [$owner, $organisation, $project] = appTeam();
    installApp();
    useApp($organisation, $owner);
    $approver = User::factory()->create();
    $organisation->members()->attach($approver->id, ['role' => OrganisationRole::Admin]);
    $task = appTask($project, $owner, 'HELP-7', Task::MODE_TRIAGE);
    $reply = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => '<jira_comment>Draft</jira_comment>']);
    app(JiraCommentService::class)->recordFromReply($task, $reply);
    Http::fake([APP_API.'/issue/HELP-7/comment' => Http::response(['id' => '10500'], 201)]);

    // The approver never linked Atlassian; with the app on they don't need to.
    $this->actingAs($approver)->post(route('projects.tasks.jira-comments.post', [$project, $task, $task->jiraComments()->sole()]), ['body' => 'Draft']);

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/comment') && $r->header('Authorization')[0] === 'Bearer app-token');
    $event = AuditEvent::where('action', 'jira.comment_posted')->sole();
    expect($event->actor_id)->toBe($approver->id)
        ->and($event->metadata['as'])->toBe('pilot_app');
});

test('the Jira page walks a team through installing and turning on the app', function () {
    config()->set('services.atlassian.forge_install_url', 'https://developer.atlassian.com/console/install/abc');
    [$owner, $organisation] = appTeam();
    Http::fake();

    $this->actingAs($owner)->get(route('settings.jira'))
        ->assertSee('Pilot in Jira')->assertSee('Install the Pilot app in Jira')->assertSee('https://developer.atlassian.com/console/install/abc');

    installApp();
    $this->actingAs($owner)->get(route('settings.jira'))->assertSee('Work as the Pilot app');

    useApp($organisation, $owner);
    $this->actingAs($owner)->get(route('settings.jira'))->assertSee('Pilot works in Jira as the Pilot app')->assertSee('Go back to working as people');

    JiraAppInstallation::query()->update(['token_expires_at' => now()->subMinute()]);
    $this->actingAs($owner)->get(route('settings.jira'))->assertSee("hasn't checked in from Acme", false);
});

test('the card stays hidden when the operator has not set up the app', function () {
    config()->set('services.atlassian.forge_app_id', null);
    [$owner] = appTeam();
    Http::fake();

    $this->actingAs($owner)->get(route('settings.jira'))->assertOk()->assertDontSee('Pilot in Jira');
});

test('disconnecting the Jira site turns the app off for the team', function () {
    [$owner, $organisation] = appTeam();
    installApp();
    useApp($organisation, $owner);

    $this->actingAs($owner)->delete(route('settings.jira.site.destroy'));

    expect($organisation->fresh()->jira_app_enabled_at)->toBeNull();
});

test('ticket attachments are opened as the Pilot app, and never with a person\'s sign-in when it is on', function () {
    [$picker, $organisation, $project] = appTeam();
    useApp($organisation, $picker);
    $installation = installApp();
    $task = appTask($project, $picker);
    $task->update(['ticket_files' => ['attachments' => [['id' => '10001', 'filename' => 'spec.txt', 'mime_type' => 'text/plain', 'size' => 20, 'created' => null]]]]);
    Http::fake([APP_API.'/attachment/content/10001' => Http::response("Totals include VAT\n", 200, ['Content-Type' => 'text/plain'])]);

    expect(json_encode(app(TicketAttachments::class)->start($task->fresh())->run(['id' => '10001'])))->toContain('Totals include VAT');
    Http::assertSent(fn (Request $r) => $r->header('Authorization')[0] === 'Bearer app-token');

    $installation->update(['token_expires_at' => now()->subMinute()]);
    Http::fake();
    expect(json_encode(app(TicketAttachments::class)->start($task->fresh())->run(['id' => '10001'])))->toContain('The Pilot app hasn');
    Http::assertNothingSent();
});

test('planning tickets ahead overnight searches Jira as the Pilot app, and pauses when the app stops checking in', function () {
    Bus::fake([SubmitOvernightReply::class]);
    [$owner, $organisation, $project] = appTeam();
    $organisation->aiCredentials()->create(['provider' => AiCredential::ANTHROPIC, 'api_key' => 'sk-ant-test', 'key_hint' => 'test']);
    installApp();
    useApp($organisation, $owner);
    $link = $project->jiraLinks()->create(['jira_project_key' => 'SHOP', 'purpose' => JiraProjectLink::PURPOSE_WORK, 'plan_ahead_by' => $owner->id]);
    $issue = ['key' => 'SHOP-12', 'fields' => ['summary' => 'Fix VAT', 'status' => ['name' => 'To Do', 'statusCategory' => ['key' => 'new']], 'project' => ['key' => 'SHOP'], 'labels' => []]];
    Http::fake([
        APP_API.'/search/jql' => Http::response(['issues' => [$issue], 'isLast' => true]),
        APP_API.'/issue/SHOP-12*' => Http::response([...$issue, 'fields' => [...$issue['fields'], 'description' => null]]),
    ]);

    expect(app(PlanAhead::class)->run())->toBe(1);
    Http::assertNotSent(fn (Request $r) => $r->header('Authorization')[0] !== 'Bearer app-token');

    JiraAppInstallation::query()->update(['token_expires_at' => now()->subMinute()]);
    expect(app(PlanAhead::class)->blocker($link->fresh()))->toContain('The Pilot app hasn\'t checked in');
});
