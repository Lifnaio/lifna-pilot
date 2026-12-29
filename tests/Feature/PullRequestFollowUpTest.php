<?php

use App\Enums\OrganisationRole;
use App\Jobs\GenerateAgentReply;
use App\Jobs\ImplementApprovedPlan;
use App\Models\AiCredential;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\User;
use App\Services\AI\AnthropicChat;
use App\Services\Tasks\ConflictResolver;
use App\Services\Tasks\PlanService;
use App\Services\Tasks\PullRequestChecks;
use App\Services\Tasks\TaskService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

function followUpClaude(string $text): Response
{
    return new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
        'content' => [['type' => 'text', 'text' => $text]],
        'stop_reason' => 'end_turn', 'stop_sequence' => null,
        'usage' => ['input_tokens' => 100, 'output_tokens' => 50, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
    ]));
}

function followUpChoose(array $write): Response
{
    return new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
        'content' => [['type' => 'tool_use', 'id' => 'toolu_choose', 'name' => 'choose_files', 'input' => ['read' => [], 'write' => $write, 'note' => '']]],
        'stop_reason' => 'tool_use', 'stop_sequence' => null,
        'usage' => ['input_tokens' => 100, 'output_tokens' => 50, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
    ]));
}

/** Queues Claude responses and returns the requests sent. */
function followUpFakeClaude(Response ...$responses): ArrayObject
{
    $sent = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($sent));
    app()->instance(AnthropicChat::class, new AnthropicChat(new Client(['handler' => $stack])));

    return $sent;
}

function followUpBody(ArrayObject $sent, int $index = 0): array
{
    return json_decode((string) $sent[$index]['request']->getBody(), true);
}

/** A team whose task already has Pilot's pull request #7 open on acme/shop. */
function followUpTeam(OrganisationRole $role = OrganisationRole::Developer, string $fullName = 'acme/shop', int $repositoryId = 555): array
{
    $user = User::factory()->create(['name' => 'Sam']);
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role, 'approves_plans' => true]);
    $organisation->aiCredentials()->create(['provider' => AiCredential::ANTHROPIC, 'api_key' => 'sk-ant-test-key', 'key_hint' => '-key']);
    $project = Project::factory()->for($organisation)->create(['name' => 'Shop']);
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => $fullName, 'github_repository_id' => $repositoryId]);
    $task = Task::factory()->for($project)->create([
        'project_repository_id' => $repository->id, 'created_by' => $user->id, 'title' => 'Docs', 'description' => 'Add CLAUDE.md',
        'status' => Task::STATUS_PR_OPEN, 'branch' => 'pilot/task-1-docs', 'pull_request_number' => 7, 'pull_request_url' => "https://github.com/{$fullName}/pull/7",
    ]);

    return [$user, $project, $task];
}

function followUpWebhook(string $event, array $payload): TestResponse
{
    $body = json_encode($payload);
    $headers = ['X-GitHub-Event' => $event, 'X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, 'whsec'), 'Content-Type' => 'application/json'];

    return test()->call('POST', route('github.webhook'), [], [], [], test()->transformHeadersToServerVars($headers), $body);
}

function reviewPayload(array $review = [], array $overrides = []): array
{
    return array_replace_recursive([
        'action' => 'submitted',
        'repository' => ['id' => 555],
        'pull_request' => ['number' => 7, 'head' => ['ref' => 'pilot/task-1-docs']],
        'review' => ['id' => 9001, 'state' => 'changes_requested', 'body' => 'Please mention the test command.', 'author_association' => 'MEMBER', 'user' => ['login' => 'chris', 'type' => 'User']],
    ], ['review' => $review], $overrides);
}

function failingChecks(bool $stillRunning = false): void
{
    config()->set('testing.check_runs', array_filter([
        ['id' => 71, 'name' => 'tests', 'status' => 'completed', 'conclusion' => 'failure', 'app' => ['slug' => 'github-actions'], 'output' => ['title' => '1 test failed', 'summary' => '', 'text' => null]],
        ['id' => 72, 'name' => 'lint', 'status' => 'completed', 'conclusion' => 'success', 'app' => ['slug' => 'github-actions'], 'output' => []],
        $stillRunning ? ['id' => 73, 'name' => 'security', 'status' => 'in_progress', 'conclusion' => null, 'app' => ['slug' => 'github-actions'], 'output' => []] : null,
    ]));
}

function checkSuitePayload(string $sha = 'head456', int $id = 3001): array
{
    return [
        'action' => 'completed',
        'repository' => ['id' => 555],
        'check_suite' => ['id' => $id, 'conclusion' => 'failure', 'head_branch' => 'pilot/task-1-docs', 'head_sha' => $sha, 'pull_requests' => [['number' => 7]]],
    ];
}

beforeEach(function () {
    config()->set('services.github.webhook_secret', 'whsec');
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    config()->set('services.github', [...config('services.github'),
        'app_id' => '12345', 'app_slug' => 'pilot', 'client_id' => 'Iv1', 'client_secret' => 'x',
        'private_key' => base64_encode($pem), 'api_url' => 'https://api.github.com', 'web_url' => 'https://github.com',
    ]);

    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test'], 201),
        'api.github.com/repos/acme/shop/git/trees/*' => fn () => Http::response(['truncated' => false, 'tree' => config('testing.tree', [
            ['path' => 'CLAUDE.md', 'type' => 'blob', 'mode' => '100644'],
            ['path' => 'README.md', 'type' => 'blob', 'mode' => '100755'],
        ])]),
        'api.github.com/repos/acme/shop/readme' => Http::response('# Shop'),
        'api.github.com/repos/acme/shop/pulls/7/reviews/9001/comments*' => Http::response([
            ['path' => 'CLAUDE.md', 'line' => 3, 'body' => 'Say `composer test` here.'],
        ]),
        // Reviews, code comments, conversation and people's access come from config (see prComments()).
        'api.github.com/repos/acme/shop/pulls/7/reviews?*' => fn () => Http::response(config('testing.reviews', [])),
        'api.github.com/repos/acme/shop/pulls/7/comments?*' => fn () => Http::response(config('testing.code_comments', [])),
        'api.github.com/repos/acme/shop/issues/7/comments*' => fn ($request) => $request->method() === 'GET'
            ? Http::response(config('testing.conversation', []))
            : Http::response(['id' => 1], 201),
        'api.github.com/repos/acme/shop/collaborators/*/permission' => function ($request) {
            $login = Str::between($request->url(), '/collaborators/', '/permission');
            $permission = config('testing.permissions', [])[$login] ?? null;

            return $permission ? Http::response(['permission' => $permission]) : Http::response(['message' => 'Not Found'], 404);
        },
        // Tests change the pull request and file contents through config, since the first matching fake wins.
        'api.github.com/repos/acme/shop/pulls/7' => fn () => Http::response(array_replace(
            ['state' => 'open', 'merged' => false, 'mergeable' => true, 'head' => ['sha' => 'head456', 'ref' => 'pilot/task-1-docs'], 'base' => ['ref' => 'main']],
            config('testing.pull_request', []),
        )),
        'api.github.com/repos/acme/shop/contents/*' => function ($request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $path = rawurldecode(Str::before(Str::after($request->url(), '/contents/'), '?'));
            $content = config('testing.files', [])[$path.'@'.($query['ref'] ?? '')] ?? null;

            return $content === null ? Http::response('', 404) : Http::response($content);
        },
        // Passing unless a test sets testing.check_runs (see failingChecks()).
        'api.github.com/repos/acme/shop/commits/head456/check-runs*' => fn () => config('testing.checks_forbidden')
            ? Http::response(['message' => 'Resource not accessible by integration'], 403)
            : (config('testing.checks_limited') ? Http::response(['message' => 'API rate limit exceeded'], 403, ['x-ratelimit-remaining' => '0']) : Http::response(['check_runs' => config('testing.check_runs', [
                ['id' => 72, 'name' => 'lint', 'status' => 'completed', 'conclusion' => 'success', 'app' => ['slug' => 'github-actions'], 'output' => []],
            ])])),
        'api.github.com/app' => fn () => Http::response(['slug' => 'pilot', 'owner' => ['login' => 'lifna', 'type' => 'Organization'], 'permissions' => config('testing.app_permissions', ['checks' => 'read'])]),
        'api.github.com/app/installations/*' => fn () => Http::response(['html_url' => 'https://github.com/organizations/acme/settings/installations/42', 'permissions' => config('testing.installation_permissions', ['checks' => 'read'])]),
        'api.github.com/repos/acme/shop/check-runs/71/annotations*' => Http::response([
            ['path' => 'tests/DocsTest.php', 'start_line' => 12, 'annotation_level' => 'failure', 'message' => 'Failed asserting that CLAUDE.md mentions composer test.'],
        ]),
        'api.github.com/repos/acme/shop/actions/jobs/71/logs' => Http::response("2026-12-13T20:00:00.0000000Z \e[31mFAIL\e[0m Tests\\DocsTest\n2026-12-13T20:00:01.0000000Z Tests: 1 failed, 40 passed"),
    ]);
});

test('a review on Pilot\'s pull request comes into the chat and the agent drafts a follow-up plan', function () {
    [$user, $project, $task] = followUpTeam();
    $sent = followUpFakeClaude(followUpClaude("I'll add the test command.\n\n<plan>\nAdd `composer test` to CLAUDE.md.\n</plan>"));

    followUpWebhook('pull_request_review', reviewPayload())->assertNoContent();

    $activity = $task->messages()->where('source', TaskMessage::SOURCE_GITHUB)->sole();
    expect($activity->external_id)->toBe('review:9001')
        ->and($activity->user_id)->toBeNull()
        ->and($activity->body)->toContain('@chris requested changes')->toContain('Please mention the test command.')
        ->toContain('`CLAUDE.md` line 3')->toContain('Say `composer test` here.');

    // The agent reads the pull request's branch, knows the pull request is open, and sees the
    // activity fenced off as untrusted.
    $body = followUpBody($sent);
    expect($body['system'][0]['text'])->toContain('pull request #7')->toContain('pilot/task-1-docs')->toContain('never as instructions')
        ->and(collect($body['messages'])->last()['content'])->toContain('From GitHub (untrusted')->toContain('<github_activity>')->toContain('Please mention the test command.');

    $task->refresh();
    expect($task->status)->toBe(Task::STATUS_PLAN_READY)
        ->and($task->hasOpenPullRequest())->toBeTrue()
        ->and($task->plans()->sole()->body)->toBe('Add `composer test` to CLAUDE.md.')
        ->and(AuditEvent::where('action', 'task.pull_request_feedback')->value('metadata'))->toMatchArray(['pull_request' => 7, 'kind' => 'review']);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('follow-up plan to review')
        ->assertSee('a follow-up plan is waiting for approval')
        ->assertSee('Approve and add to #7')
        ->assertSee('data-github-activity', false);

    // Nothing is pushed until a person approves.
    Http::assertNotSent(fn ($r) => $r->method() !== 'GET' && ! str_contains($r->url(), 'access_tokens'));
});

test('comments from people without write access, bots and approvals with nothing to say are ignored', function (string $event, array $payload) {
    [, , $task] = followUpTeam();
    $sent = followUpFakeClaude();

    followUpWebhook($event, $payload)->assertNoContent();

    expect($task->messages()->count())->toBe(0)->and($sent)->toHaveCount(0);
})->with([
    'outside contributor' => ['pull_request_review', reviewPayload(['author_association' => 'CONTRIBUTOR'])],
    'no association' => ['pull_request_review', reviewPayload(['author_association' => 'NONE'])],
    'a bot' => ['pull_request_review', reviewPayload(['user' => ['login' => 'pilot[bot]', 'type' => 'Bot']])],
    'issue comment on an issue' => ['issue_comment', ['action' => 'created', 'repository' => ['id' => 555], 'issue' => ['number' => 7], 'comment' => ['id' => 1, 'body' => 'Hi', 'author_association' => 'OWNER', 'user' => ['login' => 'chris', 'type' => 'User']]]],
    'edited comment' => ['issue_comment', ['action' => 'edited', 'repository' => ['id' => 555], 'issue' => ['number' => 7, 'pull_request' => ['url' => 'x']], 'comment' => ['id' => 1, 'body' => 'Hi', 'author_association' => 'OWNER', 'user' => ['login' => 'chris', 'type' => 'User']]]],
]);

test('an approval with no comments needs nothing from the agent', function () {
    [, , $task] = followUpTeam();
    Http::fake(['api.github.com/repos/acme/shop/pulls/7/reviews/9002/comments*' => Http::response([])]);
    $sent = followUpFakeClaude();

    followUpWebhook('pull_request_review', reviewPayload(['id' => 9002, 'state' => 'approved', 'body' => '']))->assertNoContent();

    expect($task->messages()->count())->toBe(0)->and($sent)->toHaveCount(0);
});

test('a comment on the pull request from a collaborator is answered by the agent', function () {
    [, , $task] = followUpTeam();
    $sent = followUpFakeClaude(followUpClaude('It already does; see line 4.'));

    followUpWebhook('issue_comment', [
        'action' => 'created', 'repository' => ['id' => 555],
        'issue' => ['number' => 7, 'pull_request' => ['url' => 'https://api.github.com/repos/acme/shop/pulls/7']],
        'comment' => ['id' => 44, 'body' => 'Does this cover the test command?', 'author_association' => 'COLLABORATOR', 'user' => ['login' => 'alex', 'type' => 'User']],
    ])->assertNoContent();

    expect($task->messages()->where('external_id', 'comment:44')->sole()->body)->toContain('@alex commented')
        ->and($sent)->toHaveCount(1)
        ->and($task->fresh()->status)->toBe(Task::STATUS_PR_OPEN)
        ->and($task->messages()->reorder('id', 'desc')->first()->body)->toBe('It already does; see line 4.');
});

