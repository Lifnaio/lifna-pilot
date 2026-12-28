<?php

use App\Enums\OrganisationRole;
use App\Models\AiCredential;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\TaskRepository;
use App\Models\User;
use App\Services\AI\AnthropicChat;
use App\Services\Tasks\PlanService;
use App\Services\Tasks\RepositoryTools;
use App\Services\Tasks\TaskRepositories;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

const LEG_PULL_REQUESTS = ['shop' => 7, 'api' => 12, 'docs' => 3];

function legsReply(array $content, string $stop = 'end_turn'): Response
{
    return new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
        'content' => $content, 'stop_reason' => $stop, 'stop_sequence' => null,
        'usage' => ['input_tokens' => 100, 'output_tokens' => 50, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
    ]));
}

function legsText(string $text): Response
{
    return legsReply([['type' => 'text', 'text' => $text]]);
}

function legsChoose(array $write, string $note = ''): Response
{
    return legsReply([['type' => 'tool_use', 'id' => 'toolu_choose', 'name' => 'choose_files', 'input' => ['read' => [], 'write' => $write, 'note' => $note]]], 'tool_use');
}

/** The agent writing one file in the repository it is working in. */
function legsWrite(string $path, string $content = "changed\n"): array
{
    return [
        legsChoose([$path]),
        legsText(json_encode(['files' => [['path' => $path, 'content' => $content]], 'commit_message' => "Change {$path}", 'pull_request_title' => "Change {$path}", 'pull_request_body' => 'Part of the VAT change.', 'note' => ''])),
    ];
}

function legsClaude(Response ...$responses): ArrayObject
{
    $sent = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($sent));
    app()->instance(AnthropicChat::class, new AnthropicChat(new Client(['handler' => $stack])));

    return $sent;
}

function legsBody(ArrayObject $sent, int $index): array
{
    return json_decode((string) $sent[$index]['request']->getBody(), true);
}

/**
 * A team with a task on acme/shop (main), acme/api and acme/docs, and plan v1 waiting for approval.
 *
 * @return array{0: User, 1: Project, 2: Task, 3: array<string, ProjectRepository>}
 */
function legsTeam(array $names = ['shop', 'api', 'docs']): array
{
    $user = User::factory()->create(['name' => 'Sam']);
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => OrganisationRole::Developer, 'approves_plans' => true]);
    $organisation->aiCredentials()->create(['provider' => AiCredential::ANTHROPIC, 'api_key' => 'sk-ant-test-key', 'key_hint' => '-key']);
    $project = Project::factory()->for($organisation)->create(['name' => 'Shop']);
    $repositories = collect($names)->mapWithKeys(fn (string $name, int $i) => [$name => ProjectRepository::factory()->for($project)->create(['full_name' => "acme/{$name}", 'github_repository_id' => 555 + $i])])->all();

    $task = Task::factory()->for($project)->create(['project_repository_id' => $repositories[$names[0]]->id, 'created_by' => $user->id, 'title' => 'Show VAT', 'description' => 'Show VAT in the basket and the API.']);
    foreach (array_slice($names, 1) as $name) {
        app(TaskRepositories::class)->add($task, $repositories[$name], $user);
    }

    $reply = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE,
        'body' => "<plan>\n## acme/api\nAdd vat to the basket endpoint.\n## acme/shop\nShow it.\n## acme/docs\nNo change.\n</plan>\n<merge_order>\nacme/api\nacme/shop\n</merge_order>"]);
    app(PlanService::class)->recordFromReply($task, $reply);

    return [$user, $project, $task->fresh(), $repositories];
}

