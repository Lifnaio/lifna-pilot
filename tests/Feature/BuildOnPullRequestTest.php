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
use App\Services\Tasks\LinkedPullRequests;
use App\Services\Tasks\PlanImplementer;
use App\Services\Tasks\PlanService;
use App\Services\Tasks\TaskRepositories;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/** A task with no pull request yet, whose UI needs the back end in #2825, still open on another task's branch. */
function buildOnTeam(?string $said = 'Yes, read #2825 and build on it'): array
{
    $user = User::factory()->create(['name' => 'Sam']);
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => OrganisationRole::Developer, 'approves_plans' => true]);
    $organisation->aiCredentials()->create(['provider' => AiCredential::ANTHROPIC, 'api_key' => 'sk-ant-test-key', 'key_hint' => '-key']);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop', 'default_branch' => 'develop', 'github_repository_id' => 555]);
    // The back end belongs to a task that isn't finished, which mustn't stand in the way.
    Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'status' => Task::STATUS_PR_OPEN, 'branch' => 'pilot/task-16-saved-search', 'pull_request_number' => 2825]);
    $task = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'created_by' => $user->id, 'title' => 'Saved searches UI', 'status' => Task::STATUS_PLANNING]);

    if ($said) {
        $task->messages()->create(['role' => TaskMessage::ROLE_USER, 'user_id' => $user->id, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => $said]);
    }

    return [$user, $project, $task, $repository];
}

function buildOnPlan(Task $task, string $buildsOn = '#2825', string $more = ''): TaskPlan
{
    $reply = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE,
        'body' => "Here is the plan.\n\n<plan>\nBuild the UI on top of the back end already in PR #2825.\n</plan>\n<builds_on>{$buildsOn}</builds_on>{$more}"]);

    return app(PlanService::class)->recordFromReply($task->fresh(), $reply)->fresh();
}

function buildOnApprove(User $user, Task $task, TaskPlan $plan)
{
    return test()->actingAs($user)->from('/')->post(route('projects.tasks.plans.approve', [$task->project_id, $task, $plan]));
}

/** What Claude answers while building: the lookups given, the files it chooses and what it writes. */
function buildOnWrites(array ...$lookups): ArrayObject
{
    $reply = fn (array $content, string $stop) => new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'content' => [$content], 'stop_reason' => $stop, 'stop_sequence' => null,
        'usage' => ['input_tokens' => 100, 'output_tokens' => 50, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
    ]));
    $tool = fn (string $name, array $input) => $reply(['type' => 'tool_use', 'id' => 'toolu_'.uniqid(), 'name' => $name, 'input' => $input], 'tool_use');
    $sent = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler([
        ...array_map(fn (array $each) => $tool(...$each), $lookups),
        $tool('choose_files', ['read' => [], 'write' => ['src/Panel.php'], 'note' => '']),
        $reply(['type' => 'text', 'text' => json_encode(['files' => [['path' => 'src/Panel.php', 'content' => "<?php\n// panel\n"]], 'commit_message' => 'Add the panel', 'pull_request_title' => 'Saved searches UI', 'pull_request_body' => 'Adds the panel.', 'note' => ''])], 'end_turn'),
    ]));
    $stack->push(Middleware::history($sent));
    app()->instance(AnthropicChat::class, new AnthropicChat(new Client(['handler' => $stack])));

    return $sent;
}