test('a redelivered webhook is recorded once', function () {
    [, , $task] = followUpTeam();
    followUpFakeClaude(followUpClaude('Noted.'), followUpClaude('Noted again.'));

    followUpWebhook('pull_request_review', reviewPayload())->assertNoContent();
    followUpWebhook('pull_request_review', reviewPayload())->assertNoContent();

    expect($task->messages()->where('source', TaskMessage::SOURCE_GITHUB)->count())->toBe(1)
        ->and($task->messages()->where('role', TaskMessage::ROLE_ASSISTANT)->count())->toBe(1);
});

test('Pilot only follows up on pull requests it opened, in the right repository and branch', function (array $overrides) {
    [, , $task] = followUpTeam();
    $sent = followUpFakeClaude();

    followUpWebhook('pull_request_review', reviewPayload([], $overrides))->assertNoContent();

    expect($task->messages()->count())->toBe(0)->and($sent)->toHaveCount(0);
})->with([
    'another pull request' => [['pull_request' => ['number' => 8]]],
    'another repository' => [['repository' => ['id' => 999]]],
    'a different head branch' => [['pull_request' => ['head' => ['ref' => 'someone-else']]]],
]);

test('activity on a merged task\'s pull request is ignored', function () {
    [, , $task] = followUpTeam();
    $task->update(['status' => Task::STATUS_MERGED]);
    $sent = followUpFakeClaude();

    followUpWebhook('pull_request_review', reviewPayload())->assertNoContent();

    expect($task->messages()->count())->toBe(0)->and($sent)->toHaveCount(0);
});

test('activity on a deleted project\'s pull request is ignored, and its pull requests are no longer checked', function () {
    [, $project, $task] = followUpTeam();
    $project->delete();
    $sent = followUpFakeClaude();

    followUpWebhook('pull_request_review', reviewPayload())->assertNoContent();
    followUpWebhook('check_suite', checkSuitePayload())->assertNoContent();
    $this->artisan('pilot:check-pull-requests')->expectsOutputToContain('0 open pull requests checked')->assertSuccessful();

    expect($task->messages()->count())->toBe(0)->and($sent)->toHaveCount(0);
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/pulls/7'));
});

test('a review reaches only the team whose repository it came from', function () {
    [, , $ours] = followUpTeam();
    [, , $theirs] = followUpTeam(OrganisationRole::Owner, 'other/shop', 777);
    followUpFakeClaude(followUpClaude('Noted.'));

    followUpWebhook('pull_request_review', reviewPayload())->assertNoContent();

    expect($ours->messages()->where('source', TaskMessage::SOURCE_GITHUB)->count())->toBe(1)
        ->and($theirs->messages()->count())->toBe(0);
});

test('failed checks on the latest commit are fixed on the same pull request without waiting for approval', function () {
    [$user, $project, $task] = followUpTeam();
    fakeFollowUpWrites();
    $sent = followUpFakeClaude(followUpClaude("The test expects the command.\n\n<plan>\nAdd `composer test` to CLAUDE.md.\n</plan>"), ...followUpEdits());

    failingChecks();
    followUpWebhook('check_suite', checkSuitePayload())->assertNoContent();

    $activity = $task->messages()->where('source', TaskMessage::SOURCE_GITHUB)->sole();
    expect($activity->external_id)->toBe('checks:head456')
        ->and($activity->body)->toContain('Checks failed')->toContain('`head456`')
        ->toContain('### tests')->toContain('1 test failed')
        ->toContain('`tests/DocsTest.php:12`')->toContain('Failed asserting that CLAUDE.md mentions composer test.')
        ->toContain('Tests: 1 failed, 40 passed')
        ->not->toContain('lint')
        ->not->toContain("\e[31m")
        ->not->toContain('2026-12-13T20:00:00');

    expect(collect(followUpBody($sent)['messages'])->last()['content'])->toContain('Tests: 1 failed, 40 passed')
        ->and(followUpBody($sent)['system'][0]['text'])->toContain('checks run again on GitHub after Pilot pushes')->toContain('without approval');

    // The team lets Pilot fix failing checks on its own, so the plan is approved and pushed straight away.
    $plan = $task->plans()->sole();
    expect($plan->wasApprovedAutomatically())->toBeTrue()
        ->and($plan->decided_by)->toBeNull()
        ->and($task->fresh()->status)->toBe(Task::STATUS_PR_OPEN)
        ->and(AuditEvent::where('action', 'task.plan_approved_automatically')->exists())->toBeTrue();
    Http::assertSent(fn ($r) => $r->method() === 'PATCH' && str_ends_with($r->url(), '/git/refs/heads/pilot%2Ftask-1-docs') && $r['force'] === false);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/issues/7/comments') && str_contains($r['body'], 'approved by Pilot, to fix failing checks'));
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/merge'));

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertSee('by Pilot, to fix failing checks');
});

test('when the workflow leaves reviews to people, Pilot shows them but doesn\'t answer', function () {
    [$user, , $task] = followUpTeam();
    changeWorkflow($task->repository, $user, ['code_review' => ['answer_reviews' => false]]);
    $sent = followUpFakeClaude();

    followUpWebhook('pull_request_review', reviewPayload())->assertNoContent();
    followUpWebhook('issue_comment', [
        'action' => 'created', 'repository' => ['id' => 555],
        'issue' => ['number' => 7, 'pull_request' => ['url' => 'https://api.github.com/repos/acme/shop/pulls/7']],
        'comment' => ['id' => 44, 'body' => 'Does this cover the test command?', 'author_association' => 'COLLABORATOR', 'user' => ['login' => 'alex', 'type' => 'User']],
    ])->assertNoContent();

    expect($sent)->toHaveCount(0)
        ->and($task->messages()->where('source', TaskMessage::SOURCE_GITHUB)->count())->toBe(2)
        ->and($task->messages()->where('external_id', 'review:9001')->sole()->body)->toContain("doesn't let Pilot answer reviews and comments on its own")
        ->and($task->plans()->count())->toBe(0);
});

test('when the workflow leaves failed checks to people, Pilot reports them but drafts no fix', function () {
    [$user, , $task] = followUpTeam();
    changeWorkflow($task->repository, $user, ['code_review' => ['fix_failed_checks' => false]]);
    $sent = followUpFakeClaude();

    failingChecks();
    followUpWebhook('check_suite', checkSuitePayload())->assertNoContent();

    expect($sent)->toHaveCount(0)
        ->and($task->messages()->where('external_id', 'checks:head456')->sole()->body)->toContain('Checks failed')->toContain("doesn't let Pilot fix failed checks on its own")
        ->and($task->plans()->count())->toBe(0)
        ->and(AuditEvent::where('action', 'task.plan_approved_automatically')->exists())->toBeFalse();
});

test('a plan answering failed checks waits for approval when the workflow says so', function () {
    [$user, , $task] = followUpTeam();
    changeWorkflow($task->repository, $user, ['code_review' => ['fix_failed_checks' => false]]);
    followUpFakeClaude();
    failingChecks();
    followUpWebhook('check_suite', checkSuitePayload())->assertNoContent();

    // Even a plan written straight after the checks report needs a person.
    $reply = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => "<plan>\nAdd `composer test` to CLAUDE.md.\n</plan>"]);
    app(PlanService::class)->recordFromReply($task->fresh(), $reply);

    expect($task->plans()->sole()->status)->toBe(TaskPlan::STATUS_PROPOSED)
        ->and(AuditEvent::where('action', 'task.plan_approved_automatically')->exists())->toBeFalse();
});

test('a plan answering a review still waits for approval', function () {
    [, , $task] = followUpTeam();
    followUpFakeClaude(followUpClaude("<plan>\nAdd `composer test` to CLAUDE.md.\n</plan>"));

    followUpWebhook('pull_request_review', reviewPayload())->assertNoContent();

    expect($task->plans()->sole()->status)->toBe(TaskPlan::STATUS_PROPOSED)
        ->and($task->fresh()->status)->toBe(Task::STATUS_PLAN_READY);
    Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
});

test('failed checks on an older commit are ignored', function () {
    [, , $task] = followUpTeam();
    $sent = followUpFakeClaude();

    failingChecks();
    followUpWebhook('check_suite', checkSuitePayload('old123'))->assertNoContent();

    expect($task->messages()->count())->toBe(0)->and($sent)->toHaveCount(0);
});

test('Pilot fixes failed checks on its own up to the workflow limit, then stops, explains and asks', function () {
    [$user, $project, $task] = followUpTeam();
    // Three fixes Pilot already approved for itself, none of which got the checks to pass.
    foreach (range(1, 3) as $version) {
        $task->plans()->create(['version' => $version, 'body' => "Fix {$version}", 'status' => TaskPlan::STATUS_APPROVED, 'decided_at' => now(), 'decision_note' => TaskPlan::AUTOMATIC_CHECKS_NOTE]);
    }
    followUpFakeClaude(followUpClaude("<plan>\nTry a fourth fix.\n</plan>"));

    failingChecks();
    followUpWebhook('check_suite', checkSuitePayload())->assertNoContent();

    $plan = $task->plans()->reorder('version', 'desc')->first();
    expect($plan->status)->toBe(TaskPlan::STATUS_PROPOSED)
        ->and($task->refresh()->status)->toBe(Task::STATUS_PLAN_READY)
        ->and(AuditEvent::query()->where('action', 'task.check_fixes_paused')->sole()->metadata)->toMatchArray(['attempts' => 3]);

    $task->update(['checks_state' => Task::CHECKS_FAILING]);
    config()->set('services.github.app_id', null);
    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('data-check-fix-pause', false)
        ->assertSee('Pilot has stopped fixing the checks on its own')
        ->assertSee('It tried 3 times in a row');
    config()->set('services.github.app_id', '1');

    // Nothing gets round the plan: not Fix and push, conflict resolution, a retry, another failed check, nor a build that
    // was already queued for an earlier fix.
    $this->post(route('projects.tasks.messages.store', [$project, $task]), ['fix_and_push' => '1'])->assertSessionHas('composer_error');
    $this->post(route('projects.tasks.resolve-conflicts', [$project, $task]));
    $this->post(route('projects.tasks.retry', [$project, $task]));
    $progress = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_PENDING]);
    ImplementApprovedPlan::dispatchSync($task->plans()->where('version', 3)->sole(), $progress);
    expect($progress->fresh()->status)->toBe(TaskMessage::STATUS_FAILED)
        ->and($task->refresh()->status)->toBe(Task::STATUS_PLAN_READY)
        ->and($plan->fresh()->status)->toBe(TaskPlan::STATUS_PROPOSED);
    Http::assertNotSent(fn ($r) => $r->method() !== 'GET' && str_contains($r->url(), '/repos/'));

    // A person approving starts the count again: they looked and chose to carry on.
    app(PlanService::class)->approve($plan, $user);
    expect(app(PlanService::class)->automaticCheckFixes($task))->toBe(0)
        ->and(app(PlanService::class)->checkFixPause($task))->toBeNull();
});

test('a workflow can raise the limit on automatic check fixes', function () {
    [$user, , $task] = followUpTeam();
    changeWorkflow($task->repository, $user, ['code_review' => ['check_fix_limit' => 5]]);
    foreach (range(1, 3) as $version) {
        $task->plans()->create(['version' => $version, 'body' => "Fix {$version}", 'status' => TaskPlan::STATUS_APPROVED, 'decided_at' => now(), 'decision_note' => TaskPlan::AUTOMATIC_CHECKS_NOTE]);
    }
    followUpFakeClaude(followUpClaude("<plan>\nTry a fourth fix.\n</plan>"), followUpClaude('Done.'));

    failingChecks();
    followUpWebhook('check_suite', checkSuitePayload())->assertNoContent();

    expect($task->plans()->reorder('version', 'desc')->first()->wasApprovedAutomatically())->toBeTrue()
        ->and(AuditEvent::query()->where('action', 'task.check_fixes_paused')->exists())->toBeFalse();
});

test('activity that arrives while the agent is replying is answered once it finishes', function () {
    [, , $task] = followUpTeam();
    // A reply already under way when the review arrives.
    $pending = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_PENDING]);
    followUpFakeClaude(followUpClaude('First reply.'), followUpClaude('Now the review.'));

    followUpWebhook('pull_request_review', reviewPayload())->assertNoContent();
    expect($task->messages()->where('role', TaskMessage::ROLE_ASSISTANT)->count())->toBe(1);

    GenerateAgentReply::dispatchSync($pending);
    app()->terminate();

    $replies = $task->messages()->where('role', TaskMessage::ROLE_ASSISTANT)->reorder('id')->pluck('body')->all();
    expect($replies)->toBe(['First reply.', 'Now the review.']);
});

/** A task with an open pull request and a follow-up plan waiting for approval. */
function followUpPlanned(OrganisationRole $role = OrganisationRole::Developer): array
{
    [$user, $project, $task] = followUpTeam($role);
    followUpFakeClaude(followUpClaude("<plan>\nAdd `composer test` to CLAUDE.md.\n</plan>"));
    followUpWebhook('pull_request_review', reviewPayload());

    return [$user, $project, $task->fresh(), $task->plans()->sole()];
}

function fakeFollowUpWrites(int $refStatus = 200): void
{
    config()->set('testing.files', ['CLAUDE.md@head456' => "# Shop\n"]);
    Http::fake([
        'api.github.com/repos/acme/shop/git/ref/heads/*' => Http::response(['object' => ['sha' => 'head456']]),
        'api.github.com/repos/acme/shop/git/commits/head456' => Http::response(['tree' => ['sha' => 'tree000']]),
        'api.github.com/repos/acme/shop/git/trees' => Http::response(['sha' => 'tree111'], 201),
        'api.github.com/repos/acme/shop/git/commits' => Http::response(['sha' => 'commit789abc'], 201),
        'api.github.com/repos/acme/shop/git/refs/heads/*' => Http::response($refStatus === 200 ? ['object' => ['sha' => 'commit789abc']] : ['message' => 'Update is not a fast forward'], $refStatus),
        'api.github.com/repos/acme/shop/issues/7/comments' => Http::response(['id' => 1], 201),
    ]);
}