/** A task whose pull requests are already open in acme/api (#12, first to merge) and acme/shop (#7). */
function legsOpen(): array
{
    [$user, $project, $task, $repositories] = legsTeam(['shop', 'api']);

    foreach (['api', 'shop'] as $name) {
        $task->legIn($repositories[$name]->id)->update(['status' => Task::STATUS_PR_OPEN, 'branch' => "pilot/task-{$task->id}-show-vat",
            'pull_request_number' => LEG_PULL_REQUESTS[$name], 'pull_request_url' => "https://github.com/acme/{$name}/pull/".LEG_PULL_REQUESTS[$name]]);
    }

    // The pull requests exist because someone approved the plan.
    $task->latestPlan()->update(['status' => TaskPlan::STATUS_APPROVED, 'decided_by' => $user->id, 'decided_at' => now()]);

    return [$user, $project, $task->fresh(), $repositories];
}

function legsWebhook(string $event, array $payload): TestResponse
{
    $body = json_encode($payload);
    $headers = ['X-GitHub-Event' => $event, 'X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, 'whsec'), 'Content-Type' => 'application/json'];

    return test()->call('POST', route('github.webhook'), [], [], [], test()->transformHeadersToServerVars($headers), $body);
}

function legsClosed(int $repositoryId, int $number, bool $merged = true): TestResponse
{
    return legsWebhook('pull_request', ['action' => 'closed', 'repository' => ['id' => $repositoryId],
        'pull_request' => ['number' => $number, 'merged' => $merged, 'merged_at' => $merged ? '2026-12-20T17:00:00Z' : null, 'merged_by' => ['login' => 'chris']], 'sender' => ['login' => 'chris']]);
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
        'api.github.com/repos/acme/*' => function ($request) {
            [$name, $rest] = explode('/', Str::after((string) parse_url($request->url(), PHP_URL_PATH), '/repos/acme/'), 2);
            $number = LEG_PULL_REQUESTS[$name] ?? 1;
            $get = $request->method() === 'GET';

            return match (true) {
                $get && str_starts_with($rest, 'git/trees/') => Http::response(['truncated' => false, 'tree' => [['path' => 'README.md', 'type' => 'blob', 'mode' => '100644'], ['path' => "src/{$name}.php", 'type' => 'blob', 'mode' => '100644']]]),
                $rest === 'readme' => Http::response("# {$name}"),
                $get && str_starts_with($rest, 'git/ref/heads/') => Http::response(['object' => ['sha' => "head-{$name}"]]),
                $get && str_starts_with($rest, 'contents/') => str_contains($rest, "src/{$name}.php") ? Http::response("<?php // {$name}\n") : Http::response('', 404),
                $get && str_starts_with($rest, 'git/commits/') => Http::response(['tree' => ['sha' => 'tree000']]),
                $rest === 'git/trees' => Http::response(['sha' => 'tree111'], 201),
                $rest === 'git/commits' => Http::response(['sha' => "commit-{$name}"], 201),
                $rest === 'git/refs' => Http::response(['ref' => 'refs/heads/x'], 201),
                str_starts_with($rest, 'git/refs/heads/') => Http::response(['object' => ['sha' => "commit-{$name}"]]),
                $rest === 'pulls' => in_array($name, config('testing.refuse_pull_requests', []), true)
                    ? Http::response(['message' => 'Resource not accessible by integration'], 403)
                    : Http::response(['number' => $number, 'html_url' => "https://github.com/acme/{$name}/pull/{$number}", 'draft' => true], 201),
                $get && $rest === "pulls/{$number}" => Http::response(['state' => 'open', 'merged' => false, 'mergeable' => true, 'head' => ['sha' => "head-{$name}", 'ref' => 'x'], 'base' => ['ref' => 'main']]),
                $get && str_contains($rest, '/check-runs') => Http::response(['check_runs' => config("testing.check_runs.{$name}", [])]),
                $get && str_contains($rest, '/annotations') => Http::response([]),
                str_contains($rest, '/comments') => $get ? Http::response([]) : Http::response(['id' => 1], 201),
                $get && str_contains($rest, '/reviews') => Http::response([]),
                default => Http::response(['message' => 'Not Found'], 404),
            };
        },
    ]);
});