beforeEach(function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    config()->set('services.github', [...config('services.github'),
        'app_id' => '12345', 'app_slug' => 'pilot', 'client_id' => 'Iv1', 'client_secret' => 'x',
        'private_key' => base64_encode($pem), 'api_url' => 'https://api.github.com', 'web_url' => 'https://github.com',
    ]);

    $api = 'api.github.com/repos/acme/shop';
    Http::preventStrayRequests();
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test'], 201),
        "{$api}/readme" => Http::response('# Shop'),
        "{$api}/pulls/2825" => fn () => config('testing.down') ? Http::response('', 502) : Http::response(array_replace([
            'number' => 2825, 'title' => 'Saved search back end', 'body' => '', 'state' => 'open', 'merged' => false, 'draft' => true, 'html_url' => 'https://github.com/acme/shop/pull/2825',
            'user' => ['login' => 'pilot[bot]'], 'head' => ['ref' => 'pilot/task-16-saved-search', 'sha' => 'sha2825', 'repo' => ['full_name' => 'acme/shop']], 'base' => ['ref' => 'develop'],
        ], config('testing.pull', []))),
        "{$api}/pulls" => Http::response(['number' => 2900, 'html_url' => 'https://github.com/acme/shop/pull/2900', 'draft' => true], 201),
        "{$api}/git/ref/heads/pilot%2Ftask-16-saved-search" => Http::response(['object' => ['sha' => 'sha2825']]),
        "{$api}/git/ref/heads/develop" => Http::response(['object' => ['sha' => 'shadevelop']]),
        "{$api}/git/commits/*" => Http::response(['tree' => ['sha' => 'tree0']]),
        "{$api}/git/trees" => Http::response(['sha' => 'tree1'], 201),
        "{$api}/git/trees/*" => Http::response(['truncated' => false, 'tree' => [['path' => 'src/Helper.php', 'type' => 'blob', 'mode' => '100644']]]),
        "{$api}/git/commits" => Http::response(['sha' => 'commit789abc'], 201),
        "{$api}/git/refs" => Http::response(['ref' => 'x'], 201),
        // The back end is there only on the pull request's branch.
        "{$api}/contents/src/Helper.php*" => fn (Request $r) => in_array($r['ref'], ['sha2825', 'pilot/task-16-saved-search'], true) ? Http::response("<?php\nfunction getDisplayType() {}") : Http::response('', 404),
        "{$api}/contents/*" => Http::response('', 404),
    ]);
});

test('a plan that needs code from an open pull request says so, and is built on top of it in its own pull request', function () {
    [$user, , $task] = buildOnTeam();
    $plan = buildOnPlan($task);

    expect($plan->builds_on)->toMatchArray(['number' => 2825, 'branch' => 'pilot/task-16-saved-search', 'blocked' => null])
        ->and(TaskMessage::find($plan->task_message_id)->body)->not->toContain('builds_on');
    $this->actingAs($user)->get(route('projects.tasks.show', [$task->project_id, $task]))->assertOk()
        ->assertSee('Builds on')->assertSee('Saved search back end')->assertSee('Merge #2825 first.')->assertSee('Approve plan');

    $sent = buildOnWrites(['read_file', ['path' => 'src/Helper.php']]);
    buildOnApprove($user, $task, $plan)->assertSessionMissing('error');

    expect($task->fresh()->only('status', 'pull_request_number', 'pull_request_author'))->toBe(['status' => Task::STATUS_PR_OPEN, 'pull_request_number' => 2900, 'pull_request_author' => null])
        ->and((string) $sent[1]['request']->getBody())->toContain('getDisplayType')
        ->and($task->messages()->reorder('id', 'desc')->first()->body)->toContain('This builds on #2825, so merge that one first.');

    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/pulls') && $r['base'] === 'pilot/task-16-saved-search' && str_contains($r['body'], 'This builds on #2825'));
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/git/commits') && $r['parents'] === ['sha2825']);
    // The other pull request's own branch is never written.
    Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
});