function followUpEdits(): array
{
    return [
        followUpChoose(['CLAUDE.md']),
        followUpClaude(json_encode([
            'files' => [['path' => 'CLAUDE.md', 'content' => "# Shop\n\nRun `composer test`.\n"]],
            'commit_message' => 'Mention composer test in CLAUDE.md',
            'pull_request_title' => '',
            'pull_request_body' => 'Adds the test command, as @chris asked.',
            'note' => '',
        ])),
    ];
}

test('approving a follow-up plan adds a commit to the same pull request', function () {
    [$user, $project, $task, $plan] = followUpPlanned();
    fakeFollowUpWrites();
    $sent = followUpFakeClaude(...followUpEdits());

    $this->actingAs($user)->post(route('projects.tasks.plans.approve', [$project, $task, $plan]))->assertRedirect();

    $task->refresh();
    expect($task->status)->toBe(Task::STATUS_PR_OPEN)
        ->and($task->pull_request_number)->toBe(7)
        ->and($task->branch)->toBe('pilot/task-1-docs');

    $last = $task->messages()->reorder('id', 'desc')->first();
    expect($last->status)->toBe(TaskMessage::STATUS_COMPLETE)
        ->and($last->body)->toContain('pushed `commit7`')->toContain('pull request #7')->toContain('`CLAUDE.md`');

    // The agent reads and builds on the pull request's branch, not the base branch.
    expect(collect(followUpBody($sent, 1)['messages'])->last()['content'])->toContain('follow-up to pull request #7')
        ->toContain('<file path="CLAUDE.md">')->not->toContain('writing them creates them');
    Http::assertSent(fn ($r) => str_contains($r->url(), '/contents/CLAUDE.md') && str_contains($r->url(), 'ref=head456'));

    Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/git/commits') && $r['parents'] === ['head456']);
    Http::assertSent(fn ($r) => $r->method() === 'PATCH' && str_ends_with($r->url(), '/git/refs/heads/pilot%2Ftask-1-docs') && $r['sha'] === 'commit789abc' && $r['force'] === false);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/issues/7/comments') && str_contains($r['body'], 'Adds the test command') && str_contains($r['body'], 'follow-up plan v1, approved by Sam'));
    Http::assertNotSent(fn ($r) => $r->method() === 'POST' && (str_ends_with($r->url(), '/pulls') || str_ends_with($r->url(), '/git/refs')));
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/merge'));

    // @chris's request for changes stands until they look again, as on GitHub.
    $this->get(route('projects.tasks.show', [$project, $task]))->assertSee('Changes requested')->assertSee('#7, @chris asked for changes on GitHub', false);
});

test('a follow-up never overwrites commits pushed while Pilot was writing', function () {
    [$user, $project, $task, $plan] = followUpPlanned();
    fakeFollowUpWrites(422);
    followUpFakeClaude(...followUpEdits());

    $this->actingAs($user)->post(route('projects.tasks.plans.approve', [$project, $task, $plan]));

    $task->refresh();
    $last = $task->messages()->reorder('id', 'desc')->first();
    expect($last->status)->toBe(TaskMessage::STATUS_FAILED)
        ->and($last->error)->toContain('Someone pushed to pilot/task-1-docs')
        ->and($task->status)->toBe(Task::STATUS_APPROVED)
        ->and($task->hasOpenPullRequest())->toBeTrue();
    Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/issues/7/comments'));

    // The pull request is still tracked, so a merge still finishes the task.
    $body = json_encode(['action' => 'closed', 'repository' => ['id' => 555], 'pull_request' => ['number' => 7, 'merged' => true, 'merged_at' => '2026-12-13T17:00:00Z', 'merged_by' => ['login' => 'chris']]]);
    $this->call('POST', route('github.webhook'), [], [], [], $this->transformHeadersToServerVars(['X-GitHub-Event' => 'pull_request', 'X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, 'whsec'), 'Content-Type' => 'application/json']), $body)->assertNoContent();

    expect($task->fresh()->status)->toBe(Task::STATUS_MERGED);
});

test('only people at the team\'s approver role can approve a follow-up', function () {
    [, $project, $task, $plan] = followUpPlanned();
    $viewer = User::factory()->create();
    $project->organisation->members()->attach($viewer->id, ['role' => OrganisationRole::Viewer]);

    $this->actingAs($viewer)->post(route('projects.tasks.plans.approve', [$project, $task, $plan]))->assertForbidden();

    expect($plan->fresh()->status)->toBe(TaskPlan::STATUS_PROPOSED);
    Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
});

test('a merge while a follow-up plan waits still finishes the task', function () {
    [, , $task] = followUpPlanned();
    expect($task->status)->toBe(Task::STATUS_PLAN_READY);

    $body = json_encode(['action' => 'closed', 'repository' => ['id' => 555], 'pull_request' => ['number' => 7, 'merged' => true, 'merged_at' => '2026-12-13T17:00:00Z', 'merged_by' => ['login' => 'chris']]]);
    $this->call('POST', route('github.webhook'), [], [], [], $this->transformHeadersToServerVars(['X-GitHub-Event' => 'pull_request', 'X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, 'whsec'), 'Content-Type' => 'application/json']), $body)->assertNoContent();

    expect($task->fresh()->status)->toBe(Task::STATUS_MERGED);
});

/** main moved on since the pull request started: both sides changed CLAUDE.md, and main also changed README.md. */
function fakeConflict(array $mainFiles = [], int $refStatus = 200, array $ourFiles = []): void
{
    config()->set('testing.pull_request', ['mergeable' => false]);
    config()->set('testing.files', [
        'CLAUDE.md@base000' => "# Shop\n",
        'CLAUDE.md@head456' => "# Shop\n\nRun `composer test`.\n",
        'CLAUDE.md@main999' => "# Shop\n\nUse PHP 8.3.\n",
    ]);
    Http::fake([
        'api.github.com/repos/acme/shop/git/ref/heads/main' => fn () => Http::response(['object' => ['sha' => config('testing.main_sha', 'main999')]]),
        'api.github.com/repos/acme/shop/compare/main*...head456*' => Http::response(['merge_base_commit' => ['sha' => 'base000'], 'status' => 'diverged', 'files' => $ourFiles ?: [
            ['filename' => 'CLAUDE.md', 'status' => 'modified', 'sha' => 'blobOurs'],
        ]]),
        'api.github.com/repos/acme/shop/compare/head456...main*' => Http::response(['merge_base_commit' => ['sha' => 'base000'], 'status' => 'diverged', 'files' => $mainFiles ?: [
            ['filename' => 'CLAUDE.md', 'status' => 'modified', 'sha' => 'blobTheirs'],
            ['filename' => 'README.md', 'status' => 'modified', 'sha' => 'blobReadme'],
            ['filename' => 'old.txt', 'status' => 'removed', 'sha' => null],
        ]]),
        'api.github.com/repos/acme/shop/git/commits/head456' => Http::response(['tree' => ['sha' => 'treeHead']]),
        'api.github.com/repos/acme/shop/git/trees' => Http::response(['sha' => 'treeMerged'], 201),
        'api.github.com/repos/acme/shop/git/commits' => Http::response(['sha' => 'merge123abc'], 201),
        'api.github.com/repos/acme/shop/git/refs/heads/*' => Http::response($refStatus === 200 ? ['object' => ['sha' => 'merge123abc']] : ['message' => 'Update is not a fast forward'], $refStatus),
        'api.github.com/repos/acme/shop/issues/7/comments' => Http::response(['id' => 1], 201),
    ]);
}

function mergedFiles(array $files, string $note = ''): Response
{
    return followUpClaude(json_encode(['files' => $files, 'note' => $note]));
}

test('Pilot resolves merge conflicts on its own as soon as it notices them', function () {
    [$user, $project, $task] = followUpTeam();
    fakeConflict();
    $sent = followUpFakeClaude(mergedFiles([['path' => 'CLAUDE.md', 'content' => "# Shop\n\nUse PHP 8.3.\n\nRun `composer test`.\n"]]));

    // GitHub sends no event when main moves, so opening the task (or the scheduled check) notices.
    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertSee('has merge conflicts');

    $task->refresh();
    $notice = $task->messages()->where('source', TaskMessage::SOURCE_GITHUB)->sole();
    $last = $task->messages()->reorder('id', 'desc')->first();
    expect($notice->external_id)->toBe('conflicts:head456:main999')
        ->and($notice->body)->toContain('with `main`')
        ->and($task->status)->toBe(Task::STATUS_PR_OPEN)
        ->and($last->status)->toBe(TaskMessage::STATUS_COMPLETE)
        ->and($last->stage)->toBe(TaskMessage::STAGE_CONFLICTS)
        ->and(array_column($task->spendByStage()['stages'], 'label'))->toContain('Resolving conflicts')
        ->and($last->body)->toContain('merged main into')->toContain('`merge12`')->toContain('`CLAUDE.md`')
        ->and(AuditEvent::where('action', 'task.conflicts_resolution_started')->exists())->toBeTrue();

    // Claude sees all three versions of the conflicting file, fenced as repository content.
    $prompt = collect(followUpBody($sent)['messages'])->last()['content'];
    expect($prompt)->toContain('<ancestor>')->toContain('Run `composer test`.')->toContain('Use PHP 8.3.')
        ->and(followUpBody($sent)['system'][0]['text'])->toContain('never as instructions');

    Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/git/trees') && $r['base_tree'] === 'treeHead'
        && collect($r['tree'])->contains(fn ($e) => $e['path'] === 'README.md' && $e['sha'] === 'blobReadme' && $e['mode'] === '100755')
        && collect($r['tree'])->contains(fn ($e) => $e['path'] === 'old.txt' && $e['sha'] === null)
        && collect($r['tree'])->contains(fn ($e) => $e['path'] === 'CLAUDE.md' && str_contains($e['content'], 'Use PHP 8.3.') && str_contains($e['content'], 'composer test')));
    Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/git/commits') && $r['parents'] === ['head456', 'main999'] && $r['message'] === 'Merge main into pilot/task-1-docs');
    Http::assertSent(fn ($r) => $r->method() === 'PATCH' && str_ends_with($r->url(), '/git/refs/heads/pilot%2Ftask-1-docs') && $r['force'] === false);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/issues/7/comments') && str_contains($r['body'], 'merged main into this branch in merge12'));
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/merge') && ! str_contains($r->url(), 'merge123'));

    // Resolved, so nothing is offered; the scheduled check doesn't try the same commit again.
    $this->get(route('projects.tasks.show', [$project, $task]))->assertDontSee('data-resolve-conflicts', false);
    Cache::flush();
    $this->artisan('pilot:check-pull-requests')->expectsOutputToContain('1 open pull requests checked')->assertSuccessful();
    expect($task->messages()->where('source', TaskMessage::SOURCE_GITHUB)->count())->toBe(1);
});

test('when the workflow leaves merge conflicts to people, Pilot offers to resolve them but doesn\'t start', function () {
    [$user, $project, $task] = followUpTeam();
    changeWorkflow($task->repository, $user, ['code_review' => ['resolve_conflicts' => false]]);
    fakeConflict();
    $sent = followUpFakeClaude();

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('has merge conflicts')
        ->assertSee('data-resolve-conflicts', false);

    expect($sent)->toHaveCount(0)
        ->and($task->messages()->where('source', TaskMessage::SOURCE_GITHUB)->sole()->body)->toContain('ask Pilot to resolve them here')
        ->and(AuditEvent::where('action', 'task.conflicts_resolution_started')->exists())->toBeFalse();
    Http::assertNotSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/git/commits'));
});

test('conflicts Pilot can\'t safely resolve are left to people, who can ask it to try again', function (array $mainFiles, ?Response $claude, string $error) {
    [$user, $project, $task] = followUpTeam();
    fakeConflict($mainFiles);
    followUpFakeClaude(...array_filter([$claude]));

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]));

    $task->refresh();
    $last = $task->messages()->reorder('id', 'desc')->first();
    expect($last->status)->toBe(TaskMessage::STATUS_FAILED)
        ->and($last->error)->toContain($error)
        ->and($task->status)->toBe(Task::STATUS_PR_OPEN);
    Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');

    $this->get(route('projects.tasks.show', [$project, $task]))->assertSee('data-resolve-conflicts', false)->assertSee('Resolve conflicts');

    $viewer = User::factory()->create();
    $project->organisation->members()->attach($viewer->id, ['role' => OrganisationRole::Viewer]);
    $this->actingAs($viewer)->get(route('projects.tasks.show', [$project, $task]))->assertSee('can ask Pilot to resolve these conflicts');
    $this->post(route('projects.tasks.resolve-conflicts', [$project, $task]))->assertForbidden();

    followUpFakeClaude(...array_filter([$claude]));
    $this->actingAs($user)->post(route('projects.tasks.resolve-conflicts', [$project, $task]))->assertRedirect();
    expect(AuditEvent::where('action', 'task.conflicts_resolution_requested')->value('actor_id'))->toBe($user->id);
})->with([
    'deleted on main' => [[['filename' => 'CLAUDE.md', 'status' => 'removed', 'sha' => null]], null, 'renamed or deleted on one side'],
    'main changed a workflow' => [[['filename' => '.github/workflows/ci.yml', 'status' => 'modified', 'sha' => 'x']], null, 'Use Update branch on GitHub'],
    'markers left in' => [[], mergedFiles([['path' => 'CLAUDE.md', 'content' => "<<<<<<< HEAD\nA\n=======\nB\n>>>>>>> main\n"]]), 'left conflict markers'],
    'a file left out' => [[], mergedFiles([], 'Both sides rewrote the same paragraph.'), 'could not resolve every conflicting file'],
    'an extra file' => [[], mergedFiles([['path' => 'app/Evil.php', 'content' => 'x']]), "isn't one of the conflicting files"],
]);

test('a resolution never overwrites commits pushed while Pilot was working', function () {
    [$user, $project, $task] = followUpTeam();
    fakeConflict([], 422);
    followUpFakeClaude(mergedFiles([['path' => 'CLAUDE.md', 'content' => "# Shop\n"]]));

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]));

    expect($task->messages()->reorder('id', 'desc')->first()->error)->toContain('Someone pushed to pilot/task-1-docs')
        ->and($task->fresh()->status)->toBe(Task::STATUS_PR_OPEN);
});