test('the plan says which repository merges first, and only the task\'s own repositories can be ordered', function () {
    [, , $task] = legsTeam();

    expect($task->legs()->map(fn (Task $leg) => $leg->repository->full_name)->all())->toBe(['acme/api', 'acme/shop', 'acme/docs'])
        ->and($task->plans()->sole()->body)->not->toContain('merge_order')
        ->and($task->messages()->sole()->body)->not->toContain('merge_order')
        ->and(AuditEvent::where('action', 'task.merge_order_set')->value('metadata'))->toMatchArray(['order' => ['acme/api', 'acme/shop', 'acme/docs']]);

    // Model output naming a repository the task doesn't work on changes nothing about which repositories it has.
    $other = ProjectRepository::factory()->for($task->project)->create(['full_name' => 'acme/payroll']);
    app(TaskRepositories::class)->order($task, ['acme/payroll', 'acme/docs']);

    expect($task->legs()->map(fn (Task $leg) => $leg->repository->full_name)->all())->toBe(['acme/docs', 'acme/api', 'acme/shop'])
        ->and($task->repositories()->whereKey($other->id)->exists())->toBeFalse();
});

test('an approved plan is carried out in each repository in merge order, with a branch and pull request in each', function () {
    [$user, $project, $task, $repositories] = legsTeam();
    $sent = legsClaude(...legsWrite('src/api.php'), ...legsWrite('src/shop.php'), ...[legsChoose([], 'The plan needs nothing here.')]);

    $this->actingAs($user)->post(route('projects.tasks.plans.approve', [$project, $task, $task->plans()->sole()]))->assertRedirect();

    $task->refresh();
    $rows = TaskRepository::where('task_id', $task->id)->get()->keyBy(fn ($row) => $row->repository->full_name);

    expect($task->status)->toBe(Task::STATUS_PR_OPEN)
        ->and($task->open_pull_requests)->toBe(2)
        ->and($task->hasOpenPullRequest())->toBeTrue()
        // The main repository's pull request is also on the task itself.
        ->and($task->pull_request_number)->toBe(7)
        ->and($rows['acme/shop']->pull_request_number)->toBe(7)
        ->and($rows['acme/api']->pull_request_number)->toBe(12)
        ->and($rows['acme/api']->pull_request_url)->toBe('https://github.com/acme/api/pull/12')
        ->and($rows['acme/api']->branch)->toBe("pilot/task-{$task->id}-show-vat")
        ->and($rows['acme/api']->status)->toBe(Task::STATUS_PR_OPEN)
        ->and($rows['acme/docs']->status)->toBe(TaskRepository::STATUS_UNCHANGED)
        ->and($rows['acme/docs']->pull_request_number)->toBeNull();

    $summary = $task->messages()->reorder('id', 'desc')->first();
    expect($summary->status)->toBe(TaskMessage::STATUS_COMPLETE)
        ->and($summary->body)->toContain('**acme/api**')->toContain('pull request #12')->toContain('**acme/shop**')->toContain('pull request #7')
        ->toContain("**acme/docs**\n\nNothing to change here");

    // Each repository is worked on by itself, in order, and told which one it is.
    expect(legsBody($sent, 0)['messages'][0]['content'])->toContain('You are now working in acme/api only')->toContain('merge order: acme/api, acme/shop, acme/docs')
        ->and(legsBody($sent, 2)['messages'][0]['content'])->toContain('You are now working in acme/shop only');

    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/repos/acme/api/pulls') && str_contains($r['body'], 'Merge in this order') && str_contains($r['body'], 'acme/api (this one)'));
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/repos/acme/shop/pulls') && str_contains($r['body'], 'acme/api: https://github.com/acme/api/pull/12'));
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/repos/acme/docs/git/refs') || str_contains($r->url(), '/repos/acme/docs/pulls'));
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/merge'));

    $this->get(route('projects.tasks.show', [$project, $task]))->assertOk()
        ->assertSee('acme/api')->assertSee('#12')->assertSee('#7')
        ->assertSee('Merge first')->assertSee('Merge after acme/api')->assertSee('No change needed');
});