test('one nobody named is raised before approval, and one press names it', function () {
    Queue::fake();
    [$user, , $task] = buildOnTeam(null);
    $plan = buildOnPlan($task);

    expect($plan->builds_on['blocked'])->toContain('Nobody has named it');
    $this->actingAs($user)->get(route('projects.tasks.show', [$task->project_id, $task]))->assertOk()
        ->assertSee('Pilot can\'t build on #2825 yet')->assertSee('Read #2825 and update the plan')->assertDontSee('Approve plan');
    buildOnApprove($user, $task, $plan)->assertSessionHas('error', 'Pilot can\'t build on #2825. Nobody has named it in the chat, so Pilot hasn\'t read it.');
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/pulls/2825'));

    $this->post(route('projects.tasks.plans.changes', [$task->project_id, $task, $plan]), ['note' => 'Read #2825, then update the plan to build on it.'])->assertSessionMissing('error');
    $task->messages()->where('status', TaskMessage::STATUS_PENDING)->delete();

    expect(buildOnPlan($task->fresh())->builds_on['blocked'])->toBeNull();
});

test('a pull request that can\'t be built on is refused before approval', function (array $pull, string $why) {
    Queue::fake();
    config()->set('testing.pull', $pull);
    [$user, , $task] = buildOnTeam();
    $plan = buildOnPlan($task);

    expect($plan->builds_on['blocked'])->toContain($why);
    $this->actingAs($user)->get(route('projects.tasks.show', [$task->project_id, $task]))->assertOk()->assertSee($why)->assertDontSee('Approve plan');
    buildOnApprove($user, $task, $plan)->assertSessionHas('error');
    expect($plan->fresh()->status)->toBe(TaskPlan::STATUS_PROPOSED);
})->with([
    'closed' => [['state' => 'closed'], 'closed without merging'],
    'a fork' => [['head' => ['ref' => 'x', 'sha' => 's', 'repo' => ['full_name' => 'alex/shop']]], 'in a fork'],
]);

test('once it has merged, the work starts from the base branch as usual', function (string $when) {
    [$user, , $task] = buildOnTeam();
    $merged = ['state' => 'closed', 'merged' => true];

    if ($when === 'before the plan') {
        config()->set('testing.pull', $merged);
    }

    $plan = buildOnPlan($task);

    if ($when === 'before approval') {
        config()->set('testing.pull', $merged);
    }

    if ($when === 'before a retry') {
        config()->set('testing.pull', ['state' => 'closed']);
        $plan->update(['status' => TaskPlan::STATUS_APPROVED, 'decided_by' => $user->id, 'decided_at' => now()]);
        $progress = fn () => $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_PENDING]);
        app(PlanImplementer::class)->run($plan, $failed = $progress());
        expect($failed->fresh()->error)->toContain('Pilot can\'t build on #2825. It was closed without merging.');

        config()->set('testing.pull', $merged);
        buildOnWrites();
        app(PlanImplementer::class)->run($plan, $progress());
    } else {
        buildOnWrites();
        buildOnApprove($user, $task, $plan)->assertSessionMissing('error');
    }

    expect($task->fresh()->pull_request_number)->toBe(2900);
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/pulls') && $r['base'] === 'develop' && ! str_contains($r['body'], 'builds on'));
})->with(['before the plan', 'before approval', 'before a retry']);

test('GitHub being down refuses the approval for now, not for good', function () {
    Queue::fake();
    [$user, , $task] = buildOnTeam();
    $plan = buildOnPlan($task);
    config()->set('testing.down', true);
    buildOnApprove($user, $task, $plan)->assertSessionHas('error');
    config()->set('testing.down', false);

    buildOnApprove($user, $task, $plan)->assertSessionMissing('error');
    expect($plan->fresh()->status)->toBe(TaskPlan::STATUS_APPROVED);
});

test('a build can read the pull request that the plan a person approved names, but not one nobody saw', function (?string $note, bool $byPerson, bool $reads) {
    [$user, , $task, $repository] = buildOnTeam(null);
    $task->plans()->create(['version' => 1, 'status' => TaskPlan::STATUS_APPROVED, 'body' => 'Build the UI on top of PR #2825.', 'decided_by' => $byPerson ? $user->id : null, 'decided_at' => now(), 'decision_note' => $note]);

    expect(app(LinkedPullRequests::class)->start($task->fresh())->names($repository, 2825))->toBe($reads);
})->with([
    'approved by a person' => [null, true, true],
    'approved by Fix and push' => [TaskPlan::FIX_AND_PUSH_NOTE, true, false],
    'approved by Pilot' => [TaskPlan::AUTOMATIC_CHECKS_NOTE, false, false],
]);