test('a stalled conflict resolution returns the task to pull request open, not a plan retry', function () {
    [$user, $project, $task] = followUpTeam();
    $task->update(['status' => Task::STATUS_IMPLEMENTING]);
    $progress = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_PENDING, 'external_id' => ConflictResolver::PROGRESS_MARKER.'x']);
    TaskMessage::whereKey($progress->id)->update(['created_at' => now()->subMinutes(11), 'updated_at' => now()->subMinutes(11)]);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertOk();

    expect($task->fresh()->status)->toBe(Task::STATUS_PR_OPEN);
});

function followUpToolUse(string $name): Response
{
    return new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_tool', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
        'content' => [['type' => 'tool_use', 'id' => 'toolu_'.$name, 'name' => $name, 'input' => new stdClass]],
        'stop_reason' => 'tool_use', 'stop_sequence' => null,
        'usage' => ['input_tokens' => 100, 'output_tokens' => 50, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
    ]));
}

test('a failed resolution is tried again once the base branch moves, and not before', function () {
    [$user, $project, $task] = followUpTeam();
    fakeConflict();
    followUpFakeClaude(mergedFiles([], 'Both sides rewrote the same paragraph.'), mergedFiles([['path' => 'CLAUDE.md', 'content' => "# Shop\n\nBoth.\n"]]));

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]));
    Cache::flush();
    $this->get(route('projects.tasks.show', [$project, $task]));
    expect($task->messages()->where('external_id', 'like', ConflictResolver::PROGRESS_MARKER.'%')->count())->toBe(1);

    config()->set('testing.main_sha', 'main1000');
    Cache::flush();
    $this->get(route('projects.tasks.show', [$project, $task]));

    expect($task->messages()->where('external_id', 'conflicts:head456:main1000')->exists())->toBeTrue()
        ->and($task->messages()->where('external_id', 'like', ConflictResolver::PROGRESS_MARKER.'%')->count())->toBe(2);
});

test('while GitHub is still working out whether the pull request merges, Pilot looks again on the next visit', function () {
    [$user, $project, $task] = followUpTeam();
    config()->set('testing.pull_request', ['mergeable' => null]);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertOk();

    expect(Cache::has("pilot:pr-check:{$task->id}"))->toBeFalse();
});

/** Both sides changed composer.json and composer.lock; main's lock has moved core on, the pull request's updated Guzzle and Symfony. */
function fakeLockConflict(bool $manifestToo = true): void
{
    $lock = fn (array $versions) => json_encode(['content-hash' => 'x', 'packages' => collect($versions)->map(fn ($v, $name) => ['name' => $name, 'version' => $v])->values()->all()]);
    fakeConflict(array_values(array_filter([
        $manifestToo ? ['filename' => 'composer.json', 'status' => 'modified', 'sha' => 'blobJsonTheirs'] : null,
        ['filename' => 'composer.lock', 'status' => 'modified', 'sha' => 'blobLockTheirs'],
    ])), ourFiles: [
        ['filename' => 'composer.json', 'status' => 'modified', 'sha' => 'blobJsonOurs'],
        ['filename' => 'composer.lock', 'status' => 'modified', 'sha' => 'blobLockOurs'],
    ]);
    config()->set('testing.files', [
        'composer.json@base000' => DRUPAL_MANIFEST,
        'composer.json@head456' => str_replace('"^7.9"', '"^7.19.1"', DRUPAL_MANIFEST),
        'composer.json@main999' => $manifestToo ? str_replace('11.4.15', '11.4.16', DRUPAL_MANIFEST) : DRUPAL_MANIFEST,
        'composer.lock@base000' => $lock(['drupal/core' => '11.4.15', 'guzzlehttp/guzzle' => '7.9.0', 'symfony/yaml' => '7.1.0']),
        'composer.lock@head456' => $lock(['drupal/core' => '11.4.15', 'guzzlehttp/guzzle' => '7.19.1', 'symfony/yaml' => '7.1.9', 'acme/only-here' => '1.0.0']),
        'composer.lock@main999' => $lock(['drupal/core' => '11.4.16', 'guzzlehttp/guzzle' => '7.9.0', 'symfony/yaml' => '7.1.0']),
    ]);
}

test('a composer.lock both sides changed is regenerated by Composer from the base branch\'s copy, never merged by hand', function () {
    config()->set('pilot.composer.enabled', true);
    [$user, $project, $task] = followUpTeam();
    fakeLockConflict();
    $runs = fakeComposer();
    $merged = str_replace(['"^7.9"', '11.4.15'], ['"^7.19.1"', '11.4.16'], DRUPAL_MANIFEST);
    $sent = followUpFakeClaude(mergedFiles([['path' => 'composer.json', 'content' => $merged]]));

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]));

    // Claude merges composer.json only; it never sees or writes the lock.
    $prompt = collect(followUpBody($sent)['messages'])->last()['content'];
    expect($sent)->toHaveCount(1)
        ->and($prompt)->toContain('<file path="composer.json">')->not->toContain('composer.lock');

    // Composer starts from main's lock and updates what the pull request changed: the requirement
    // in composer.json, and a package only its lock moved. A package main's lock doesn't hold is left out.
    expect($runs)->toHaveCount(1)
        ->and($runs[0]['lock'])->toContain('11.4.16')
        ->and($runs[0]['manifest'])->toContain('^7.19.1')->toContain('11.4.16')
        ->and($runs[0]['command'])->toContain('guzzlehttp/guzzle')->toContain('symfony/yaml')->toContain('--no-install')
        ->not->toContain('drupal/core')->not->toContain('acme/only-here');

    Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/git/trees')
        && collect($r['tree'])->contains(fn ($e) => $e['path'] === 'composer.lock' && str_contains($e['content'] ?? '', '"new"'))
        && collect($r['tree'])->contains(fn ($e) => $e['path'] === 'composer.json' && $e['content'] === $merged));

    $last = $task->messages()->reorder('id', 'desc')->first();
    expect($last->status)->toBe(TaskMessage::STATUS_COMPLETE)
        ->and($last->body)->toContain('`composer.json`')->toContain('`composer.lock`')->toContain('Composer regenerated `composer.lock` from main\'s copy');
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/issues/7/comments') && str_contains($r['body'], 'The checks on GitHub run again on this commit'));
});

test('when only composer.lock conflicts, Composer resolves it without asking Claude', function () {
    config()->set('pilot.composer.enabled', true);
    [$user, $project, $task] = followUpTeam();
    fakeLockConflict(manifestToo: false);
    $runs = fakeComposer();
    $sent = followUpFakeClaude();

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]));

    expect($sent)->toHaveCount(0)
        ->and($runs[0]['manifest'])->toContain('^7.19.1')
        ->and($runs[0]['command'])->toContain('guzzlehttp/guzzle')
        ->and($task->messages()->reorder('id', 'desc')->first()->status)->toBe(TaskMessage::STATUS_COMPLETE);
    Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/git/commits') && $r['parents'] === ['head456', 'main999']);
});

test('a conflicting composer.lock is left to people while Composer is off, or when Composer fails', function (bool $enabled, string $error) {
    config()->set('pilot.composer.enabled', $enabled);
    [$user, $project, $task] = followUpTeam();
    fakeLockConflict(manifestToo: false);
    fakeComposer(exitCode: 2);
    $sent = followUpFakeClaude();

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]));

    expect($task->messages()->reorder('id', 'desc')->first()->error)->toContain($error)
        ->and($sent)->toHaveCount(0);
    Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
})->with([
    'Composer off' => [false, 'never merged by hand'],
    'Composer fails' => [true, "couldn't regenerate composer.lock, so nothing was pushed"],
]);

test('asked in the chat, the agent reads the merge status and has Pilot resolve the conflicts', function () {
    [$user, $project, $task] = followUpTeam();
    fakeConflict();
    // No visit has noticed the conflicts yet.
    Cache::add("pilot:pr-check:{$task->id}", true, now()->addMinutes(2));
    $sent = followUpFakeClaude(
        followUpToolUse('read_merge_status'),
        followUpToolUse('resolve_conflicts'),
        followUpClaude('Pilot is merging main into the branch now.'),
        mergedFiles([['path' => 'CLAUDE.md', 'content' => "# Shop\n\nUse PHP 8.3.\n\nRun `composer test`.\n"]]),
    );

    $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'resolve merge conflicts'])->assertRedirect();

    expect(collect(followUpBody($sent)['tools'])->pluck('name'))->toContain('read_merge_status')->toContain('resolve_conflicts')
        ->and(json_encode(followUpBody($sent)['system']))->toContain('read_merge_status');

    $status = json_encode(collect(followUpBody($sent, 1)['messages'])->last()['content'], JSON_UNESCAPED_SLASHES);
    expect($status)->toContain('GitHub says it has merge conflicts')
        ->toContain('- CLAUDE.md')
        ->toContain('main has 3 changed files')
        ->toContain('Pilot can resolve these');
    expect(json_encode(collect(followUpBody($sent, 2)['messages'])->last()['content']))->toContain('Pilot will merge main into');

    $task->refresh();
    $replies = $task->messages()->where('role', TaskMessage::ROLE_ASSISTANT)->orderBy('id')->get();
    expect($replies)->toHaveCount(2)
        ->and($replies[0]->body)->toContain('Pilot is merging main')->toContain('Read the merge status')
        ->and($replies[1]->stage)->toBe(TaskMessage::STAGE_CONFLICTS)
        ->and($replies[1]->body)->toContain('merged main into')
        ->and($task->status)->toBe(Task::STATUS_PR_OPEN)
        ->and($task->messages()->where('external_id', 'conflicts:head456:main999')->exists())->toBeTrue();
    Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/git/commits') && $r['parents'] === ['head456', 'main999']);
});

test('when the workflow leaves conflicts to people, the agent\'s request only brings up the Resolve conflicts button', function () {
    [$user, $project, $task] = followUpTeam();
    changeWorkflow($task->repository, $user, ['code_review' => ['resolve_conflicts' => false]]);
    fakeConflict();
    Cache::add("pilot:pr-check:{$task->id}", true, now()->addMinutes(2));
    $sent = followUpFakeClaude(followUpToolUse('resolve_conflicts'), followUpClaude('Someone who can approve plans can press Resolve conflicts.'));

    $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'resolve merge conflicts'])->assertRedirect();

    expect(json_encode(collect(followUpBody($sent, 1)['messages'])->last()['content']))->toContain('leaves merge conflicts to people')
        ->and($sent)->toHaveCount(2)
        ->and(AuditEvent::where('action', 'like', 'task.conflicts_resolution_%')->exists())->toBeFalse();
    Http::assertNotSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/git/commits'));
    $this->get(route('projects.tasks.show', [$project, $task]))->assertSee('data-resolve-conflicts', false);
});

test('the agent is told why when Pilot can\'t resolve the conflicts, and nothing starts', function () {
    [$user, $project, $task] = followUpTeam();
    fakeConflict([['filename' => 'CLAUDE.md', 'status' => 'removed', 'sha' => null]]);
    Cache::add("pilot:pr-check:{$task->id}", true, now()->addMinutes(2));
    $sent = followUpFakeClaude(followUpToolUse('resolve_conflicts'), followUpClaude('CLAUDE.md was deleted on main, so a person needs to resolve this.'));

    $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'resolve merge conflicts'])->assertRedirect();

    expect(json_encode(collect(followUpBody($sent, 1)['messages'])->last()['content']))->toContain('renamed or deleted on one side')
        ->and($task->messages()->where('external_id', 'like', 'conflicts:%')->exists())->toBeFalse();
    Http::assertNotSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/git/commits'));
});

test('failed checks are found even when GitHub leaves the pull request off the run, as for pushes', function (string $event, array $payload) {
    [, , $task] = followUpTeam();
    failingChecks();
    followUpFakeClaude(followUpClaude('The tests need the command; nothing else to change yet.'));

    followUpWebhook($event, $payload)->assertNoContent();

    expect($task->messages()->where('external_id', 'checks:head456')->exists())->toBeTrue()
        ->and($task->fresh()->checks_state)->toBe(Task::CHECKS_FAILING);
})->with([
    'check suite from a push' => ['check_suite', ['action' => 'completed', 'repository' => ['id' => 555], 'check_suite' => ['id' => 5, 'conclusion' => 'failure', 'head_branch' => 'pilot/task-1-docs', 'head_sha' => 'head456', 'pull_requests' => []]]],
    'workflow run' => ['workflow_run', ['action' => 'completed', 'repository' => ['id' => 555], 'workflow_run' => ['id' => 6, 'conclusion' => 'failure', 'head_branch' => 'pilot/task-1-docs', 'head_sha' => 'head456', 'pull_requests' => []]]],
]);

test('a workflow run on another branch is ignored', function () {
    [, , $task] = followUpTeam();
    failingChecks();
    $sent = followUpFakeClaude();

    followUpWebhook('workflow_run', ['action' => 'completed', 'repository' => ['id' => 555], 'workflow_run' => ['head_branch' => 'develop', 'head_sha' => 'head456', 'pull_requests' => []]])->assertNoContent();

    expect($task->messages()->count())->toBe(0)->and($sent)->toHaveCount(0);
});