test('the task stays in Writing the change until every repository is written, even after the first pull request opens', function () {
    [$user, $project, $task] = legsTeam(['shop', 'api']);
    [$chooseShop, $writeShop] = legsWrite('src/shop.php');
    $seen = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler([
        ...legsWrite('src/api.php'),
        // acme/api's pull request is open by the time the agent starts on acme/shop.
        function () use ($task, $seen, $chooseShop) {
            $seen['status'] = $task->fresh()->status;
            $seen['open'] = TaskRepository::where('task_id', $task->id)->whereNotNull('pull_request_number')->count();

            return $chooseShop;
        },
        $writeShop,
    ]));
    app()->instance(AnthropicChat::class, new AnthropicChat(new Client(['handler' => $stack])));

    $this->actingAs($user)->post(route('projects.tasks.plans.approve', [$project, $task, $task->plans()->sole()]))->assertRedirect();

    expect($seen['open'])->toBe(1)
        ->and($seen['status'])->toBe(Task::STATUS_IMPLEMENTING)
        ->and($task->fresh()->status)->toBe(Task::STATUS_PR_OPEN)
        ->and($task->fresh()->open_pull_requests)->toBe(2);
});

test('Build the rest goes only to the repository whose files are missing', function () {
    [$user, $project, $task, $repositories] = legsTeam(['shop', 'api']);
    $plan = $task->plans()->sole();
    $plan->update(['body' => "## acme/api\nChange `src/api.php`.\n## acme/shop\nChange `src/shop.php` and `src/basket.php`."]);
    legsClaude(...[...legsWrite('src/api.php'), ...legsWrite('src/shop.php'), legsText(json_encode(['paths' => [], 'leave' => []]))]);
    $this->actingAs($user)->post(route('projects.tasks.plans.approve', [$project, $task, $plan]));

    expect($task->fresh()->unbuiltFiles($plan->fresh()))->toBe(['acme/shop' => ['src/basket.php']]);
    $this->get(route('projects.tasks.show', [$project, $task]))->assertSee('Build the rest on #7')->assertSee('Pilot built 2 of the 3 files plan v1 needs.');

    $sent = legsClaude(...legsWrite('src/basket.php'));
    $this->post(route('projects.tasks.plans.rest', [$project, $task, $plan]))->assertRedirect();

    expect($sent)->toHaveCount(2)
        ->and(legsBody($sent, 0)['messages'][0]['content'])->toContain('You are now working in acme/shop only')->toContain('An earlier build left these files out')
        ->and($task->fresh()->status)->toBe(Task::STATUS_PR_OPEN)
        ->and($task->fresh()->partBuiltPlan())->toBeNull()
        ->and($task->fresh()->open_pull_requests)->toBe(2);
});

test('a failure in one repository keeps the others\' work, and trying again carries on from there', function () {
    [$user, $project, $task] = legsTeam(['shop', 'api']);
    config()->set('testing.refuse_pull_requests', ['shop']);
    legsClaude(...legsWrite('src/api.php'), ...legsWrite('src/shop.php'));

    $this->actingAs($user)->post(route('projects.tasks.plans.approve', [$project, $task, $task->plans()->sole()]));

    $failed = $task->messages()->reorder('id', 'desc')->first();
    expect($failed->status)->toBe(TaskMessage::STATUS_FAILED)
        ->and($failed->error)->toStartWith('In acme/shop: GitHub refused the change.')->toContain('trying again carries on from this one')
        ->and($task->fresh()->status)->toBe(Task::STATUS_APPROVED)
        ->and($task->fresh()->open_pull_requests)->toBe(1);

    config()->set('testing.refuse_pull_requests', []);
    $sent = legsClaude(...legsWrite('src/shop.php'));
    $this->post(route('projects.tasks.retry', [$project, $task]))->assertRedirect();

    expect($task->fresh()->status)->toBe(Task::STATUS_PR_OPEN)
        ->and($task->fresh()->open_pull_requests)->toBe(2)
        // acme/api was done the first time: no second pull request, and the agent wasn't asked about it again.
        ->and($sent)->toHaveCount(2)
        ->and(legsBody($sent, 0)['messages'][0]['content'])->toContain('You are now working in acme/shop only');
    expect(collect(Http::recorded())->filter(fn ($pair) => str_ends_with($pair[0]->url(), '/repos/acme/api/pulls'))->count())->toBe(1);
});

