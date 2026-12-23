<?php

use App\Enums\OrganisationRole;
use App\Models\AiCredential;
use App\Models\GitLabConnection;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\User;
use App\Services\AI\AnthropicChat;
use App\Services\Tasks\AgentReplier;
use App\Services\Tasks\PlanService;
use App\Services\Tasks\PullRequestFeedback;
use App\Services\Tasks\TaskRepositories;
use App\Services\Workflows\WorkflowService;
use App\Services\Workflows\WorkflowSettings;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/** A task with Pilot's own #2845 open, whose chat names #2775, which alex opened. */
function addToTeam(array $task = []): array
{
    $user = User::factory()->create(['name' => 'Sam']);
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => OrganisationRole::Developer, 'approves_plans' => true]);
    $organisation->aiCredentials()->create(['provider' => AiCredential::ANTHROPIC, 'api_key' => 'sk-ant-test-key', 'key_hint' => '-key']);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop', 'default_branch' => 'main', 'github_repository_id' => 555]);
    $task = Task::factory()->for($project)->create([
        'project_repository_id' => $repository->id, 'created_by' => $user->id, 'title' => 'Thumbnails', 'status' => Task::STATUS_PR_OPEN,
        'branch' => 'pilot/task-1-thumbnails', 'pull_request_number' => 2845, 'pull_request_url' => 'https://github.com/acme/shop/pull/2845',
        'checks_state' => Task::CHECKS_PENDING, 'checks_sha' => 'old', ...$task,
    ]);
    $task->messages()->create(['role' => TaskMessage::ROLE_USER, 'user_id' => $user->id, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => 'Review #2775 then add the missing bits to it']);

    return [$user, $project, $task, $repository];
}

function addToPlan(Task $task, string $addTo = '#2775'): TaskPlan
{
    $reply = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE,
        'body' => "Two things are missing.\n\n<plan>\nAdd the manual upload.\n</plan>\n<add_to>{$addTo}</add_to>"]);

    return app(PlanService::class)->recordFromReply($task->fresh(), $reply)->fresh();
}

function addToApprove(User $user, Task $task, TaskPlan $plan, ?array $confirmed = ['pull_request' => 2775, 'branch' => 'feature/thumbs'])
{
    return test()->actingAs($user)->from('/')->post(route('projects.tasks.plans.approve', [$task->project_id, $task, $plan]), $confirmed ?? []);
}