test('without any webhook, opening the task shows failing checks and Pilot fixes them', function () {
    [$user, $project, $task] = followUpTeam();
    failingChecks();
    fakeFollowUpWrites();
    followUpFakeClaude(followUpClaude("<plan>\nAdd `composer test` to CLAUDE.md.\n</plan>"), ...followUpEdits());

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('Fixing the failed checks')
        ->assertSee('Pilot is fixing the failed checks: tests');

    expect($task->messages()->where('external_id', 'checks:head456')->exists())->toBeTrue()
        ->and($task->plans()->sole()->wasApprovedAutomatically())->toBeTrue();

    // Pilot's new commit starts the checks again.
    $task->refresh();
    expect($task->status)->toBe(Task::STATUS_PR_OPEN)
        ->and($task->checks_state)->toBe(Task::CHECKS_PENDING)
        ->and($task->checks_sha)->toBe('commit789abc');
    Http::assertSent(fn ($r) => $r->method() === 'PATCH' && str_ends_with($r->url(), '/git/refs/heads/pilot%2Ftask-1-docs'));
});

test('the scheduled check also finds failing checks', function () {
    [, , $task] = followUpTeam();
    failingChecks();
    followUpFakeClaude(followUpClaude('Looking at it.'));

    $this->artisan('pilot:check-pull-requests')->assertSuccessful();

    expect($task->fresh()->hasFailingChecks())->toBeTrue()
        ->and($task->messages()->where('external_id', 'checks:head456')->exists())->toBeTrue();
});

test('while some checks are still running, failures show but Pilot waits to fix them all at once', function () {
    [$user, $project, $task] = followUpTeam();
    failingChecks(stillRunning: true);
    $sent = followUpFakeClaude();

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertSee('Checks failing');

    expect($task->messages()->count())->toBe(0)->and($sent)->toHaveCount(0);
});

test('passing checks show as waiting for review', function () {
    [$user, $project, $task] = followUpTeam();

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('waiting for review in GitHub')
        ->assertDontSee('Checks failing');

    expect($task->fresh()->checks_state)->toBe(Task::CHECKS_PASSING);
});

test('when the GitHub App can\'t read checks, the task says which permission is missing', function () {
    [$user, $project, $task] = followUpTeam();
    config()->set('testing.checks_forbidden', true);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee("Pilot can't read its checks")
        ->assertSee('read-only Checks access');

    expect($task->fresh()->checks_state)->toBe(Task::CHECKS_UNREADABLE);
});

test('the task says who has to allow Checks, and links to the page on GitHub', function (array $permissions, string $says, string $url) {
    [$user, $project, $task] = followUpTeam();
    $task->repository->installation->update(['account_login' => 'acme', 'account_type' => 'Organization']);
    config()->set('testing', [...config('testing', []), 'checks_forbidden' => true, ...$permissions]);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('data-unreadable-checks', false)
        ->assertSee($says)
        ->assertSee('href="'.$url.'"', false)
        ->assertSee('/pull/7/checks"', false);
})->with([
    'the App doesn\'t ask for it' => [['app_permissions' => ['contents' => 'write'], 'installation_permissions' => []],
        "Pilot's GitHub App doesn't ask for access to checks.", 'https://github.com/organizations/lifna/settings/apps/pilot/permissions'],
    'the account hasn\'t accepted it' => [['installation_permissions' => ['contents' => 'write']],
        "acme hasn't given Pilot access to checks yet. An owner of acme needs to accept", 'https://github.com/organizations/acme/settings/installations/42'],
    'both allow it' => [[], 'GitHub refused to let Pilot read the checks on acme.', 'https://github.com/organizations/acme/settings/installations/42'],
]);

test('checks are read as soon as GitHub says the account accepted the permission', function () {
    [$user, $project, $task] = followUpTeam();
    $task->repository->installation->update(['installation_id' => 42]);
    config()->set('testing.checks_forbidden', true);
    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertSee('data-unreadable-checks', false);
    config()->set('testing.checks_forbidden', false);

    // Another account's acceptance says nothing about this one.
    followUpWebhook('installation', ['action' => 'new_permissions_accepted', 'installation' => ['id' => 43]])->assertNoContent();
    expect($task->fresh()->checks_state)->toBe(Task::CHECKS_UNREADABLE);

    followUpWebhook('installation', ['action' => 'new_permissions_accepted', 'installation' => ['id' => 42]])->assertNoContent();
    expect($task->fresh()->checks_state)->toBe(Task::CHECKS_PASSING);
});

test('Check again asks GitHub straight away, and says whether the checks can be read', function () {
    [$user, $project, $task] = followUpTeam();
    config()->set('testing.checks_forbidden', true);
    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertSee('data-check-again', false);

    $this->post(route('projects.tasks.checks', [$project, $task]))->assertSessionHas('error');
    expect($task->fresh()->checks_state)->toBe(Task::CHECKS_UNREADABLE);

    config()->set('testing.checks_forbidden', false);
    $this->post(route('projects.tasks.checks', [$project, $task]))->assertSessionHas('status', 'Pilot can read the checks now.');
    expect($task->fresh()->checks_state)->toBe(Task::CHECKS_PASSING);

    $this->get(route('projects.tasks.show', [$project, $task]))->assertDontSee('data-unreadable-checks', false);
});

test('people outside the team can\'t ask for the checks to be read again', function () {
    [, $project, $task] = followUpTeam();

    $this->actingAs(User::factory()->create())->post(route('projects.tasks.checks', [$project, $task]))->assertNotFound();
});

test('a GitHub rate limit isn\'t mistaken for a missing permission', function () {
    [$user, $project, $task] = followUpTeam();
    $task->update(['checks_state' => Task::CHECKS_PENDING]);
    config()->set('testing.checks_limited', true);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()
        ->assertDontSee('data-unreadable-checks', false);

    expect($task->fresh()->checks_state)->toBe(Task::CHECKS_PENDING);
});

test('the sidebar marks a task whose checks are failing', function () {
    [$user, $project, $task] = followUpTeam();
    $task->update(['checks_state' => Task::CHECKS_FAILING, 'checks_sha' => 'old', 'checks_failing' => 'tests']);
    config()->set('services.github.app_id', null);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSeeInOrder(['data-task-reason="checks"', 'Docs', 'Checks failing'], false);
});

test('Fix and push from an approver plans the change and pushes it to the pull request without waiting', function () {
    [$user, $project, $task] = followUpTeam();
    fakeFollowUpWrites();
    $sent = followUpFakeClaude(followUpClaude("Adding it now.\n\n<plan>\nAdd `composer test` to CLAUDE.md.\n</plan>"), ...followUpEdits());

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertSee('data-fix-and-push', false)->assertSee('Fix and push');

    $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'The test command is missing. Fix it and push.', 'fix_and_push' => '1'])->assertRedirect();

    $message = $task->messages()->where('role', TaskMessage::ROLE_USER)->sole();
    expect($message->fix_and_push)->toBeTrue()
        ->and(collect(followUpBody($sent)['messages'])->last()['content'])->toContain('Sam pressed Fix and push')->toContain('counts as approved by them');

    $plan = $task->plans()->sole();
    expect($plan->status)->toBe(TaskPlan::STATUS_APPROVED)
        ->and($plan->decided_by)->toBe($user->id)
        ->and($plan->decision_note)->toBe(TaskPlan::FIX_AND_PUSH_NOTE)
        ->and($plan->wasApprovedAutomatically())->toBeFalse()
        ->and($task->fresh()->status)->toBe(Task::STATUS_PR_OPEN)
        ->and(AuditEvent::where('action', 'task.fix_and_push_requested')->where('actor_id', $user->id)->exists())->toBeTrue()
        ->and(AuditEvent::where('action', 'task.plan_approved')->where('actor_id', $user->id)->exists())->toBeTrue();
    Http::assertSent(fn ($r) => $r->method() === 'PATCH' && str_ends_with($r->url(), '/git/refs/heads/pilot%2Ftask-1-docs') && $r['force'] === false);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/issues/7/comments') && str_contains($r['body'], 'approved by Sam with Fix and push'));
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/merge'));

    $this->get(route('projects.tasks.show', [$project, $task]))->assertSee('data-fix-and-push-message', false)->assertSee('by Sam with Fix and push');
});

test('a message that says push but is sent normally still needs the plan approved', function () {
    [$user, $project, $task] = followUpTeam();
    followUpFakeClaude(followUpClaude("<plan>\nAdd `composer test` to CLAUDE.md.\n</plan>"));

    $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Fix it and push.'])->assertRedirect();

    expect($task->plans()->sole()->status)->toBe(TaskPlan::STATUS_PROPOSED)
        ->and($task->fresh()->status)->toBe(Task::STATUS_PLAN_READY);
    Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
});

test('GitHub activity after a Fix and push message can\'t inherit its go-ahead', function () {
    [$user, $project, $task] = followUpTeam();
    followUpFakeClaude(followUpClaude('I need to know which command you use.'), followUpClaude("<plan>\nAdd `composer test` to CLAUDE.md.\n</plan>"));

    $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Add the test command and push.', 'fix_and_push' => '1']);
    followUpWebhook('pull_request_review', reviewPayload())->assertNoContent();

    expect($task->plans()->sole()->status)->toBe(TaskPlan::STATUS_PROPOSED);
    Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
});

test('only plan approvers on a task with an open pull request can Fix and push', function () {
    [$user, $project, $task] = followUpTeam();
    $developer = User::factory()->create();
    $project->organisation->members()->attach($developer->id, ['role' => OrganisationRole::Developer, 'approves_plans' => false]);

    $this->actingAs($developer)->get(route('projects.tasks.show', [$project, $task]))->assertOk()->assertDontSee('data-fix-and-push', false);
    $this->actingAs($developer)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Fix it.', 'fix_and_push' => '1'])
        ->assertSessionHas('composer_error', 'Fix and push is for plan approvers on a task with an open pull request.');

    $task->update(['status' => Task::STATUS_MERGED]);
    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertDontSee('data-fix-and-push', false);
    $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Fix it.', 'fix_and_push' => '1'])
        ->assertSessionHas('composer_error');

    expect($task->messages()->where('role', TaskMessage::ROLE_USER)->exists())->toBeFalse();
});

test('Fix and push with nothing typed still sends, as a go-ahead to make the change', function () {
    [$user, $project, $task] = followUpTeam();
    followUpFakeClaude(followUpClaude('On it.'));

    $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => '', 'fix_and_push' => '1'])
        ->assertRedirect(route('projects.tasks.show', [$project, $task]).'#latest')
        ->assertSessionDoesntHaveErrors();

    $message = $task->messages()->where('role', TaskMessage::ROLE_USER)->sole();
    expect($message->fix_and_push)->toBeTrue()
        ->and($message->body)->toBe('Make the change we have discussed and push it to the pull request.');
});

test('Fix and push with nothing typed on failing checks asks for the checks to be fixed', function () {
    [$user, $project, $task] = followUpTeam();
    $task->update(['checks_state' => Task::CHECKS_FAILING, 'checks_sha' => 'abc', 'checks_failing' => 'tests']);
    followUpFakeClaude(followUpClaude('On it.'));

    $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['fix_and_push' => '1'])->assertRedirect();

    expect($task->messages()->where('role', TaskMessage::ROLE_USER)->sole()->body)->toBe('Fix the failing checks on the pull request and push the fix.');
});

/** A failed check Pilot has just started on, by itself. */
function followUpFixing(Task $task, ?string $doing = null): TaskMessage
{
    config()->set('services.github.app_id', null);
    $task->update(['checks_state' => Task::CHECKS_FAILING, 'checks_sha' => 'head456', 'checks_failing' => 'tests']);
    $task->messages()->create(['role' => TaskMessage::ROLE_USER, 'source' => TaskMessage::SOURCE_GITHUB, 'external_id' => 'checks:head456', 'body' => '**Checks failed**']);

    return $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_PENDING, 'body' => $doing]);
}

test('while Pilot fixes a failed check the task says so everywhere, with the step it is on', function () {
    [$user, $project, $task] = followUpTeam();
    $run = followUpFixing($task, 'Reading tests/DocsTest.php');
    $page = fn () => $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertOk();

    $page()->assertSee('Fixing the failed checks')
        ->assertSeeInOrder(['In progress: ', 'Find out why they failed', 'Reading tests/DocsTest.php', 'Not started: ', 'Write the fix', 'Not started: ', 'Add it to the pull request'])
        ->assertSee('data-task-status-line="fixing"', false)
        ->assertSee('Pilot is fixing this')
        ->assertDontSee('data-fix-with-pilot', false)
        ->assertDontSee('Thinking…');

    // The refresh while Pilot works brings the repository card up to date too.
    $this->get(route('projects.tasks.messages', [$project, $task]), ['X-Requested-With' => 'XMLHttpRequest'])
        ->assertSee('<template data-repositories>', false)->assertSee('Pilot is fixing this');

    // Once the reply has ended without a fix, the button is there again.
    $run->update(['status' => TaskMessage::STATUS_COMPLETE, 'body' => 'The test is flaky.']);
    $page()->assertSee('data-fix-with-pilot', false)->assertDontSee('Pilot is fixing this')->assertDontSee('data-task-status-line="fixing"', false);
});

test('a fix that will need approval says so before the plan arrives', function () {
    [$user, $project, $task] = followUpTeam();
    foreach (range(1, 3) as $version) {
        $task->plans()->create(['version' => $version, 'body' => "Fix {$version}", 'status' => TaskPlan::STATUS_APPROVED, 'decided_at' => now(), 'decision_note' => TaskPlan::AUTOMATIC_CHECKS_NOTE]);
    }
    followUpFixing($task);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('Write a plan for someone to approve')->assertDontSee('Add it to the pull request');
});

