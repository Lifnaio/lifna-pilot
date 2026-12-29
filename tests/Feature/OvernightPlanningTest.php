<?php

use App\Enums\OrganisationRole;
use App\Models\AiCredential;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\User;
use App\Services\AI\AnthropicChat;
use App\Services\Reports\SpendReport;
use App\Services\Tasks\OvernightPlanner;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Http;

function batchJson(string $status = 'in_progress', string $id = 'msgbatch_1'): Response
{
    return new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => $id, 'type' => 'message_batch', 'processing_status' => $status,
        'request_counts' => ['processing' => $status === 'ended' ? 0 : 1, 'succeeded' => $status === 'ended' ? 1 : 0, 'errored' => 0, 'canceled' => 0, 'expired' => 0],
        'created_at' => '2026-12-13T18:00:00Z', 'expires_at' => '2026-12-14T18:00:00Z',
        'ended_at' => $status === 'ended' ? '2026-12-13T19:00:00Z' : null, 'archived_at' => null, 'cancel_initiated_at' => null,
        'results_url' => $status === 'ended' ? "https://api.anthropic.com/v1/messages/batches/{$id}/results" : null,
    ]));
}

function batchResults(string $customId, array $result): Response
{
    return new Response(200, ['Content-Type' => 'application/x-jsonl'], json_encode(['custom_id' => $customId, 'result' => $result])."\n");
}

function batchSucceeded(string $text): array
{
    return ['type' => 'succeeded', 'message' => [
        'id' => 'msg_b', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
        'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn', 'stop_sequence' => null,
        'usage' => ['input_tokens' => 1_000_000, 'output_tokens' => 0, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
    ]];
}

function overnightClaude(Response ...$responses): ArrayObject
{
    $sent = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($sent));
    app()->instance(AnthropicChat::class, new AnthropicChat(new Client(['handler' => $stack])));

    return $sent;
}

function overnightTeam(): array
{
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => OrganisationRole::Owner]);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);
    $organisation->aiCredentials()->create(['provider' => AiCredential::ANTHROPIC, 'api_key' => 'sk-ant-test', 'key_hint' => 'test']);

    return [$user, $project, $repository];
}

beforeEach(function () {
    config()->set('services.github', ['app_id' => null]);
});

test('a task planned overnight is sent to the batch API instead of answered straight away', function () {
    [$user, $project, $repository] = overnightTeam();
    $sent = overnightClaude(batchJson());

    $this->actingAs($user)->post(route('projects.tasks.store', $project), [
        'title' => 'Docs', 'description' => 'Add CLAUDE.md', 'repository_id' => $repository->id, 'overnight' => '1',
    ])->assertRedirect();

    $reply = TaskMessage::sole();
    $request = $sent[0]['request'];
    $body = json_decode((string) $request->getBody(), true);
    expect($reply->status)->toBe(TaskMessage::STATUS_QUEUED)
        ->and($reply->batch_id)->toBe('msgbatch_1')
        ->and((string) $request->getUri())->toStartWith('https://api.anthropic.com/v1/messages/batches')
        ->and($body['requests'][0]['custom_id'])->toBe("reply-{$reply->id}")
        ->and($body['requests'][0]['params']['model'])->toBe('claude-opus-5-6')
        ->and($body['requests'][0]['params']['output_config']['effort'])->toBe('medium')
        ->and($body['requests'][0]['params']['messages'][0]['content'])->toContain('Add CLAUDE.md')
        // A batch is one call, so it can't run repository tools and carry on.
        ->and($body['requests'][0]['params'])->not->toHaveKey('tools')
        // The Batches API rejects refusal fallbacks, which failed every overnight request.
        ->and($body['requests'][0]['params'])->not->toHaveKey('fallbacks')
        ->and($request->getHeaderLine('anthropic-beta'))->not->toContain('server-side-fallback')
        ->and($body['requests'][0]['params']['system'][0]['text'])->not->toContain('find_files');

    $task = Task::sole();
    $this->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('Planning overnight')->assertSee('Reply now');
    $this->get(route('dashboard'))->assertSee('1 planning overnight');

    $this->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'hello'])
        ->assertSessionHas('composer_error', fn ($m) => str_contains($m, 'planning this overnight'));
});