/** Two replies from Claude: the files it chooses, and what it writes in them. */
function addToWrites(string ...$before): void
{
    $reply = fn (array $content, string $stop) => new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'content' => [$content], 'stop_reason' => $stop, 'stop_sequence' => null,
        'usage' => ['input_tokens' => 100, 'output_tokens' => 50, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
    ]));
    $text = fn (string $body) => $reply(['type' => 'text', 'text' => $body], 'end_turn');

    app()->instance(AnthropicChat::class, new AnthropicChat(new Client(['handler' => HandlerStack::create(new MockHandler([
        ...array_map($text, $before),
        $reply(['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'choose_files', 'input' => ['read' => [], 'write' => ['src/Upload.php'], 'note' => '']], 'tool_use'),
        $text(json_encode(['files' => [['path' => 'src/Upload.php', 'content' => "<?php\n// upload\n"]], 'commit_message' => 'Add manual upload', 'pull_request_title' => '', 'pull_request_body' => 'Adds the upload.', 'note' => ''])),
    ]))])));
}

beforeEach(function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    config()->set('services.github', [...config('services.github'),
        'app_id' => '12345', 'app_slug' => 'pilot', 'client_id' => 'Iv1', 'client_secret' => 'x', 'webhook_secret' => 'whsec',
        'private_key' => base64_encode($pem), 'api_url' => 'https://api.github.com', 'web_url' => 'https://github.com',
    ]);

    $api = 'api.github.com/repos/acme/shop';
    Http::preventStrayRequests();
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test'], 201),
        "{$api}/readme" => Http::response('# Shop'),
        "{$api}/branches/*" => fn () => Http::response(['name' => 'x', 'protected' => config('testing.protected', false)]),
        "{$api}/pulls/2775/reviews*" => Http::response([
            ['id' => 1, 'state' => 'CHANGES_REQUESTED', 'body' => 'An old remark.', 'user' => ['login' => 'alex', 'type' => 'User'], 'author_association' => 'MEMBER', 'submitted_at' => '2020-12-20T10:00:00Z'],
            ['id' => 2, 'state' => 'CHANGES_REQUESTED', 'body' => 'A new remark.', 'user' => ['login' => 'alex', 'type' => 'User'], 'author_association' => 'MEMBER', 'submitted_at' => '2090-12-20T10:00:00Z'],
        ]),
        "{$api}/pulls/2775/comments*" => Http::response([]),
        "{$api}/issues/2775/comments*" => fn (Request $r) => $r->method() === 'GET' ? Http::response([]) : Http::response(['id' => 1], 201),
        "{$api}/collaborators/*" => Http::response(['permission' => 'write']),
        "{$api}/pulls/2775" => fn () => config('testing.down') ? Http::response('', 502) : Http::response(array_replace([
            'number' => 2775, 'title' => 'Video thumbnails', 'body' => '', 'state' => 'open', 'merged' => false, 'draft' => false, 'mergeable' => true, 'html_url' => 'https://github.com/acme/shop/pull/2775',
            'user' => ['login' => 'alex'], 'head' => ['ref' => 'feature/thumbs', 'sha' => 'sha2775', 'repo' => ['full_name' => 'acme/shop']], 'base' => ['ref' => 'develop'],
        ], config('testing.pull', []))),
        "{$api}/git/ref/heads/*" => Http::response(['object' => ['sha' => 'sha2775']]),
        "{$api}/git/commits/sha2775" => Http::response(['tree' => ['sha' => 'tree0']]),
        "{$api}/git/trees" => Http::response(['sha' => 'tree1'], 201),
        "{$api}/git/trees/*" => Http::response(['truncated' => false, 'tree' => [['path' => 'src/Thumbnail.php', 'type' => 'blob', 'mode' => '100644']]]),
        "{$api}/git/commits" => Http::response(['sha' => 'commit789abc'], 201),
        "{$api}/git/refs/heads/*" => Http::response(['object' => ['sha' => 'commit789abc']]),
        "{$api}/contents/*" => Http::response('', 404),
        "{$api}/commits/sha2775/check-runs*" => Http::response(['check_runs' => [['id' => 71, 'name' => 'tests', 'status' => 'completed', 'conclusion' => 'failure', 'app' => ['slug' => 'other'], 'output' => ['title' => '1 test failed', 'summary' => '', 'text' => null]]]]),
        "{$api}/check-runs/71/annotations*" => Http::response([]),
    ]);
});

test('a confirmed plan adds its commit to the pull request somebody else opened, and the task follows it', function () {
    [$user, , $task] = addToTeam();
    $plan = addToPlan($task);

    expect($plan->status)->toBe(TaskPlan::STATUS_PROPOSED)
        ->and($plan->target)->toMatchArray(['number' => 2775, 'branch' => 'feature/thumbs', 'base' => 'develop', 'author' => 'alex', 'blocked' => null])
        ->and(TaskMessage::find($plan->task_message_id)->body)->not->toContain('add_to');
    $this->actingAs($user)->get(route('projects.tasks.show', [$task->project_id, $task]))->assertOk()
        ->assertSee('Adds to')->assertSee('Video thumbnails')->assertSee('Opened by alex')->assertSee('#2845 stays open for you to close.')
        ->assertSee('Approve and push to #2775')->assertSee('failed checks and merge conflicts there without asking')->assertDontSee('Approve and update');

    addToWrites();
    addToApprove($user, $task, $plan)->assertSessionMissing('error');

    $task->refresh();
    expect($task->only('status', 'branch', 'pull_request_number', 'pull_request_author', 'checks_state', 'checks_sha'))->toBe([
        'status' => Task::STATUS_PR_OPEN, 'branch' => 'feature/thumbs', 'pull_request_number' => 2775, 'pull_request_author' => 'alex', 'checks_state' => Task::CHECKS_PENDING, 'checks_sha' => 'commit789abc',
    ])
        ->and($task->messages()->where('body', 'like', '%now follows%')->sole()->body)->toContain('#2845 stays open')
        ->and(DB::table('audit_events')->where('action', 'task.pull_request_followed')->count())->toBe(1);

    Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && str_ends_with($r->url(), '/git/refs/heads/feature%2Fthumbs') && $r['force'] === false);
    // Its description is its author's, no other branch is written, and #2845 is left alone.
    Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH' && ! str_ends_with($r->url(), 'feature%2Fthumbs'));
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '2845'));
});