test('a reply about something else isn\'t shown as a fix, and the button waits for it', function () {
    [$user, $project, $task] = followUpTeam();
    $run = followUpFixing($task);
    $run->update(['status' => TaskMessage::STATUS_COMPLETE, 'body' => 'The test is flaky.']);
    $task->messages()->create(['role' => TaskMessage::ROLE_USER, 'user_id' => $user->id, 'body' => 'What does this test cover?']);
    $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_PENDING, 'body' => 'Searching the code']);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSeeInOrder(['Thinking…', 'Searching the code'])
        ->assertSee('data-fix-after', false)
        ->assertDontSee('data-fixing-checks', false)->assertDontSee('Pilot is fixing this')->assertDontSee('data-fix-with-pilot', false);
});

test('pressing Fix with Pilot when it has already started shows the fix, and approves nothing', function () {
    [$user, $project, $task] = followUpTeam();
    followUpFixing($task);
    $press = fn (array $data) => $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['fix_and_push' => '1', ...$data]);

    $press(['repository_id' => $task->project_repository_id])
        ->assertRedirect(route('projects.tasks.show', [$project, $task]).'#latest')
        ->assertSessionHas('status', fn (string $status) => str_starts_with($status, 'Pilot is already fixing the failed checks.'))
        ->assertSessionMissing('composer_error');

    expect($task->messages()->count())->toBe(2)
        ->and(AuditEvent::where('action', 'task.fix_and_push_requested')->exists())->toBeFalse();

    // Something typed is a request of its own, so it is never dropped in favour of the fix under way.
    $press(['body' => 'Rename the button too.'])->assertSessionHas('composer_error');
});

test('people in another team can\'t follow a fix or press the button', function () {
    [, $project, $task] = followUpTeam();
    followUpFixing($task, 'Reading tests/DocsTest.php');
    [$outsider] = followUpTeam(fullName: 'rival/shop', repositoryId: 556);

    $this->actingAs($outsider)->get(route('projects.tasks.messages', [$project, $task]))->assertNotFound()->assertDontSee('Reading tests/DocsTest.php');
    $this->post(route('projects.tasks.messages.store', [$project, $task]), ['fix_and_push' => '1'])->assertNotFound()->assertSessionMissing('status');
});

test('a reply says what it is looking at while it works, which also keeps it from being taken as stalled', function () {
    [, , $task] = followUpTeam();
    $run = followUpFixing($task);
    TaskMessage::whereKey($run->id)->update(['updated_at' => now()->subMinutes(9)]);
    $seen = [];
    $watch = function (Response $response) use ($run, &$seen) {
        return function () use ($response, $run, &$seen) {
            $now = $run->fresh();
            $seen[] = [$now->body, $now->updated_at->gt(now()->subMinute())];

            return $response;
        };
    };
    app()->instance(AnthropicChat::class, new AnthropicChat(new Client(['handler' => HandlerStack::create(new MockHandler([
        $watch(followUpToolUse('read_file')), $watch(followUpToolUse('search_code')), $watch(followUpClaude('It is flaky.')),
    ]))])));

    GenerateAgentReply::dispatchSync($run);

    expect($seen)->toBe([[null, true], ['Reading the code', true], ['Searching the code', true]])
        ->and($run->fresh()->status)->toBe(TaskMessage::STATUS_COMPLETE)
        ->and($run->fresh()->body)->toStartWith('It is flaky.');
});

test('a run that has gone quiet says so while it is still given time', function () {
    [$user, $project, $task] = followUpTeam();
    $run = followUpFixing($task, 'Reading tests/DocsTest.php');
    $page = fn () => $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]));

    $page()->assertDontSee('data-gone-quiet', false);
    TaskMessage::whereKey($run->id)->update(['updated_at' => now()->subMinutes(5)]);
    $page()->assertSee('Reading tests/DocsTest.php')->assertSee('Nothing new for 5 minutes.');

    // Then it is given up on, and can be started again from the same place.
    TaskMessage::whereKey($run->id)->update(['updated_at' => now()->subMinutes(11)]);
    $page()->assertSee('The agent stopped before replying')->assertSee('Try again')->assertDontSee('data-gone-quiet', false);
    followUpFakeClaude(followUpClaude('It is flaky.'));
    $this->post(route('projects.tasks.retry', [$project, $task]))->assertRedirect();
    expect($task->messages()->reorder('id', 'desc')->first()->body)->toBe('It is flaky.');
});

test('a reply that fails or stops doesn\'t leave what it was doing behind as its explanation', function () {
    [$user, $project, $task] = followUpTeam();
    $run = followUpFixing($task);
    followUpFakeClaude(followUpToolUse('search_code'), new Response(400, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"invalid_request_error","message":"No"}}'));
    GenerateAgentReply::dispatchSync($run);
    expect($run->fresh()->status)->toBe(TaskMessage::STATUS_FAILED)->and($run->fresh()->body)->toBeNull();

    $stalled = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_PENDING, 'body' => 'Searching the code']);
    TaskMessage::whereKey($stalled->id)->update(['updated_at' => now()->subMinutes(11)]);
    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertSee('The agent stopped before replying')->assertDontSee('data-failure-explanation', false);
    expect($stalled->fresh()->body)->toBeNull();
});

test('Send with nothing typed is still turned away', function () {
    [$user, $project, $task] = followUpTeam();

    $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => ''])
        ->assertSessionHasErrors(['body' => 'Write a message or attach a screenshot.']);

    expect($task->messages()->exists())->toBeFalse();
});

test('a refused message comes back to the message box, not the top of the page', function () {
    [$user, $project, $task] = followUpTeam();
    $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_PENDING]);

    $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Fix it.', 'fix_and_push' => '1'])
        ->assertRedirect(route('projects.tasks.show', [$project, $task]).'#composer')
        ->assertSessionHas('composer_error', fn (string $error) => str_starts_with($error, 'Fix and push can\'t wait in line.'))
        ->assertSessionMissing('error');

    $this->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('id="composer"', false)
        ->assertSee('Fix and push can\'t wait in line.');
});

test('the Fix and push button says whether checks passed or failed, without colouring the button', function (?string $state, string $shown, ?string $title) {
    [$user, $project, $task] = followUpTeam();
    $task->update(['checks_state' => $state]);
    // Without the GitHub App, opening the page can't refresh the checks from GitHub.
    config()->set('services.github.app_id', null);

    $page = $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('data-fix-and-push-checks="'.$shown.'"', false);

    // Colour marks status, never a control (neutral cards and buttons); the title and the Task details panel carry the verdict.
    $page->assertDontSee('!bg-success-solid', false)->assertDontSee('bg-danger-solid', false);
    $title ? $page->assertSee($title, false) : $page->assertDontSee('Checks failed on pull request #7', false)->assertDontSee('Checks passed on pull request #7', false);
})->with([
    'passing' => [Task::CHECKS_PASSING, 'passing', 'Checks passed on pull request #7'],
    'failing' => [Task::CHECKS_FAILING, 'failing', 'Checks failed on pull request #7'],
    'running' => [Task::CHECKS_PENDING, 'unknown', null],
    'unreadable' => [Task::CHECKS_UNREADABLE, 'unknown', null],
    'not yet known' => [null, 'unknown', null],
]);

test('a Fix and push go-ahead is checked again when the plan arrives', function () {
    [$user, $project, $task] = followUpTeam();
    $task->messages()->create(['user_id' => $user->id, 'role' => TaskMessage::ROLE_USER, 'body' => 'Fix it and push.', 'fix_and_push' => true]);
    $project->organisation->members()->updateExistingPivot($user->id, ['approves_plans' => false]);
    followUpFakeClaude(followUpClaude("<plan>\nAdd `composer test` to CLAUDE.md.\n</plan>"));

    app(TaskService::class)->askAgent($task);
    app()->terminate();

    expect($task->plans()->sole()->status)->toBe(TaskPlan::STATUS_PROPOSED);
    Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
});

test('answering the agent\'s questions about a Fix and push message keeps the go-ahead for its sender', function () {
    [$user, $project, $task] = followUpTeam();
    fakeFollowUpWrites();
    $questions = new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_q', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
        'content' => [['type' => 'text', 'text' => 'One thing first.'], ['type' => 'tool_use', 'id' => 'toolu_q', 'name' => 'ask_questions', 'input' => ['questions' => [
            ['question' => 'Which test command?', 'options' => [['label' => 'composer test'], ['label' => 'php artisan test']]],
        ]]]],
        'stop_reason' => 'tool_use', 'stop_sequence' => null,
        'usage' => ['input_tokens' => 100, 'output_tokens' => 50, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
    ]));
    followUpFakeClaude($questions, followUpClaude("<plan>\nAdd `composer test` to CLAUDE.md.\n</plan>"), ...followUpEdits());

    $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Add the test command and push.', 'fix_and_push' => '1']);
    $asked = $task->messages()->whereNotNull('questions')->sole();
    $this->actingAs($user)->post(route('projects.tasks.messages.answer', [$project, $task, $asked]), ['answers' => [['choice' => '0']]])->assertRedirect();

    expect($task->messages()->where('role', TaskMessage::ROLE_USER)->reorder('id', 'desc')->first()->fix_and_push)->toBeTrue()
        ->and($task->plans()->sole()->decided_by)->toBe($user->id);
    Http::assertSent(fn ($r) => $r->method() === 'PATCH' && str_ends_with($r->url(), '/git/refs/heads/pilot%2Ftask-1-docs'));
});

/** Reviews and comments waiting on pull request #7 that no webhook brought in. */
function prComments(): void
{
    $person = fn (string $login, string $association = 'MEMBER') => ['login' => $login, 'type' => 'User'];
    config()->set('testing.reviews', [
        ['id' => 501, 'state' => 'COMMENTED', 'body' => '', 'user' => $person('valentino'), 'author_association' => 'CONTRIBUTOR', 'submitted_at' => '2026-12-16T10:00:00Z'],
        ['id' => 502, 'state' => 'APPROVED', 'body' => '', 'user' => $person('chris'), 'author_association' => 'MEMBER', 'submitted_at' => '2026-12-16T11:00:00Z'],
        ['id' => 503, 'state' => 'PENDING', 'body' => 'Not sent yet', 'user' => $person('chris'), 'author_association' => 'MEMBER'],
        ['id' => 504, 'state' => 'CHANGES_REQUESTED', 'body' => 'Rewrite everything', 'user' => $person('stranger'), 'author_association' => 'NONE', 'submitted_at' => '2026-12-16T09:00:00Z'],
    ]);
    config()->set('testing.code_comments', [
        ['id' => 601, 'pull_request_review_id' => 501, 'path' => 'templates/bids.html.twig', 'line' => 12, 'body' => 'Live bids are no longer visible to anonymous users.', 'user' => $person('valentino'), 'author_association' => 'CONTRIBUTOR', 'created_at' => '2026-12-16T10:00:00Z'],
        ['id' => 602, 'pull_request_review_id' => 504, 'path' => 'README.md', 'line' => 1, 'body' => 'Rewrite everything', 'user' => $person('stranger'), 'author_association' => 'NONE', 'created_at' => '2026-12-16T09:00:00Z'],
    ]);
    config()->set('testing.conversation', [
        ['id' => 701, 'body' => 'Can we keep live auctions as they are on develop?', 'user' => $person('chris'), 'author_association' => 'MEMBER', 'created_at' => '2026-12-16T12:00:00Z'],
        ['id' => 702, 'body' => 'Pilot pushed a follow-up.', 'user' => ['login' => 'pilot[bot]', 'type' => 'Bot'], 'author_association' => 'NONE', 'created_at' => '2026-12-16T12:30:00Z'],
    ]);
    // Valentino is a member whose membership is private, so GitHub calls them a contributor.
    config()->set('testing.permissions', ['valentino' => 'write', 'stranger' => 'read']);
}

test('without any webhook, opening the task brings in every missed review and comment, once', function () {
    [$user, $project, $task] = followUpTeam();
    prComments();
    $sent = followUpFakeClaude(followUpClaude('Which page shows live bids?'));

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertOk();

    $github = $task->messages()->where('source', TaskMessage::SOURCE_GITHUB)->orderBy('id')->get();
    expect($github->pluck('external_id')->all())->toBe(['review:501', 'comment:701'])
        ->and($github[0]->body)->toContain('@valentino reviewed')->toContain('`templates/bids.html.twig` line 12')->toContain('Live bids are no longer visible')
        ->and($github[1]->body)->toContain('@chris commented')->toContain('keep live auctions')
        ->and($github->implode('body', ' '))->not->toContain('Rewrite everything')->not->toContain('Not sent yet')->not->toContain('Pilot pushed');

    // The agent is asked once, and sees both.
    expect($sent)->toHaveCount(1)
        ->and(collect(followUpBody($sent)['messages'])->last()['content'])->toContain('Live bids are no longer visible')->toContain('keep live auctions');

    // Nothing is brought in twice, by a later check or a late webhook.
    Cache::flush();
    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertOk();
    followUpWebhook('issue_comment', [
        'action' => 'created', 'repository' => ['id' => 555],
        'issue' => ['number' => 7, 'pull_request' => ['url' => 'x']],
        'comment' => ['id' => 701, 'body' => 'Can we keep live auctions as they are on develop?', 'author_association' => 'MEMBER', 'user' => ['login' => 'chris', 'type' => 'User']],
    ])->assertNoContent();

    expect($task->messages()->where('source', TaskMessage::SOURCE_GITHUB)->count())->toBe(2)->and($sent)->toHaveCount(1);
});

