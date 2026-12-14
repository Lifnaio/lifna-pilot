<?php

use App\Enums\OrganisationRole;
use App\Models\AiCredential;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Services\AI\AnthropicChat;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Http;

function issueTeam(OrganisationRole $role = OrganisationRole::Developer): array
{
    $user = User::factory()->create(['name' => 'Sam']);
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role, 'approves_plans' => true]);
    $organisation->aiCredentials()->create(['provider' => AiCredential::ANTHROPIC, 'api_key' => 'sk-ant-test-key', 'key_hint' => '-key']);
    $project = Project::factory()->for($organisation)->create(['name' => 'Shop']);
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);

    return [$user, $project, $repository];
}

function issuePayload(int $number, array $overrides = []): array
{
    return array_replace([
        'number' => $number,
        'title' => "Issue {$number}",
        'body' => 'Checkout breaks when the basket is empty.',
        'html_url' => "https://github.com/acme/shop/issues/{$number}",
        'user' => ['login' => 'octocat'],
        'labels' => [['name' => 'bug']],
        'comments' => 2,
        'updated_at' => '2026-12-12T10:00:00Z',
    ], $overrides);
}

function fakeIssueClaude(): ArrayObject
{
    $sent = new ArrayObject;
    $reply = new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
        'content' => [['type' => 'text', 'text' => 'Should an empty basket show a message?']],
        'stop_reason' => 'end_turn', 'stop_sequence' => null,
        'usage' => ['input_tokens' => 100, 'output_tokens' => 20, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
    ]));
    $stack = HandlerStack::create(new MockHandler([$reply, clone $reply]));
    $stack->push(Middleware::history($sent));
    app()->instance(AnthropicChat::class, new AnthropicChat(new Client(['handler' => $stack])));

    return $sent;
}

beforeEach(function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    config()->set('services.github', [
        'app_id' => '12345', 'app_slug' => 'pilot', 'client_id' => 'Iv1', 'client_secret' => 'x',
        'private_key' => base64_encode($pem), 'api_url' => 'https://api.github.com', 'web_url' => 'https://github.com',
    ]);

    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test'], 201),
        'api.github.com/repos/acme/shop/issues/12' => Http::response(issuePayload(12, ['title' => 'Empty basket crashes checkout'])),
        'api.github.com/repos/acme/shop/issues/13' => Http::response(issuePayload(13, ['pull_request' => ['url' => 'x']])),
        'api.github.com/repos/acme/shop/issues/99' => Http::response(['message' => 'Not Found'], 404),
        'api.github.com/repos/acme/shop/issues*' => Http::response([
            issuePayload(12, ['title' => 'Empty basket crashes checkout']),
            issuePayload(13, ['title' => 'Fix checkout (PR)', 'pull_request' => ['url' => 'x']]),
            issuePayload(14, ['title' => 'Add gift wrap']),
        ]),
        'api.github.com/repos/acme/shop/git/trees/*' => Http::response(['truncated' => false, 'tree' => [['path' => 'composer.json', 'type' => 'blob']]]),
        'api.github.com/repos/acme/shop/readme' => Http::response('# Shop'),
    ]);
});

test('a developer sees open issues, without pull requests', function () {
    [$user, $project] = issueTeam();

    $this->actingAs($user)->get(route('projects.issues.index', $project))
        ->assertOk()
        ->assertSee('Empty basket crashes checkout')
        ->assertSee('Add gift wrap')
        ->assertDontSee('Fix checkout (PR)')
        ->assertSee('#12 by octocat', false);

    Http::assertSent(fn ($r) => str_contains($r->url(), '/repos/acme/shop/issues?') && $r['state'] === 'open' && $r->hasHeader('Authorization', 'Bearer ghs_test'));
});