test('the task is done only when every pull request has merged', function () {
    [$user, $project, $task, $repositories] = legsOpen();

    legsClosed($repositories['api']->github_repository_id, 12)->assertNoContent();

    $task->refresh();
    expect($task->status)->toBe(Task::STATUS_PR_OPEN)
        ->and($task->archived_at)->toBeNull()
        ->and($task->open_pull_requests)->toBe(1)
        ->and($task->legIn($repositories['api']->id)->status)->toBe(Task::STATUS_MERGED)
        ->and($task->messages()->reorder('id', 'desc')->first()->body)->toContain('Pull request #12 in acme/api was merged by @chris')->toContain('stays open until the rest have merged: acme/shop')
        ->and(AuditEvent::where('action', 'task.merged')->latest('id')->value('metadata'))->toMatchArray(['repository' => 'acme/api', 'task_finished' => 'no'])
        ->and(AuditEvent::where('action', 'task.archived')->exists())->toBeFalse();

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertOk()->assertSee('Merged')->assertSee('#7 open');

    legsClosed($repositories['shop']->github_repository_id, 7)->assertNoContent();

    $task->refresh();
    expect($task->status)->toBe(Task::STATUS_MERGED)
        ->and($task->archived_at)->not->toBeNull()
        ->and($task->merged_at)->not->toBeNull()
        ->and($task->open_pull_requests)->toBe(0)
        ->and($task->messages()->reorder('id', 'desc')->first()->body)->toContain('Every pull request for this task has now merged')
        ->and(AuditEvent::where('action', 'task.archived')->count())->toBe(1);
});

test('a pull request closed without merging in one repository stops the task finishing', function () {
    [, , $task, $repositories] = legsOpen();

    legsClosed($repositories['api']->github_repository_id, 12, merged: false)->assertNoContent();
    legsClosed($repositories['shop']->github_repository_id, 7)->assertNoContent();

    $task->refresh();
    expect($task->status)->toBe(Task::STATUS_PR_OPEN)
        ->and($task->archived_at)->toBeNull()
        ->and($task->legIn($repositories['api']->id)->status)->toBe(Task::STATUS_PR_CLOSED)
        ->and($task->messages()->reorder('id')->skip(1)->first()->body)->toContain('in acme/api was closed without merging')->toContain("can't finish without it");
});

test('a pull request number that matches in another repository is never mistaken for the task\'s', function () {
    [, , $task, $repositories] = legsOpen();

    // #12 is acme/api's pull request; the same number in acme/shop is someone else's.
    legsClosed($repositories['shop']->github_repository_id, 12)->assertNoContent();

    expect($task->fresh()->open_pull_requests)->toBe(2)
        // Only the plan's own message is there: nothing was said about a merge.
        ->and($task->messages()->count())->toBe(1);
});