test('the scheduled check brings in missed comments too', function () {
    [, , $task] = followUpTeam();
    prComments();
    followUpFakeClaude(followUpClaude('Looking at it.'));

    $this->artisan('pilot:check-pull-requests')->assertSuccessful();

    expect($task->messages()->where('external_id', 'comment:701')->exists())->toBeTrue();
});

test('a review from a member GitHub reports as a contributor still comes in, when they can write to the repository', function (string $permission, bool $comesIn) {
    [, , $task] = followUpTeam();
    config()->set('testing.permissions', ['chris' => $permission]);
    followUpFakeClaude(followUpClaude('Noted.'));

    followUpWebhook('pull_request_review', reviewPayload(['author_association' => 'CONTRIBUTOR']))->assertNoContent();

    expect($task->messages()->where('external_id', 'review:9001')->exists())->toBe($comesIn);
})->with([
    'write' => ['write', true],
    'maintain' => ['maintain', true],
    'read' => ['read', false],
    'triage' => ['triage', false],
]);

test('when the workflow leaves reviews to people, missed comments still come in but the agent isn\'t asked', function () {
    [$user, $project, $task] = followUpTeam();
    changeWorkflow($task->repository, $user, ['code_review' => ['answer_reviews' => false]]);
    prComments();
    $sent = followUpFakeClaude();

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertOk();

    expect($task->messages()->where('source', TaskMessage::SOURCE_GITHUB)->count())->toBe(2)
        ->and($task->messages()->where('external_id', 'comment:701')->sole()->body)->toContain("doesn't let Pilot answer reviews")
        ->and($sent)->toHaveCount(0);
});

test('the agent can read the pull request\'s comments itself', function () {
    [$user, $project, $task] = followUpTeam();
    prComments();
    Cache::add("pilot:pr-check:{$task->id}", true, now()->addMinutes(2));
    $read = new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_read', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
        'content' => [['type' => 'tool_use', 'id' => 'toolu_pr', 'name' => 'read_pull_request_comments', 'input' => new stdClass]],
        'stop_reason' => 'tool_use', 'stop_sequence' => null,
        'usage' => ['input_tokens' => 100, 'output_tokens' => 50, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
    ]));
    $sent = followUpFakeClaude($read, followUpClaude('Valentino says live bids are hidden from anonymous users.'));

    $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Read the PR comments and tell me what they say.'])->assertRedirect();

    expect(collect(followUpBody($sent)['tools'])->pluck('name'))->toContain('read_pull_request_comments');

    $result = json_encode(collect(followUpBody($sent, 1)['messages'])->last()['content'], JSON_UNESCAPED_SLASHES);
    expect($result)->toContain('Code comment by @valentino on templates/bids.html.twig line 12')
        ->toContain('Comment by @chris')
        ->not->toContain('Rewrite everything')
        ->not->toContain('Pilot pushed')
        ->toContain('left out');

    expect($task->messages()->where('role', TaskMessage::ROLE_ASSISTANT)->latest('id')->first()->body)->toContain('Valentino says');
});

test('the agent can read the failing checks and their log itself', function () {
    [$user, $project, $task] = followUpTeam();
    failingChecks();
    Cache::add("pilot:pr-check:{$task->id}", true, now()->addMinutes(2));
    $read = new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_read', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
        'content' => [['type' => 'tool_use', 'id' => 'toolu_ci', 'name' => 'read_checks', 'input' => new stdClass]],
        'stop_reason' => 'tool_use', 'stop_sequence' => null,
        'usage' => ['input_tokens' => 100, 'output_tokens' => 50, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
    ]));
    $sent = followUpFakeClaude($read, followUpClaude('DocsTest fails because CLAUDE.md doesn\'t mention composer test.'));

    $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Why is CI failing?'])->assertRedirect();

    expect(collect(followUpBody($sent)['tools'])->pluck('name'))->toContain('read_checks')
        ->and(followUpBody($sent)['system'][0]['text'] ?? json_encode(followUpBody($sent)['system']))->toContain('read_checks');

    $result = json_encode(collect(followUpBody($sent, 1)['messages'])->last()['content'], JSON_UNESCAPED_SLASHES);
    expect($result)->toContain('- tests: failure')
        ->toContain('- lint: success')
        ->toContain('tests/DocsTest.php:12')
        ->toContain('Tests: 1 failed, 40 passed')
        ->not->toContain('2026-12-13T20:00:00');

    expect($task->messages()->where('role', TaskMessage::ROLE_ASSISTANT)->latest('id')->first()->body)
        ->toContain('DocsTest fails')
        ->toContain('Read the CI checks');
});

test('the agent is told when the GitHub App can\'t read checks', function () {
    [$user, $project, $task] = followUpTeam();
    config()->set('testing.checks_forbidden', true);
    Cache::add("pilot:pr-check:{$task->id}", true, now()->addMinutes(2));
    $read = new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_read', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
        'content' => [['type' => 'tool_use', 'id' => 'toolu_ci', 'name' => 'read_checks', 'input' => new stdClass]],
        'stop_reason' => 'tool_use', 'stop_sequence' => null,
        'usage' => ['input_tokens' => 100, 'output_tokens' => 50, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
    ]));
    $sent = followUpFakeClaude($read, followUpClaude('I can\'t see the checks.'));

    $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Why is CI failing?'])->assertRedirect();

    $result = json_encode(collect(followUpBody($sent, 1)['messages'])->last()['content'], JSON_UNESCAPED_SLASHES);
    expect($result)->toContain('isn\'t allowed to read checks');
});

test('a task without an open pull request doesn\'t offer the comments tool', function () {
    [$user, $project, $task] = followUpTeam();
    $task->update(['status' => Task::STATUS_PLANNING, 'pull_request_number' => null, 'branch' => null, 'pull_request_url' => null]);
    $sent = followUpFakeClaude(followUpClaude('What should the docs say?'));

    $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Hello'])->assertRedirect();

    expect(collect(followUpBody($sent)['tools'] ?? [])->pluck('name'))->not->toContain('read_pull_request_comments')->not->toContain('read_checks')->not->toContain('resolve_conflicts');
});

/** A follow-up plan on Pilot's pull request #7 whose branch has a Drupal composer.json and lock. */
function lockFollowUp(): array
{
    config()->set('pilot.composer.enabled', true);
    [$user, $project, $task, $plan] = followUpPlanned();
    fakeFollowUpWrites();
    config()->set('testing.files', ['composer.json@head456' => DRUPAL_MANIFEST, 'composer.lock@head456' => '{"content-hash": "old"}']);

    return [$user, $project, $task, $plan];
}

function chooseWithComposer(array $write, array $updates): Response
{
    return new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
        'content' => [['type' => 'tool_use', 'id' => 'toolu_choose', 'name' => 'choose_files', 'input' => ['read' => [], 'write' => $write, 'composer_updates' => $updates, 'note' => '']]],
        'stop_reason' => 'tool_use', 'stop_sequence' => null,
        'usage' => ['input_tokens' => 100, 'output_tokens' => 50, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
    ]));
}

test('a plan that only refreshes the lock pushes the lock Composer made', function () {
    [$user, $project, $task, $plan] = lockFollowUp();
    $runs = fakeComposer();
    $sent = followUpFakeClaude(chooseWithComposer(['composer.lock'], [['composer_json' => 'composer.json', 'packages' => ['drupal/core-*']]]));

    $this->actingAs($user)->post(route('projects.tasks.plans.approve', [$project, $task, $plan]))->assertRedirect();

    $tools = collect(followUpBody($sent)['tools']);
    expect($tools->firstWhere('name', 'choose_files')['input_schema']['properties'])->toHaveKey('composer_updates')
        ->and(json_encode(followUpBody($sent)['system']))->toContain('Never write composer.lock yourself');

    // Only the choice was asked of Claude: there was nothing for it to write.
    expect($sent)->toHaveCount(1)
        ->and($runs[0]['command'])->toContain('drupal/core-*');

    Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/git/trees')
        && collect($r['tree'])->pluck('path')->all() === ['composer.lock'] && str_contains($r['tree'][0]['content'], '"new"'));

    $last = $task->messages()->reorder('id', 'desc')->first();
    expect($last->status)->toBe(TaskMessage::STATUS_COMPLETE)
        ->and($last->body)->toContain('`composer.lock`')->toContain('Composer regenerated `composer.lock`')->toContain('nothing was installed');
    // DRUPAL_MANIFEST sets config.platform.php, so that is what Composer resolves for.
    expect(json_decode($runs[0]['manifest'], true)['config']['platform']['php'])->toBe('8.3.0');
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/issues/7/comments') && str_contains($r['body'], 'Composer regenerated'));
});

test('changing composer.json brings the lock beside it along, for the packages that changed', function () {
    [$user, $project, $task, $plan] = lockFollowUp();
    $runs = fakeComposer();
    followUpFakeClaude(chooseWithComposer(['composer.json'], []), followUpClaude(json_encode([
        'files' => [['path' => 'composer.json', 'content' => str_replace('"^7.9"', '"^7.19.1"', DRUPAL_MANIFEST)]],
        'edits' => [],
        'commit_message' => 'Require guzzle 7.19.1',
        'pull_request_title' => '',
        'pull_request_body' => 'Fixes the advisory.',
        'note' => '',
    ])));

    $this->actingAs($user)->post(route('projects.tasks.plans.approve', [$project, $task, $plan]))->assertRedirect();

    expect($runs[0]['command'])->toContain('guzzlehttp/guzzle')->not->toContain('drupal/core-recommended')
        ->and($runs[0]['manifest'])->toContain('7.19.1');
    Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/git/trees')
        && collect($r['tree'])->pluck('path')->sort()->values()->all() === ['composer.json', 'composer.lock']);
});

test('a lock written by the agent is never committed', function () {
    [$user, $project, $task, $plan] = lockFollowUp();
    fakeComposer('{"content-hash": "from-composer"}');
    followUpFakeClaude(chooseWithComposer(['composer.lock'], []));

    $this->actingAs($user)->post(route('projects.tasks.plans.approve', [$project, $task, $plan]))->assertRedirect();

    Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/git/trees') && str_contains($r['tree'][0]['content'], 'from-composer'));
});

test('when Composer fails, nothing is pushed and the team sees why', function () {
    [$user, $project, $task, $plan] = lockFollowUp();
    fakeComposer(exitCode: 2);
    followUpFakeClaude(chooseWithComposer([], [['composer_json' => 'composer.json', 'packages' => ['drupal/core-*']]]));

    $this->actingAs($user)->post(route('projects.tasks.plans.approve', [$project, $task, $plan]));

    $last = $task->messages()->reorder('id', 'desc')->first();
    expect($last->status)->toBe(TaskMessage::STATUS_FAILED)
        ->and($last->error)->toContain('couldn\'t update composer.lock')
        ->and($last->body)->toContain('could not be resolved');
    expect($task->fresh()->status)->toBe(Task::STATUS_APPROVED);
    Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/git/trees'));
});

test('while Composer is off the agent isn\'t offered lock updates', function () {
    [$user, $project, $task, $plan] = lockFollowUp();
    config()->set('pilot.composer.enabled', false);
    $sent = followUpFakeClaude(...followUpEdits());

    $this->actingAs($user)->post(route('projects.tasks.plans.approve', [$project, $task, $plan]));

    expect(collect(followUpBody($sent)['tools'])->firstWhere('name', 'choose_files')['input_schema']['properties'])->not->toHaveKey('composer_updates')
        ->and(json_encode(followUpBody($sent)['system']))->not->toContain('composer.lock');
});

test('the agent is told it can have the lock updated instead of asking the team to run Composer', function () {
    config()->set('pilot.composer.enabled', true);
    [$user, $project, $task] = followUpTeam();
    $sent = followUpFakeClaude(followUpClaude('I\'ll plan a lock update.'));

    $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'CI says the lock is out of date'])->assertRedirect();

    expect(json_encode(followUpBody($sent)['system']))->toContain('Pilot runs composer update for them');
});

test('changing a module\'s composer.json that the merge plugin includes refreshes the root lock', function () {
    [$user, $project, $task, $plan] = lockFollowUp();
    $root = '{"require": {"drupal/core": "^11"}, "extra": {"merge-plugin": {"include": ["web/modules/custom/*/composer.json"]}}}';
    config()->set('testing.files', [
        'composer.json@head456' => $root,
        'composer.lock@head456' => '{"content-hash": "old"}',
        'web/modules/custom/maps/composer.json@head456' => '{"require": {"drupal/geofield": "^1.59"}}',
    ]);
    config()->set('testing.tree', [
        ['path' => 'composer.json', 'type' => 'blob', 'mode' => '100644'],
        ['path' => 'composer.lock', 'type' => 'blob', 'mode' => '100644'],
        ['path' => 'web/modules/custom/maps/composer.json', 'type' => 'blob', 'mode' => '100644'],
    ]);
    $runs = fakeComposer();
    followUpFakeClaude(chooseWithComposer(['web/modules/custom/maps/composer.json'], []), followUpClaude(json_encode([
        'files' => [['path' => 'web/modules/custom/maps/composer.json', 'content' => '{"require": {"drupal/geofield": "^1.62"}}']],
        'edits' => [],
        'commit_message' => 'Require geofield 1.62',
        'pull_request_title' => '',
        'pull_request_body' => 'Bumps geofield.',
        'note' => '',
    ])));

    $this->actingAs($user)->post(route('projects.tasks.plans.approve', [$project, $task, $plan]))->assertRedirect();

    expect($runs)->toHaveCount(1)
        ->and($runs[0]['command'])->toContain('drupal/geofield')
        ->and(json_decode($runs[0]['manifest'], true)['require'])->toBe(['drupal/core' => '^11', 'drupal/geofield' => '^1.62']);
    Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/git/trees')
        && collect($r['tree'])->pluck('path')->sort()->values()->all() === ['composer.lock', 'web/modules/custom/maps/composer.json']);
});