test('a finished batch fills in the reply and records a plan, and is billed at half price', function () {
    [$user, $project, $repository] = overnightTeam();
    overnightClaude(batchJson());
    $this->actingAs($user)->post(route('projects.tasks.store', $project), ['title' => 'Docs', 'description' => 'x', 'repository_id' => $repository->id, 'overnight' => '1']);
    $reply = TaskMessage::sole();

    overnightClaude(batchJson('in_progress'));
    expect(app(OvernightPlanner::class)->poll())->toBe(0)
        ->and($reply->fresh()->status)->toBe(TaskMessage::STATUS_QUEUED);

    overnightClaude(batchJson('ended'), batchResults("reply-{$reply->id}", batchSucceeded("Plan:\n\n<plan>\nAdd CLAUDE.md\n</plan>")));
    $this->artisan('pilot:poll-overnight')->assertSuccessful();

    $reply->refresh();
    $task = Task::sole();
    expect($reply->status)->toBe(TaskMessage::STATUS_COMPLETE)
        ->and($reply->body)->toContain('Plan:')
        ->and($task->plans()->sole()->body)->toBe('Add CLAUDE.md')
        ->and($task->fresh()->status)->toBe(Task::STATUS_PLAN_READY)
        // 1M input tokens on Opus is $4; through the batch API it's $2.
        ->and($reply->estimatedCost())->toBe(2.0)
        ->and(app(SpendReport::class)->monthToDate($project->organisation))->toBe(2.0);
});

test('opening the task collects a finished reply, at most once a minute', function () {
    [$user, $project, $repository] = overnightTeam();
    overnightClaude(batchJson());
    $this->actingAs($user)->post(route('projects.tasks.store', $project), ['title' => 'Docs', 'description' => 'x', 'repository_id' => $repository->id, 'overnight' => '1']);
    $reply = TaskMessage::sole();
    $task = Task::sole();

    $sent = overnightClaude(batchJson('ended'), batchResults("reply-{$reply->id}", batchSucceeded('Which file?')));
    $this->get(route('projects.tasks.show', [$project, $task]))->assertSee('Which file?');
    $this->get(route('projects.tasks.show', [$project, $task]))->assertOk();

    expect($sent)->toHaveCount(2);
});

test('reply now cancels the wait and answers at the normal price', function () {
    [$user, $project, $repository] = overnightTeam();
    overnightClaude(batchJson());
    $this->actingAs($user)->post(route('projects.tasks.store', $project), ['title' => 'Docs', 'description' => 'x', 'repository_id' => $repository->id, 'overnight' => '1']);
    $task = Task::sole();

    $sent = overnightClaude(batchJson('canceling'), new Response(200, ['Content-Type' => 'application/json'], json_encode(batchSucceeded('Straight away')['message'])));
    $this->post(route('projects.tasks.reply-now', [$project, $task]))->assertRedirect();

    $reply = TaskMessage::sole();
    expect($reply->status)->toBe(TaskMessage::STATUS_COMPLETE)
        ->and($reply->body)->toBe('Straight away')
        ->and($reply->batch_id)->toBeNull()
        ->and($reply->estimatedCost())->toBe(4.0)
        ->and((string) $sent[0]['request']->getUri())->toContain('/v1/messages/batches/msgbatch_1/cancel')
        ->and((string) $sent[1]['request']->getUri())->toStartWith('https://api.anthropic.com/v1/messages');

    // A result arriving later for the cancelled batch is ignored.
    overnightClaude();
    expect(app(OvernightPlanner::class)->poll())->toBe(0);
});