test('nothing is approved without confirming that pull request and branch', function (?array $confirmed) {
    Queue::fake();
    [$user, , $task] = addToTeam();
    $plan = addToPlan($task);

    addToApprove($user, $task, $plan, $confirmed)->assertSessionHas('error', 'Confirm that Pilot may push to feature/thumbs for #2775 before approving.');

    expect($plan->fresh()->status)->toBe(TaskPlan::STATUS_PROPOSED)->and($task->fresh()->pull_request_number)->toBe(2845);
    Queue::assertNothingPushed();
})->with([
    'no confirmation' => [null],
    'another pull request' => [['pull_request' => 2776, 'branch' => 'feature/thumbs']],
    'a branch that has since changed' => [['pull_request' => 2775, 'branch' => 'feature/old']],
]);

test('a pull request Pilot can\'t push to is refused, with a way back to its own', function (array $config, string $why) {
    Queue::fake();
    config()->set($config);
    [$user, , $task] = addToTeam();
    $plan = addToPlan($task);

    expect($plan->target['blocked'])->toContain($why);
    $this->actingAs($user)->get(route('projects.tasks.show', [$task->project_id, $task]))->assertOk()
        ->assertSee('Pilot can\'t add commits to #2775')->assertSee('Add to #2845 instead')->assertDontSee('Approve and push');

    addToApprove($user, $task, $plan)->assertSessionHas('error');
    expect($task->fresh()->pull_request_number)->toBe(2845)->and($plan->fresh()->status)->toBe(TaskPlan::STATUS_PROPOSED);
    Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
})->with([
    'a fork' => [['testing.pull' => ['head' => ['ref' => 'feature/thumbs', 'sha' => 's', 'repo' => ['full_name' => 'alex/shop']]]], 'fork'],
    'a protected branch' => [['testing.protected' => true], 'is protected'],
    'the default branch' => [['testing.pull' => ['head' => ['ref' => 'main', 'sha' => 's', 'repo' => ['full_name' => 'acme/shop']]]], 'never pushes to it'],
    'a closed one' => [['testing.pull' => ['state' => 'closed']], 'It is closed.'],
    'a merged one' => [['testing.pull' => ['state' => 'closed', 'merged' => true]], 'It is merged.'],
]);

test('it is checked again when the plan is approved', function () {
    Queue::fake();
    [$user, , $task] = addToTeam();
    $plan = addToPlan($task);
    config()->set('testing.protected', true);

    addToApprove($user, $task, $plan)->assertSessionHas('error', 'Pilot can\'t add commits to #2775. Its branch, feature/thumbs, is protected.');

    expect($plan->fresh()->target['blocked'])->toContain('protected')->and($task->fresh()->pull_request_number)->toBe(2845);
    Queue::assertNothingPushed();
});

test('GitHub being down doesn\'t refuse the plan for good', function () {
    Queue::fake();
    [$user, , $task] = addToTeam();
    $plan = addToPlan($task);
    config()->set('testing.down', true);

    addToApprove($user, $task, $plan)->assertSessionHas('error');
    expect($plan->fresh()->target['blocked'])->toBeNull();

    config()->set('testing.down', false);
    addToApprove($user, $task, $plan)->assertSessionMissing('error');
    expect($task->fresh()->pull_request_number)->toBe(2775);
});

test('one nobody named, or outside the task\'s repositories, is refused without being looked up', function (string $addTo) {
    [$user, , $task] = addToTeam();
    ProjectRepository::factory()->for($task->project)->create(['full_name' => 'acme/secret']);
    Http::fake();
    $plan = addToPlan($task, $addTo);

    expect($plan->target['blocked'])->not->toBeNull();
    $this->actingAs($user)->get(route('projects.tasks.show', [$task->project_id, $task]))->assertOk()->assertDontSee('Approve and')->assertSee('Pilot can\'t add commits to');
    addToApprove($user, $task, $plan)->assertSessionHas('error');
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'acme/secret') || str_contains($r->url(), '/pulls/99') || str_contains($r->url(), '/pulls/2775'));
})->with(['#99', 'acme/secret#2775', 'https://github.com/acme/secret/pull/2775', 'the other one']);

test('the agent may name it in the ways people do, and naming the task\'s own changes nothing', function () {
    [, , $task] = addToTeam();

    foreach (['`#2775`', 'Acme/Shop#2775', 'https://github.com/acme/shop/pull/2775'] as $named) {
        expect(addToPlan($task, $named)->target)->toMatchArray(['number' => 2775, 'blocked' => null]);
    }
    expect(addToPlan($task, '#2845')->target)->toBeNull();
});

test('two tasks can\'t work on the same pull request', function () {
    Queue::fake();
    [$user, $project, $task] = addToTeam();
    $plan = addToPlan($task);
    $other = Task::factory()->for($project)->create(['project_repository_id' => $task->project_repository_id, 'status' => Task::STATUS_PR_OPEN, 'branch' => 'feature/thumbs', 'pull_request_number' => 2775, 'title' => 'Hidden name']);

    addToApprove($user, $task, $plan)->assertSessionHas('error', 'Pilot can\'t add commits to #2775. Another Pilot task already works on it.');

    // One that has finished no longer stands in the way.
    $other->update(['status' => Task::STATUS_PR_CLOSED]);
    addToApprove($user, $task, $plan)->assertSessionMissing('error');
});