test('a plan waiting for approval names nothing', function () {
    [, , $task, $repository] = buildOnTeam(null);
    $task->plans()->create(['version' => 1, 'status' => TaskPlan::STATUS_PROPOSED, 'body' => 'Build on PR #2825.']);

    expect(app(LinkedPullRequests::class)->start($task->fresh())->names($repository, 2825))->toBeFalse();
});

test('work on a pull request that is already open doesn\'t start from another one', function () {
    [, , $task] = buildOnTeam();
    $task->update(['status' => Task::STATUS_PR_OPEN, 'branch' => 'pilot/own', 'pull_request_number' => 2901, 'pull_request_url' => 'https://github.com/acme/shop/pull/2901']);

    expect(buildOnPlan($task)->builds_on)->toBeNull();
});

test('in a task with several repositories, only the one it belongs to starts from it', function () {
    Queue::fake();
    [$user, , $task, $repository] = buildOnTeam();
    app(TaskRepositories::class)->add($task, ProjectRepository::factory()->for($task->project)->create(['full_name' => 'acme/theme']), $user);

    expect(buildOnPlan($task->fresh(), 'acme/shop#2825')->builds_on)->toMatchArray(['repository_id' => $repository->id, 'blocked' => null])
        ->and(buildOnPlan($task->fresh(), 'acme/secret#2825')->builds_on['blocked'])->toContain('isn\'t in one of this task\'s repositories');
});

test('a GitLab merge request is built on the same way', function () {
    [$user, , $task, $repository] = buildOnTeam('Build on !9');
    $connection = GitLabConnection::create([
        'organisation_id' => $task->project->organisation_id, 'user_id' => $user->id, 'host' => 'gitlab.com', 'token' => 'glpat-test', 'token_hint' => 'test',
        'gitlab_user_id' => 501, 'gitlab_username' => 'sam', 'scopes' => ['api'], 'verified_at' => now(),
    ]);
    $repository->update(['provider' => ProjectRepository::PROVIDER_GITLAB, 'github_installation_id' => null, 'github_repository_id' => null, 'gitlab_connection_id' => $connection->id, 'gitlab_host' => 'gitlab.com', 'gitlab_project_id' => 77, 'full_name' => 'group/shop']);
    $api = 'https://gitlab.com/api/v4/projects/77';
    Http::fake([
        "{$api}/merge_requests/9" => Http::response(['iid' => 9, 'title' => 'Back end', 'description' => '', 'state' => 'opened', 'draft' => true, 'author' => ['username' => 'alex'], 'source_branch' => 'back-end', 'target_branch' => 'develop', 'sha' => 'glsha', 'source_project_id' => 77, 'web_url' => 'https://gitlab.com/group/shop/-/merge_requests/9']),
        "{$api}/repository/branches/back-end" => Http::response(['name' => 'back-end', 'commit' => ['id' => 'glsha']]),
        "{$api}/repository/commits" => Http::response(['id' => 'new'], 201),
        "{$api}/merge_requests" => Http::response(['iid' => 10, 'web_url' => 'https://gitlab.com/group/shop/-/merge_requests/10', 'draft' => true], 201),
        "{$api}/*" => Http::response([], 404),
    ]);
    $plan = buildOnPlan($task->fresh(), '!9');
    buildOnWrites();

    buildOnApprove($user, $task, $plan)->assertSessionMissing('error');

    expect($task->fresh()->pull_request_number)->toBe(10);
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/merge_requests') && $r->method() === 'POST' && $r['target_branch'] === 'back-end' && str_contains($r['description'], 'This builds on !9'));
});