test('checks are tracked for each repository, and a failure says where it is', function () {
    [$user, $project, $task, $repositories] = legsOpen();
    config()->set('testing.check_runs.api', [['id' => 71, 'name' => 'tests', 'status' => 'completed', 'conclusion' => 'failure', 'app' => ['slug' => 'other'], 'output' => ['title' => '1 test failed', 'summary' => '', 'text' => null]]]);
    config()->set('testing.check_runs.shop', [['id' => 72, 'name' => 'lint', 'status' => 'completed', 'conclusion' => 'success', 'app' => ['slug' => 'other'], 'output' => []]]);
    // The agent answers the failure with a plan for acme/api only, which Pilot applies on its own (A17, A45).
    $sent = legsClaude(legsText("The test needs the field.\n\n<plan>\n## acme/api\nAdd the field.\n</plan>"), ...legsWrite('src/api.php'), ...[legsChoose([], 'Nothing for the shop.')]);

    $suite = fn (string $name) => ['action' => 'completed', 'repository' => ['id' => $repositories[$name]->github_repository_id],
        'check_suite' => ['id' => 3001, 'conclusion' => 'x', 'head_branch' => "pilot/task-{$task->id}-show-vat", 'head_sha' => "head-{$name}", 'pull_requests' => [['number' => LEG_PULL_REQUESTS[$name]]]]];
    legsWebhook('check_suite', $suite('shop'))->assertNoContent();
    legsWebhook('check_suite', $suite('api'))->assertNoContent();

    $task->refresh();
    $api = $task->legIn($repositories['api']->id);
    $shop = $task->legIn($repositories['shop']->id);

    expect($api->checks_state)->toBe(Task::CHECKS_PENDING)   // the fix was pushed, so its checks run again
        ->and($api->checks_sha)->toBe('commit-api')
        ->and($shop->checks_state)->toBe(Task::CHECKS_PASSING)
        ->and($task->checks_state)->toBe(Task::CHECKS_PASSING)
        ->and($task->messages()->where('source', TaskMessage::SOURCE_GITHUB)->sole()->body)->toContain('pull request #12](https://github.com/acme/api/pull/12) in acme/api')
        ->and($task->latestPlan()->wasApprovedAutomatically())->toBeTrue();

    // The fix went to acme/api's branch and nothing was pushed to acme/shop.
    Http::assertSent(fn ($r) => $r->method() === 'PATCH' && str_contains($r->url(), '/repos/acme/api/git/refs/heads/'));
    Http::assertNotSent(fn ($r) => $r->method() !== 'GET' && str_contains($r->url(), '/repos/acme/shop/git/'));
    expect(legsBody($sent, 0)['system'][0]['text'])->toContain('open pull request in more than one repository')->toContain('acme/api #12');
});

test('a failing check in one repository shows there with its own Fix with Pilot', function () {
    [$user, $project, $task, $repositories] = legsOpen();
    // Opening the task reads each pull request's checks, in case a webhook was missed. Here the agent answers without a plan, so the failure is left for a person.
    config()->set('testing.check_runs.api', [['id' => 71, 'name' => 'tests', 'status' => 'completed', 'conclusion' => 'failure', 'app' => ['slug' => 'other'], 'output' => ['title' => '', 'summary' => '', 'text' => null]]]);
    config()->set('testing.check_runs.shop', [['id' => 72, 'name' => 'lint', 'status' => 'completed', 'conclusion' => 'success', 'app' => ['slug' => 'other'], 'output' => []]]);
    legsClaude(legsText('The tests fail because of the missing field.'));

    // Finding the failure starts the fix, so the first page says so on that repository in place of the button.
    $first = $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertOk()->assertDontSee('data-fix-with-pilot', false);
    expect(substr_count($first->getContent(), 'data-fix-under-way'))->toBe(1);

    $page = $this->get(route('projects.tasks.show', [$project, $task]))->assertOk()->assertDontSee('data-fix-under-way', false);

    $page->assertSee('data-task-repository="'.$repositories['api']->id.'" data-checks="failing"', false)
        ->assertSee('data-task-repository="'.$repositories['shop']->id.'" data-checks="passing"', false)
        ->assertSeeText('1 check failed')->assertSee('data-failing-checks', false);
    // Once in the conversation and once in Task details, both for acme/api.
    expect(substr_count($page->getContent(), 'data-fix-with-pilot'))->toBe(2);

    legsClaude(legsText('Looking.'));
    $this->post(route('projects.tasks.messages.store', [$project, $task]), ['fix_and_push' => 1, 'repository_id' => $repositories['api']->id])->assertRedirect();

    expect($task->messages()->where('role', TaskMessage::ROLE_USER)->whereNull('source')->sole()->body)->toBe('Fix the failing checks on the pull request in acme/api and push the fix.');
});