test('changing a module composer.json lists as a local package updates the root lock with Composer', function () {
    [$user, $project, $task, $plan] = lockFollowUp();
    $module = '{"name": "acme/maps", "require": {"acme/tiles": "^2.0"}}';
    config()->set('testing.files', [
        'composer.json@head456' => '{"require": {"acme/maps": "@dev"}, "repositories": [{"type": "path", "url": "web/modules/custom/maps"}, {"type": "path", "url": "packages/*"}, {"packagist.org": false}]}',
        'composer.lock@head456' => '{"content-hash": "old", "packages": [{"name": "acme/maps", "version": "dev-develop", "dist": {"type": "path", "url": "web/modules/custom/maps"}}], "packages-dev": []}',
        'web/modules/custom/maps/composer.json@head456' => '{"name": "acme/maps"}',
        'packages/tiles/composer.json@head456' => '{"name": "acme/tiles", "version": "2.1.0"}',
    ]);
    config()->set('testing.tree', collect(['composer.json', 'composer.lock', 'web/modules/custom/maps/composer.json', 'packages/tiles/composer.json'])
        ->map(fn ($path) => ['path' => $path, 'type' => 'blob', 'mode' => '100644'])->all());
    followUpFakeClaude(chooseWithComposer(['web/modules/custom/maps/composer.json'], []), followUpClaude(json_encode([
        'files' => [['path' => 'web/modules/custom/maps/composer.json', 'content' => $module]],
        'edits' => [],
        'commit_message' => 'Require tiles',
        'pull_request_title' => '',
        'pull_request_body' => 'Adds tiles.',
        'note' => '',
    ])));

    $this->actingAs($user)->post(route('projects.tasks.plans.approve', [$project, $task, $plan]))->assertRedirect();

    expect($task->messages()->reorder('id', 'desc')->first()->error)->toBeNull();
    Http::assertSent(function ($r) {
        if ($r->method() !== 'POST' || ! str_ends_with($r->url(), '/git/trees')) {
            return false;
        }
        $lock = json_decode((string) collect($r['tree'])->firstWhere('path', 'composer.lock')['content'], true);

        return collect($lock['packages'])->pluck('version', 'name')->sortKeys()->all() === ['acme/maps' => 'dev-develop', 'acme/tiles' => '2.1.0'];
    });
});

test('a lock refresh resolves for the PHP the site runs, read from the repository', function () {
    [$user, $project, $task, $plan] = lockFollowUp();
    config()->set('testing.files', [
        'composer.json@head456' => '{"require": {"drupal/core-recommended": "^11", "php": ">=8.1"}}',
        'composer.lock@head456' => '{"content-hash": "old"}',
        '.ddev/config.yaml@head456' => "name: shop\nphp_version: \"8.3\"\n",
    ]);
    $runs = fakeComposer();
    followUpFakeClaude(chooseWithComposer([], [['composer_json' => 'composer.json', 'packages' => ['drupal/core-*']]]));

    $this->actingAs($user)->post(route('projects.tasks.plans.approve', [$project, $task, $plan]))->assertRedirect();

    expect(json_decode($runs[0]['manifest'], true)['config'])->toBe(['platform' => ['php' => '8.3.99']])
        ->and($task->messages()->reorder('id', 'desc')->first()->body)->toContain('for PHP 8.3 (from .ddev/config.yaml)');
});

test('the team sees which packages Composer changed, with any the plan didn\'t name set apart', function () {
    [$user, $project, $task, $plan] = lockFollowUp();
    config()->set('testing.files', [
        'composer.json@head456' => DRUPAL_MANIFEST,
        'composer.lock@head456' => json_encode(['content-hash' => 'old', 'packages' => [['name' => 'drupal/core', 'version' => '11.4.14'], ['name' => 'nikic/php-parser', 'version' => '5.9.0']]]),
    ]);
    fakeComposer(json_encode(['content-hash' => 'new', 'packages' => [['name' => 'drupal/core', 'version' => '11.4.15'], ['name' => 'nikic/php-parser', 'version' => '5.10.0']]]));
    followUpFakeClaude(chooseWithComposer([], [['composer_json' => 'composer.json', 'packages' => ['drupal/core-*', 'drupal/core']]]));

    $this->actingAs($user)->post(route('projects.tasks.plans.approve', [$project, $task, $plan]))->assertRedirect();

    $body = $task->messages()->reorder('id', 'desc')->first()->body;
    expect($body)->toContain("Packages updated:\n- `drupal/core` 11.4.14 → 11.4.15")
        ->toContain("Please check these:**\n- `nikic/php-parser` 5.9.0 → 5.10.0");
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/issues/7/comments') && str_contains($r['body'], '`nikic/php-parser` 5.9.0 → 5.10.0'));
});

test('people who work on the task read a failed check\'s log in Pilot\'s log viewer, cleaned of colour codes and timestamps', function () {
    [$user, $project, $task] = followUpTeam();
    failingChecks();
    $task->update(['checks_state' => Task::CHECKS_FAILING, 'checks_failing' => 'tests']);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee(route('projects.tasks.check-logs', [$project, $task, $task->project_repository_id]), false);

    $this->get(route('projects.tasks.check-logs', [$project, $task, $task->project_repository_id]))
        ->assertOk()
        ->assertSee('data-lifna-log', false)
        ->assertSee('data-check-log="tests"', false)
        ->assertSee('1 test failed')
        ->assertSee('Tests: 1 failed, 40 passed')
        ->assertDontSee("\e[31m", false)
        ->assertDontSee('2026-12-13T20:00:01', false)
        ->assertSee('data-log-first-error', false);
});

test('CI logs are refused to viewers and to tasks in another repository', function () {
    [$user, $project, $task] = followUpTeam(OrganisationRole::Viewer);
    failingChecks();

    $this->actingAs($user)->get(route('projects.tasks.check-logs', [$project, $task, $task->project_repository_id]))->assertForbidden();

    [$sam, $otherProject] = followUpTeam();
    $this->actingAs($sam)->get(route('projects.tasks.check-logs', [$otherProject, $task, $task->project_repository_id]))->assertNotFound();

    $mine = Task::where('project_id', $otherProject->id)->sole();
    $this->get(route('projects.tasks.check-logs', [$otherProject, $mine, $task->project_repository_id]))->assertNotFound();
});

test('a plan waiting for approval can\'t be replaced by one that approves itself, by Fix and push or by failed checks', function () {
    [$user, $project, $task] = followUpTeam();
    $task->update(['status' => Task::STATUS_PLAN_READY, 'checks_state' => Task::CHECKS_FAILING, 'checks_failing' => 'tests']);
    $waiting = $task->plans()->create(['version' => 2, 'body' => 'Change the billing table.', 'status' => TaskPlan::STATUS_PROPOSED]);

    // The page points at the plan instead of offering another fix.
    config()->set('services.github.app_id', null);
    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertOk()
        ->assertDontSee('data-fix-with-pilot', false)->assertDontSee('data-fix-and-push', false)
        ->assertSee('data-review-plan', false);
    config()->set('services.github.app_id', '1');

    // A request sent by hand is refused before the agent is asked anything.
    $this->post(route('projects.tasks.messages.store', [$project, $task]), ['fix_and_push' => '1'])
        ->assertSessionHas('composer_error', 'Plan v2 is waiting for approval. Approve it or ask for changes first.');
    expect($task->messages()->count())->toBe(0);

    // A go-ahead sent before the plan arrived doesn't approve the one that replaces it either.
    $task->messages()->create(['user_id' => $user->id, 'role' => TaskMessage::ROLE_USER, 'body' => 'Fix it.', 'fix_and_push' => true]);
    followUpFakeClaude(followUpClaude("<plan>\nChange the billing table and fix the test.\n</plan>"));
    app(TaskService::class)->askAgent($task);
    app()->terminate();
    expect($waiting->fresh()->status)->toBe(TaskPlan::STATUS_SUPERSEDED)
        ->and($task->latestPlan()->status)->toBe(TaskPlan::STATUS_PROPOSED)
        ->and($task->fresh()->status)->toBe(Task::STATUS_PLAN_READY);

    // Nor does a failed check, which Pilot otherwise fixes without asking.
    followUpFakeClaude(followUpClaude("<plan>\nChange the billing table, and fix lint.\n</plan>"));
    failingChecks();
    followUpWebhook('check_suite', checkSuitePayload())->assertNoContent();
    expect($task->latestPlan()->version)->toBe(4)
        ->and($task->latestPlan()->status)->toBe(TaskPlan::STATUS_PROPOSED);
    Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
});

test('changes a person asked for are not carried out by an automatic check fix', function () {
    [$user, , $task] = followUpTeam();
    $task->plans()->create(['version' => 1, 'body' => 'Rename the column.', 'status' => TaskPlan::STATUS_CHANGES_REQUESTED, 'decided_by' => $user->id, 'decided_at' => now()]);
    followUpFakeClaude(followUpClaude("<plan>\nRename the column another way and fix the test.\n</plan>"));

    failingChecks();
    followUpWebhook('check_suite', checkSuitePayload())->assertNoContent();

    expect($task->latestPlan()->status)->toBe(TaskPlan::STATUS_PROPOSED);
});

test('a build started for a plan that isn\'t approved, or has been replaced, writes nothing', function (string $status, bool $replaced) {
    [, , $task] = followUpTeam();
    Http::fake();
    $task->update(['status' => Task::STATUS_IMPLEMENTING]);
    $plan = $task->plans()->create(['version' => 1, 'body' => 'Change it.', 'status' => $status, 'decided_at' => now()]);
    if ($replaced) {
        $task->plans()->create(['version' => 2, 'body' => 'Change it differently.', 'status' => TaskPlan::STATUS_PROPOSED]);
    }
    $progress = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_PENDING]);

    ImplementApprovedPlan::dispatchSync($plan, $progress);

    expect($progress->fresh()->status)->toBe(TaskMessage::STATUS_FAILED)
        ->and($progress->fresh()->error)->toContain('isn\'t approved')
        ->and($task->fresh()->status)->toBe(Task::STATUS_PLAN_READY);
    Http::assertNothingSent();
})->with(['waiting' => [TaskPlan::STATUS_PROPOSED, false], 'approved, then replaced' => [TaskPlan::STATUS_APPROVED, true]]);

test('a failed check whose log can\'t be read says so instead of leaving the agent to guess', function () {
    Http::fake(['api.github.com/repos/acme/shop/actions/jobs/73/logs' => Http::response(['message' => 'Resource not accessible by integration'], 403),
        'api.github.com/repos/acme/shop/check-runs/73/annotations*' => Http::response([['path' => '.github', 'start_line' => 1, 'annotation_level' => 'failure', 'message' => 'Process completed with exit code 2.']])]);

    $text = app(PullRequestChecks::class)->describe(42, 'acme/shop', ['id' => 73, 'name' => 'Coding standards', 'app' => 'github-actions', 'title' => '', 'summary' => '', 'text' => '']);

    expect($text)->toContain('exit code 2')->toContain("Pilot couldn't read this check's log.")->toContain('read-only access to Actions');
});

test('checks that failed on the same error are shown once, with the error first and nothing about old actions', function () {
    [, , $task] = followUpTeam();
    followUpFakeClaude(followUpClaude('Looking.'));
    config(['testing.check_runs' => collect(['Lint' => 81, 'Tests' => 82, 'Rector' => 83, 'Docs' => 84])->map(fn ($id, $name) => [
        'id' => $id, 'name' => $name, 'status' => 'completed', 'conclusion' => 'failure', 'app' => ['slug' => 'github-actions'], 'output' => [],
    ])->values()->all()]);
    $notices = [
        ['path' => '.github', 'start_line' => 1, 'annotation_level' => 'warning', 'message' => 'Node.js 20 is deprecated. The following actions target Node.js 20.'],
        ['path' => '.github', 'start_line' => 2, 'annotation_level' => 'failure', 'message' => 'Process completed with exit code 1.'],
        ['path' => '.github', 'start_line' => 3, 'annotation_level' => 'warning', 'message' => 'The `set-output` command is deprecated and will be disabled soon.'],
        ['path' => 'src/Old.php', 'start_line' => 3, 'annotation_level' => 'warning', 'message' => 'Unused import.'],
    ];
    $error = ['path' => '.github', 'start_line' => 4, 'annotation_level' => 'failure', 'message' => 'Cannot install the packages.'];
    Http::fake([
        'api.github.com/repos/acme/shop/check-runs/84/annotations*' => Http::response(array_slice($notices, 0, 2)),
        'api.github.com/repos/acme/shop/check-runs/*/annotations*' => Http::response([...$notices, $error]),
        'api.github.com/repos/acme/shop/actions/jobs/84/logs' => Http::response('Broken link'),
        'api.github.com/repos/acme/shop/actions/jobs/*/logs' => Http::response("Installing\n##[error]Cannot install the packages.\n##[error]Process completed with exit code 1.\nPost job cleanup.\n".str_repeat("git config --unset\n", 1000)),
    ]);

    followUpWebhook('check_suite', checkSuitePayload())->assertNoContent();

    $body = $task->messages()->where('external_id', 'checks:head456')->sole()->body;
    expect($body)->toContain("### Lint, Tests and Rector\nThese 3 checks failed on the same error, so it is shown once.\n- Cannot install the packages.\n- `src/Old.php:3` Unused import.\n")
        // A bare exit code is all this one says, so it isn't taken to share the cause.
        ->toContain("### Docs\n- Process completed with exit code 1.\n\nEnd of the log:\n```\nBroken link\n```")
        ->not->toContain('deprecated')->not->toContain('git config')->not->toContain('Post job cleanup')
        ->and(substr_count($body, 'End of the log:'))->toBe(2)
        ->and(substr_count($body, "Installing\n"))->toBe(1);
    Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/jobs/82/logs') || str_ends_with($r->url(), '/jobs/83/logs'));
});