test('importing an issue starts a task with the issue as the first message', function () {
    [$user, $project, $repository] = issueTeam();
    $sent = fakeIssueClaude();

    $response = $this->actingAs($user)->post(route('projects.issues.store', $project), ['repository_id' => $repository->id, 'number' => 12]);

    $task = Task::sole();
    $response->assertRedirect(route('projects.tasks.show', [$project, $task]));

    expect($task->title)->toBe('Empty basket crashes checkout')
        ->and($task->source)->toBe(Task::SOURCE_GITHUB_ISSUE)
        ->and($task->external_id)->toBe('acme/shop#12')
        ->and($task->external_url)->toBe('https://github.com/acme/shop/issues/12')
        ->and($task->project_repository_id)->toBe($repository->id)
        ->and($task->created_by)->toBe($user->id)
        ->and($task->description)->toContain('Picked up from GitHub issue acme/shop#12, opened by @octocat.')->toContain('Labels: bug')->toContain('Checkout breaks when the basket is empty.')
        ->and($task->messages()->sole()->body)->toBe('Should an empty basket show a message?')
        ->and(AuditEvent::where('action', 'task.created')->value('metadata'))->toMatchArray(['source' => 'github_issue', 'external_id' => 'acme/shop#12']);

    $first = json_decode((string) $sent[0]['request']->getBody(), true)['messages'][0]['content'];
    expect($first)->toStartWith('Task: Empty basket crashes checkout')->toContain('Checkout breaks when the basket is empty.');

    $this->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('GitHub issue acme/shop#12')
        ->assertSee('https://github.com/acme/shop/issues/12', false)
        ->assertSee('Picked up by');

    $this->get(route('projects.issues.index', $project))->assertSee('Open task');
});

test('importing the same issue twice opens the existing task', function () {
    [$user, $project, $repository] = issueTeam();
    fakeIssueClaude();

    $this->actingAs($user)->post(route('projects.issues.store', $project), ['repository_id' => $repository->id, 'number' => 12]);
    $this->post(route('projects.issues.store', $project), ['repository_id' => $repository->id, 'number' => 12])
        ->assertRedirect(route('projects.tasks.show', [$project, Task::sole()]));

    expect(Task::count())->toBe(1);
});

test('pull requests and missing issues are not imported', function (int $number) {
    [$user, $project, $repository] = issueTeam();

    $this->actingAs($user)->post(route('projects.issues.store', $project), ['repository_id' => $repository->id, 'number' => $number])
        ->assertSessionHas('error');

    expect(Task::count())->toBe(0);
})->with([13, 99]);

test('a GitHub permission error says the app needs Issues access', function () {
    [$user, $project, $repository] = issueTeam();
    $repository->update(['full_name' => 'acme/locked']);
    Http::fake(['api.github.com/repos/acme/locked/issues*' => Http::response(['message' => 'Resource not accessible by integration'], 403)]);

    $this->actingAs($user)->get(route('projects.issues.index', $project))
        ->assertOk()
        ->assertSee('needs read access to Issues');
});

test('reviewers and viewers cannot import issues', function (OrganisationRole $role) {
    [$user, $project, $repository] = issueTeam($role);

    $this->actingAs($user)->get(route('projects.issues.index', $project))->assertForbidden();
    $this->post(route('projects.issues.store', $project), ['repository_id' => $repository->id, 'number' => 12])->assertForbidden();
})->with([OrganisationRole::Reviewer, OrganisationRole::Viewer]);

test('people outside the team cannot list or import issues', function () {
    [, $project, $repository] = issueTeam();
    $outsider = User::factory()->create();

    $this->actingAs($outsider)->get(route('projects.issues.index', $project))->assertNotFound();
    $this->post(route('projects.issues.store', $project), ['repository_id' => $repository->id, 'number' => 12])->assertNotFound();

    expect(Task::count())->toBe(0);
});

test('an issue cannot be imported through another team\'s repository', function () {
    [$user, $project] = issueTeam();
    [, , $otherRepository] = issueTeam();

    $this->actingAs($user)->post(route('projects.issues.store', $project), ['repository_id' => $otherRepository->id, 'number' => 12])
        ->assertNotFound();

    expect(Task::count())->toBe(0);
});