test('a fix asked for in one repository isn\'t shown on another that is failing too', function () {
    [$user, $project, $task, $repositories] = legsOpen();
    config()->set('services.github.app_id', null);
    foreach (['api', 'shop'] as $name) {
        $task->legIn($repositories[$name]->id)->update(['checks_state' => Task::CHECKS_FAILING, 'checks_sha' => "head-{$name}", 'checks_failing' => 'tests']);
    }
    $task->messages()->create(['role' => TaskMessage::ROLE_USER, 'user_id' => $user->id, 'fix_and_push' => true, 'body' => 'Fix the failing checks on the pull request in acme/api and push the fix.']);
    $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_PENDING]);

    $page = $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertOk()->assertDontSee('data-fix-with-pilot', false);
    expect(substr_count($page->getContent(), 'data-fix-under-way'))->toBe(1)
        ->and(substr_count($page->getContent(), 'data-fix-after'))->toBe(1);

    // Pressing it for the repository being fixed shows the fix; for the other one it has to wait.
    $press = fn (string $name) => $this->post(route('projects.tasks.messages.store', [$project, $task]), ['fix_and_push' => 1, 'repository_id' => $repositories[$name]->id]);
    $press('api')->assertSessionHas('status')->assertSessionMissing('composer_error');
    $press('shop')->assertSessionHas('composer_error');
});

test('the agent can read each of the task\'s repositories, and no other', function () {
    [, , $task, $repositories] = legsTeam(['shop', 'api']);
    $tools = app(RepositoryTools::class)->start($repositories['shop'])->alongside([[$repositories['api'], null]]);

    $definition = collect($tools->definitions())->firstWhere('name', 'read_file');
    expect($definition['inputSchema']['properties']['repository']['enum'])->toBe(['acme/shop', 'acme/api'])
        ->and($tools->run('read_file', ['path' => 'src/api.php', 'repository' => 'acme/api'])['content'])->toContain('// api')
        ->and($tools->run('read_file', ['path' => 'src/shop.php'])['content'])->toContain('// shop')
        ->and($tools->run('read_file', ['path' => 'src/shop.php', 'repository' => 'acme/payroll']))->toMatchArray(['error' => true]);
    Http::assertNotSent(fn ($r) => str_contains($r->url(), 'payroll'));

    // A task with one repository offers no such choice.
    expect(collect(app(RepositoryTools::class)->start($repositories['shop'])->definitions())->firstWhere('name', 'read_file')['inputSchema']['properties'])->not->toHaveKey('repository');
});

test('another team\'s webhook can\'t finish a repository of this task', function () {
    [, , $task, $repositories] = legsOpen();
    $theirs = ProjectRepository::factory()->for(Project::factory()->for(Organisation::factory()->create())->create())->create(['full_name' => 'rival/api', 'github_repository_id' => 9001]);

    legsClosed(9001, 12)->assertNoContent();

    expect($task->fresh()->open_pull_requests)->toBe(2)
        ->and($task->legIn($repositories['api']->id)->status)->toBe(Task::STATUS_PR_OPEN);
});