test('where a team needs two approvals, the task moves on the second', function () {
    Queue::fake();
    [$user, , $task] = addToTeam();
    $second = User::factory()->create();
    $task->project->organisation->members()->attach($second->id, ['role' => OrganisationRole::Developer, 'approves_plans' => true]);
    $workflows = app(WorkflowService::class);
    $strict = $workflows->create($task->project->organisation, $user, 'Two approvals');
    $workflows->update($strict, $user, 'Two approvals', WorkflowSettings::fromArray(['plan' => ['approvals' => 2]]));
    $task->repository->update(['workflow_id' => $strict->id]);
    $task->update(['workflow_version_id' => $workflows->versionForTask($task->repository->fresh())->id]);
    $plan = addToPlan($task);

    addToApprove($user, $task, $plan)->assertSessionMissing('error');
    expect($task->fresh()->pull_request_number)->toBe(2845);

    addToApprove($second, $task, $plan)->assertSessionMissing('error');
    expect($task->fresh()->pull_request_number)->toBe(2775);
});

test('a plan answering failed checks never moves the task to someone else\'s pull request by itself', function () {
    Queue::fake();
    [, , $task] = addToTeam();
    $task->messages()->create(['role' => TaskMessage::ROLE_USER, 'source' => TaskMessage::SOURCE_GITHUB, 'external_id' => 'checks:old', 'status' => TaskMessage::STATUS_COMPLETE, 'body' => 'Checks failed']);

    expect(addToPlan($task)->status)->toBe(TaskPlan::STATUS_PROPOSED)->and($task->fresh()->pull_request_number)->toBe(2845);
    Queue::assertNothingPushed();
});

test('after that confirmation, failed checks there are fixed without asking', function () {
    [, , $task] = addToTeam(['branch' => 'feature/thumbs', 'pull_request_number' => 2775, 'pull_request_author' => 'alex', 'pull_request_followed_at' => now(), 'checks_sha' => 'sha2775']);
    addToWrites("The upload is missing.\n\n<plan>\nAdd the upload.\n</plan>");
    $body = json_encode(['action' => 'completed', 'repository' => ['id' => 555],
        'check_suite' => ['id' => 3001, 'conclusion' => 'failure', 'head_branch' => 'feature/thumbs', 'head_sha' => 'sha2775', 'pull_requests' => [['number' => 2775]]]]);

    $this->call('POST', route('github.webhook'), [], [], [], $this->transformHeadersToServerVars([
        'X-GitHub-Event' => 'check_suite', 'X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, 'whsec'), 'Content-Type' => 'application/json',
    ]), $body)->assertNoContent();

    expect($task->latestPlan()->decision_note)->toBe(TaskPlan::AUTOMATIC_CHECKS_NOTE)->and($task->fresh()->checks_sha)->toBe('commit789abc');
    Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && str_ends_with($r->url(), 'feature%2Fthumbs'));
});

test('only what is said after the task follows it is brought into the chat', function () {
    [, , $task] = addToTeam(['branch' => 'feature/thumbs', 'pull_request_number' => 2775, 'pull_request_author' => 'alex', 'pull_request_followed_at' => now()]);

    app(PullRequestFeedback::class)->catchUp($task);

    expect($task->messages()->where('source', TaskMessage::SOURCE_GITHUB)->sole()->body)->toContain('A new remark.');
});

test('in a task with several repositories, only the one it belongs to moves', function () {
    Queue::fake();
    [$user, , $task, $repository] = addToTeam();
    $theme = ProjectRepository::factory()->for($task->project)->create(['full_name' => 'acme/theme']);
    app(TaskRepositories::class)->add($task, $theme, $user);
    $task->legIn($theme->id)->update(['branch' => 'pilot/theme', 'pull_request_number' => 5, 'pull_request_url' => 'https://github.com/acme/theme/pull/5']);
    $plan = addToPlan($task->fresh(), 'acme/shop#2775');

    addToApprove($user, $task, $plan)->assertSessionMissing('error');

    $task = $task->fresh();
    expect($task->legIn($repository->id)->only('pull_request_number', 'branch', 'pull_request_author'))->toBe(['pull_request_number' => 2775, 'branch' => 'feature/thumbs', 'pull_request_author' => 'alex'])
        ->and($task->legIn($theme->id)->only('pull_request_number', 'branch', 'pull_request_author'))->toBe(['pull_request_number' => 5, 'branch' => 'pilot/theme', 'pull_request_author' => null]);
});