test('the pull request for an imported issue closes it on merge, or only refers to it when turned off', function (bool $close, string $keyword) {
    [$user, $project, $repository] = issueTeam();
    $repository->update(['close_issue_on_merge' => $close]);
    $replies = [
        ['text' => "Plan below.\n\n<plan>\nHandle the empty basket.\n</plan>"],
        ['tool_use' => ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'choose_files', 'input' => ['read' => ['composer.json'], 'write' => ['src/Checkout.php'], 'note' => '']]],
        ['text' => json_encode(['files' => [['path' => 'src/Checkout.php', 'content' => '<?php']], 'commit_message' => 'Fix', 'pull_request_title' => 'Fix empty basket', 'pull_request_body' => 'Handles an empty basket.', 'note' => ''])],
    ];
    $stack = HandlerStack::create(new MockHandler(array_map(fn ($r) => new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
        'content' => [$r['tool_use'] ?? ['type' => 'text', 'text' => $r['text']]], 'stop_reason' => isset($r['tool_use']) ? 'tool_use' : 'end_turn', 'stop_sequence' => null,
        'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
    ])), $replies)));
    app()->instance(AnthropicChat::class, new AnthropicChat(new Client(['handler' => $stack])));
    Http::fake([
        'api.github.com/repos/acme/shop/contents/*' => Http::response('{}'),
        'api.github.com/repos/acme/shop/git/ref/heads/*' => Http::response(['object' => ['sha' => 'base111']]),
        'api.github.com/repos/acme/shop/git/commits/base111' => Http::response(['tree' => ['sha' => 'tree000']]),
        'api.github.com/repos/acme/shop/git/trees' => Http::response(['sha' => 'tree111'], 201),
        'api.github.com/repos/acme/shop/git/commits' => Http::response(['sha' => 'commit222'], 201),
        'api.github.com/repos/acme/shop/git/refs' => Http::response(['ref' => 'x'], 201),
        'api.github.com/repos/acme/shop/pulls' => Http::response(['number' => 7, 'html_url' => 'https://github.com/acme/shop/pull/7'], 201),
    ]);

    $this->actingAs($user)->post(route('projects.issues.store', $project), ['repository_id' => $repository->id, 'number' => 12]);
    $task = Task::sole();
    $reviewer = User::factory()->create();
    $project->organisation->members()->attach($reviewer->id, ['role' => OrganisationRole::Reviewer, 'approves_plans' => true]);
    $this->actingAs($reviewer)->post(route('projects.tasks.plans.approve', [$project, $task, $task->plans()->sole()]));

    expect($task->fresh()->status)->toBe(Task::STATUS_PR_OPEN);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/pulls') && str_contains($r['body'], "{$keyword} #12"));
})->with(['closes by default' => [true, 'Closes'], 'refers when off' => [false, 'Refs']]);

test('the project page groups pick-up sources in one menu', function () {
    [$user, $project] = issueTeam();

    $this->actingAs($user)->get(route('projects.show', $project))
        ->assertOk()
        ->assertSee('data-pick-up-menu', false)
        ->assertSee(route('projects.issues.index', $project), false)
        ->assertDontSee(route('projects.jira.index', $project), false);

    $project->organisation->update(['jira_cloud_id' => 'cloud-1', 'jira_site_url' => 'https://acme.atlassian.net', 'jira_site_name' => 'acme']);

    $this->actingAs($user)->get(route('projects.show', $project))
        ->assertSee(route('projects.jira.index', $project), false);
});

test('the pick-up menu is hidden until a repository is linked', function () {
    [$user, $project, $repository] = issueTeam();
    $repository->delete();

    $this->actingAs($user)->get(route('projects.show', $project))
        ->assertOk()
        ->assertDontSee('data-pick-up-menu', false);
});