test('people set the merge order until the first pull request opens, and viewers can\'t', function () {
    [$user, $project, $task, $repositories] = legsTeam(['shop', 'api']);
    $order = fn () => $task->fresh()->legs()->map(fn (Task $leg) => $leg->repository->full_name)->all();
    expect($order())->toBe(['acme/api', 'acme/shop']);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertOk()
        ->assertSee('Merge first')->assertSee('Merge after acme/api')->assertSee('Merge acme/shop earlier');

    $this->post(route('projects.tasks.repositories.move', [$project, $task]), ['repository_id' => $repositories['shop']->id, 'direction' => 'earlier'])->assertRedirect();
    expect($order())->toBe(['acme/shop', 'acme/api'])
        ->and(AuditEvent::where('action', 'task.merge_order_set')->latest('id')->first()->actor_id)->toBe($user->id);

    // A repository that isn't on the task can't be slipped into the order.
    $other = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/payroll']);
    $this->post(route('projects.tasks.repositories.move', [$project, $task]), ['repository_id' => $other->id, 'direction' => 'earlier'])->assertNotFound();

    $viewer = User::factory()->create();
    $project->organisation->members()->attach($viewer->id, ['role' => OrganisationRole::Viewer]);
    $this->actingAs($viewer)->post(route('projects.tasks.repositories.move', [$project, $task]), ['repository_id' => $repositories['api']->id, 'direction' => 'earlier'])->assertForbidden();

    // Once a pull request is open it has told reviewers the order, so the order stays.
    $task->legIn($repositories['shop']->id)->update(['status' => Task::STATUS_PR_OPEN, 'branch' => 'b', 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7']);
    $this->actingAs($user)->post(route('projects.tasks.repositories.move', [$project, $task]), ['repository_id' => $repositories['api']->id, 'direction' => 'earlier'])->assertSessionHas('error');
    expect($order())->toBe(['acme/shop', 'acme/api']);
    $this->get(route('projects.tasks.show', [$project, $task]))->assertDontSee('data-move-repository', false);
});

test('review is coordinated: the task is ready to merge only when every pull request is approved', function () {
    [$user, $project, $task, $repositories] = legsOpen();
    $task->legIn($repositories['api']->id)->recordReview('chris', Task::REVIEW_APPROVED, '2026-12-20T10:00:00Z');

    expect($task->fresh()->reviewState())->toBeNull();

    $task->legIn($repositories['shop']->id)->recordReview('dana', Task::REVIEW_APPROVED, '2026-12-20T11:00:00Z');

    expect($task->fresh()->reviewState())->toBe(Task::REVIEW_APPROVED)
        ->and($task->fresh()->reviewers(Task::REVIEW_APPROVED))->toBe(['chris', 'dana']);
    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('0 of 2 merged, approved by @chris and @dana', false)->assertSee('Merge acme/api first.');

    $task->legIn($repositories['api']->id)->recordReview('sam', Task::REVIEW_CHANGES_REQUESTED);
    expect($task->fresh()->reviewState())->toBe(Task::REVIEW_CHANGES_REQUESTED);
});

test('a follow-up plan adds commits only to open pull requests, and never reopens a merged repository', function () {
    [$user, $project, $task, $repositories] = legsOpen();
    legsClosed($repositories['api']->github_repository_id, 12)->assertNoContent();

    $reply = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => "<plan>\n## acme/shop\nTweak the label.\n</plan>"]);
    $plan = app(PlanService::class)->recordFromReply($task->fresh(), $reply);
    $sent = legsClaude(...legsWrite('src/shop.php'));

    $this->actingAs($user)->post(route('projects.tasks.plans.approve', [$project, $task, $plan]))->assertRedirect();

    expect($task->messages()->reorder('id', 'desc')->first()->body)->toContain("**acme/api**\n\nAlready merged")->toContain('pushed')
        ->and($sent)->toHaveCount(2)
        ->and($task->fresh()->open_pull_requests)->toBe(1);
    Http::assertSent(fn ($r) => $r->method() === 'PATCH' && str_contains($r->url(), '/repos/acme/shop/git/refs/heads/'));
    Http::assertNotSent(fn ($r) => $r->method() !== 'GET' && str_contains($r->url(), '/repos/acme/api/'));
});

test('while Pilot writes a multi-repository change, the conversation lists each repository and where it is', function () {
    [$user, $project, $task, $repositories] = legsTeam(['shop', 'api']);
    $plan = $task->plans()->sole();
    $plan->update(['status' => 'approved', 'decided_by' => $user->id, 'decided_at' => now()]);
    $task->update(['status' => Task::STATUS_IMPLEMENTING]);
    // Merge order puts acme/api first: its part of this plan is written, and acme/shop is under way.
    TaskRepository::where('task_id', $task->id)->where('project_repository_id', $repositories['api']->id)->update(['implemented_plan_id' => $plan->id]);
    $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_PENDING, 'body' => 'Writing src/shop.php (1 of 2)']);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('Implementing plan v1')
        ->assertSeeInOrder(['Done: ', 'acme/api', 'In progress: ', 'acme/shop', 'Writing src/shop.php (1 of 2)']);
});