test('a task with no pull request yet can start on someone else\'s', function () {
    [$user, , $task] = addToTeam(['status' => Task::STATUS_PLAN_READY, 'branch' => null, 'pull_request_number' => null, 'pull_request_url' => null, 'checks_state' => null, 'checks_sha' => null]);
    $plan = addToPlan($task);
    addToWrites();

    addToApprove($user, $task, $plan)->assertSessionMissing('error');

    expect($task->fresh()->only('pull_request_number', 'checks_sha'))->toBe(['pull_request_number' => 2775, 'checks_sha' => 'commit789abc']);
    Http::assertNotSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/pulls'));
});

test('GitLab merge requests work the same way, unless the token can only read or the branch is protected', function (array $scopes, bool $protected, ?string $blocked) {
    Queue::fake();
    [$user, , $task, $repository] = addToTeam();
    $connection = GitLabConnection::create([
        'organisation_id' => $task->project->organisation_id, 'user_id' => $user->id, 'host' => 'gitlab.com', 'token' => 'glpat-test', 'token_hint' => 'test',
        'gitlab_user_id' => 501, 'gitlab_username' => 'sam', 'scopes' => $scopes, 'verified_at' => now(),
    ]);
    $repository->update(['provider' => ProjectRepository::PROVIDER_GITLAB, 'github_installation_id' => null, 'github_repository_id' => null, 'gitlab_connection_id' => $connection->id, 'gitlab_host' => 'gitlab.com', 'gitlab_project_id' => 77, 'full_name' => 'group/shop']);
    $task->messages()->create(['role' => TaskMessage::ROLE_USER, 'user_id' => $user->id, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => 'Add it to !9']);
    Http::fake([
        'https://gitlab.com/api/v4/projects/77/merge_requests/9' => Http::response(['iid' => 9, 'title' => 'Rename', 'description' => '', 'state' => 'opened', 'draft' => true, 'author' => ['username' => 'alex'], 'source_branch' => 'tidy', 'target_branch' => 'main', 'sha' => 'glsha', 'source_project_id' => 77, 'web_url' => 'https://gitlab.com/group/shop/-/merge_requests/9']),
        'https://gitlab.com/api/v4/projects/77/repository/branches/tidy' => Http::response(['name' => 'tidy', 'protected' => $protected]),
    ]);

    $plan = addToPlan($task->fresh(), '!9');
    $page = $this->actingAs($user)->get(route('projects.tasks.show', [$task->project_id, $task]))->assertOk();

    if ($blocked) {
        expect($plan->target['blocked'])->toContain($blocked);
        $page->assertSee('Pilot can\'t add commits to !9');

        return;
    }

    // Pilot doesn't follow GitLab pipelines or conflicts, so it doesn't promise to fix them.
    $page->assertSee('Approve and push to !9')->assertDontSee('without asking');
    addToApprove($user, $task, $plan, ['pull_request' => 9, 'branch' => 'tidy'])->assertSessionMissing('error');
    expect($task->fresh()->only('pull_request_number', 'branch', 'pull_request_draft'))->toBe(['pull_request_number' => 9, 'branch' => 'tidy', 'pull_request_draft' => true]);
})->with([
    'a token that can write' => [['api'], false, null],
    'a token that can only read' => [['read_api'], false, 'can only read'],
    'a protected branch' => [['api'], true, 'is protected'],
]);

test('the agent is told how to propose it, and to leave the author\'s work alone once it follows it', function () {
    [, , $task] = addToTeam(['branch' => 'feature/thumbs', 'pull_request_number' => 2775, 'pull_request_author' => 'alex', 'pull_request_followed_at' => now()]);
    $reply = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_PENDING]);
    $sent = [];
    $handler = HandlerStack::create(new MockHandler([function ($request) use (&$sent) {
        $sent[] = json_decode((string) $request->getBody(), true);

        return new Response(200, ['Content-Type' => 'application/json'], json_encode(['id' => 'm', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'content' => [['type' => 'text', 'text' => 'Noted.']],
            'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0]]));
    }]));
    app()->instance(AnthropicChat::class, new AnthropicChat(new Client(['handler' => $handler])));

    app(AgentReplier::class)->reply($reply);

    expect($sent[0]['system'][0]['text'])->toContain('<add_to>#12</add_to>')->toContain('Pilot didn\'t open #2775 itself: alex did');
});