test('expired and errored batch results fail the reply so it can be retried', function (string $type) {
    [$user, $project, $repository] = overnightTeam();
    overnightClaude(batchJson());
    $this->actingAs($user)->post(route('projects.tasks.store', $project), ['title' => 'Docs', 'description' => 'x', 'repository_id' => $repository->id, 'overnight' => '1']);
    $reply = TaskMessage::sole();

    $result = $type === 'errored' ? ['type' => 'errored', 'error' => ['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'x']]] : ['type' => 'expired'];
    overnightClaude(batchJson('ended'), batchResults("reply-{$reply->id}", $result));
    app(OvernightPlanner::class)->poll();

    expect($reply->fresh()->status)->toBe(TaskMessage::STATUS_FAILED);
    $this->get(route('projects.tasks.show', [$project, Task::sole()]))->assertSee('Try again');
})->with(['expired', 'errored']);

test('the batch service rejecting the request fails the reply visibly', function () {
    [$user, $project, $repository] = overnightTeam();
    overnightClaude(new Response(500, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"api_error","message":"down"}}'), new Response(500), new Response(500));

    $this->actingAs($user)->post(route('projects.tasks.store', $project), ['title' => 'Docs', 'description' => 'x', 'repository_id' => $repository->id, 'overnight' => '1']);

    expect(TaskMessage::sole())->status->toBe(TaskMessage::STATUS_FAILED)->error->toContain('could not be queued');
});

test('when Anthropic rejects the overnight request, owners and admins see its reason and others see only the summary', function () {
    [$owner, $project, $repository] = overnightTeam();
    overnightClaude(new Response(400, ['Content-Type' => 'application/json', 'request-id' => 'req_abc'], json_encode([
        'type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'requests.0.params.fallbacks: Extra inputs are not permitted'],
    ])));

    $this->actingAs($owner)->post(route('projects.tasks.store', $project), ['title' => 'Docs', 'description' => 'x', 'repository_id' => $repository->id, 'overnight' => '1']);

    $reply = TaskMessage::sole();
    expect($reply->status)->toBe(TaskMessage::STATUS_FAILED)
        ->and($reply->error)->toBe('The overnight request could not be queued. Try again.')
        ->and($reply->error_detail)->toBe('Anthropic returned 400 (invalid_request_error): requests.0.params.fallbacks: Extra inputs are not permitted. Request ID req_abc.');

    $task = Task::sole();
    $this->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('could not be queued')->assertSee('Extra inputs are not permitted')->assertSee('req_abc');

    $developer = User::factory()->create();
    $project->organisation->members()->attach($developer->id, ['role' => OrganisationRole::Developer]);
    $this->actingAs($developer)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('could not be queued')->assertDontSee('Extra inputs are not permitted');
});

test('an errored batch result keeps Anthropic\'s reason for owners and admins', function () {
    [$user, $project, $repository] = overnightTeam();
    overnightClaude(batchJson());
    $this->actingAs($user)->post(route('projects.tasks.store', $project), ['title' => 'Docs', 'description' => 'x', 'repository_id' => $repository->id, 'overnight' => '1']);
    $reply = TaskMessage::sole();

    overnightClaude(batchJson('ended'), batchResults("reply-{$reply->id}", ['type' => 'errored', 'error' => ['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'prompt is too long']]]));
    app(OvernightPlanner::class)->poll();

    expect($reply->fresh())->error->toBe('The overnight request failed. Try again.')
        ->error_detail->toBe('Anthropic could not run the request (invalid_request_error): prompt is too long');
});

test('people who cannot chat cannot skip the overnight wait, and outsiders get a 404', function () {
    [$owner, $project, $repository] = overnightTeam();
    overnightClaude(batchJson());
    $this->actingAs($owner)->post(route('projects.tasks.store', $project), ['title' => 'Docs', 'description' => 'x', 'repository_id' => $repository->id, 'overnight' => '1']);
    $task = Task::sole();

    $viewer = User::factory()->create();
    $project->organisation->members()->attach($viewer->id, ['role' => OrganisationRole::Viewer]);
    $this->actingAs($viewer)->post(route('projects.tasks.reply-now', [$project, $task]))->assertForbidden();
    $this->actingAs($viewer)->get(route('projects.tasks.show', [$project, $task]))->assertDontSee('Reply now');

    $this->actingAs(User::factory()->create())->post(route('projects.tasks.reply-now', [$project, $task]))->assertNotFound();
    expect(TaskMessage::sole()->status)->toBe(TaskMessage::STATUS_QUEUED);
});

test('imported issues and tickets can be planned overnight too', function () {
    [$user, $project, $repository] = overnightTeam();
    $sent = overnightClaude(batchJson());
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs'], 201),
        'api.github.com/repos/acme/shop/issues/5' => Http::response(['number' => 5, 'title' => 'Bug', 'body' => 'b', 'html_url' => 'https://github.com/acme/shop/issues/5', 'user' => ['login' => 'sam'], 'labels' => [], 'comments' => 0, 'updated_at' => '2026-12-12T00:00:00Z']),
        '*' => Http::response([], 404),
    ]);
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    config()->set('services.github', ['app_id' => '1', 'app_slug' => 'p', 'client_id' => 'c', 'client_secret' => 's', 'private_key' => base64_encode($pem), 'api_url' => 'https://api.github.com', 'web_url' => 'https://github.com']);

    $this->actingAs($user)->post(route('projects.issues.store', $project), ['repository_id' => $repository->id, 'number' => 5, 'overnight' => '1'])->assertRedirect();

    expect(TaskMessage::sole()->status)->toBe(TaskMessage::STATUS_QUEUED)
        ->and((string) $sent[0]['request']->getUri())->toContain('/v1/messages/batches');
});
