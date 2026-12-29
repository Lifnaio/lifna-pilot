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
use App\Services\Tasks\AgentReplier;
use App\Services\Tasks\TaskAttention;
use App\Services\Tasks\UnfinishedReply;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Http;

const UNFINISHED_PROMISE = 'I\'ll investigate both repositories to see where the export is built.';

function unfinishedTeam(): array
{
    $user = User::factory()->create(['name' => 'Sam']);
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => OrganisationRole::Developer, 'approves_plans' => true]);
    $organisation->aiCredentials()->create(['provider' => AiCredential::ANTHROPIC, 'api_key' => 'sk-ant-test-key', 'key_hint' => '-key']);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);

    return [$user, $project, $repository];
}

function unfinishedTurn(string $text, ?array $tool = null): Response
{
    return new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
        'content' => [['type' => 'text', 'text' => $text], ...($tool ? [['type' => 'tool_use', 'id' => 'toolu_'.$tool[0], 'name' => $tool[0], 'input' => $tool[1]]] : [])],
        'stop_reason' => $tool ? 'tool_use' : 'end_turn', 'stop_sequence' => null,
        'usage' => ['input_tokens' => 100, 'output_tokens' => 10, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
    ]));
}

function unfinishedClaude(Response ...$turns): ArrayObject
{
    $sent = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler($turns));
    $stack->push(Middleware::history($sent));
    app()->instance(AnthropicChat::class, new AnthropicChat(new Client(['handler' => $stack])));

    return $sent;
}

function unfinishedStart($test, User $user, Project $project, ProjectRepository $repository): Task
{
    $test->actingAs($user)->post(route('projects.tasks.store', $project), ['title' => 'Fix the export', 'description' => 'It is empty.', 'repository_id' => $repository->id]);

    return Task::sole();
}

beforeEach(function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    config()->set('services.github', [...config('services.github'), 'app_id' => '12345', 'app_slug' => 'pilot', 'client_id' => 'Iv1', 'client_secret' => 'x',
        'private_key' => base64_encode($pem), 'api_url' => 'https://api.github.com', 'web_url' => 'https://github.com']);
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test'], 201),
        'api.github.com/repos/acme/shop/git/trees/*' => Http::response(['truncated' => false, 'tree' => [['path' => 'app/Export.php', 'type' => 'blob']]]),
        'api.github.com/*' => Http::response([], 404),
    ]);
});

test('an agent that only says it will investigate is sent back to do it, and its question reaches the team', function () {
    [$user, $project, $repository] = unfinishedTeam();
    $sent = unfinishedClaude(
        unfinishedTurn(UNFINISHED_PROMISE),
        unfinishedTurn('Looking.', ['find_files', ['pattern' => '*.php']]),
        unfinishedTurn('The export skips archived orders.', ['ask_questions', ['questions' => [['question' => 'Should archived orders be exported?', 'options' => [['label' => 'Yes'], ['label' => 'No']]]]]]),
    );
    $task = unfinishedStart($this, $user, $project, $repository);

    $reply = $task->messages()->sole();
    $nudged = json_decode((string) $sent[1]['request']->getBody(), true)['messages'];
    expect($sent)->toHaveCount(3)
        ->and(end($nudged)['content'][0]['text'])->toContain('nothing runs after your turn ends')
        ->and($reply->questions)->toHaveCount(1)
        ->and($reply->body)->not->toContain('investigate')
        ->and($reply->input_tokens)->toBe(300)
        ->and(app(TaskAttention::class)->of($task->fresh())['label'])->toBe('Questions to answer');

    $this->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('Should archived orders be exported?')->assertSee('id="questions"', false)->assertSee('href="#questions"', false);
});

test('an agent that still only promises says so, and no screen claims there are questions', function () {
    [$user, $project, $repository] = unfinishedTeam();
    $sent = unfinishedClaude(unfinishedTurn(UNFINISHED_PROMISE), unfinishedTurn(UNFINISHED_PROMISE));
    $task = unfinishedStart($this, $user, $project, $repository);

    $reply = $task->messages()->sole();
    expect($sent)->toHaveCount(2)
        ->and($reply->status)->toBe(TaskMessage::STATUS_COMPLETE)
        ->and($reply->body)->toContain(UNFINISHED_PROMISE)->toContain(UnfinishedReply::NOTICE)
        ->and($reply->suggested_replies)->toBe([UnfinishedReply::CARRY_ON]);

    $this->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('Pilot stopped before doing this, and nothing is running now.')
        ->assertSee('data-suggested-reply="'.UnfinishedReply::CARRY_ON.'"', false)
        ->assertSee('Pilot has replied. Reply to carry on.')
        ->assertSee('data-task-status-line="replied"', false)->assertSee('reply from Pilot to read')
        ->assertDontSee('Questions to answer')->assertDontSee('Pilot has questions');

    foreach ([route('dashboard'), route('tasks.index')] as $page) {
        $this->get($page)->assertSee('Reply from Pilot to read')->assertDontSee('Questions to answer');
    }
});

test('a finished answer is not sent back', function (string $text) {
    [$user, $project, $repository] = unfinishedTeam();
    $sent = unfinishedClaude(unfinishedTurn($text));
    $task = unfinishedStart($this, $user, $project, $repository);

    expect($sent)->toHaveCount(1)->and($task->messages()->sole()->body)->toBe($text);
})->with([
    'findings' => 'The export skips archived orders because of the scope in app/Export.php.',
    'findings after an announcement' => "I'll look at the export first.\n\nIt skips archived orders because of a scope.",
    'question in text' => 'I\'ll look at the export next. Which orders are missing?',
    'waiting on the team' => 'Send me the log and I\'ll check it.',
]);

test('it tells an announcement from a reply that is finished', function (string $text, bool $announces) {
    expect(UnfinishedReply::onlyAnnounces($text))->toBe($announces);
})->with([
    [UNFINISHED_PROMISE, true],
    ['Thanks. Let me take a look at both repositories.', true],
    ['I’m going to start by reading the export code.', true],
    ['I\'ll check if the export is cached.', true],
    ["I'll look at:\n\n- acme/shop\n- acme/admin", true],
    ["I'll trace the export.\n\n<next_replies>\nWhat did you find?\n</next_replies>", true],
    ['I\'ll look into it once you confirm the date.', false],
    ['I\'m happy to look into the other export too.', false],
    ["I'll check the export.\n\n<plan>Change it.</plan>", false],
    ['The export is fixed on main already.', false],
    ['', false],
]);

test('an overnight reply on several repositories is told it has no tools', function () {
    [$user, $project, $repository] = unfinishedTeam();
    $other = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/admin']);
    $task = Task::factory()->for($project)->create(['created_by' => $user->id, 'project_repository_id' => $repository->id]);
    $task->repositories()->sync([$repository->id, $other->id]);
    $reply = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_QUEUED]);

    $system = fn (bool $live) => app(AgentReplier::class)->prepare($reply, withTools: $live)['system'][0]['text'];

    expect($system(false))->toContain('acme/admin')->toContain('You have no tools in this reply')
        ->and($system(true))->toContain('acme/admin')->not->toContain('You have no tools in this reply');
});

test('a reply already waiting keeps the key it was announced under, so nobody is told about it twice', function () {
    [$user, $project] = unfinishedTeam();
    $task = Task::factory()->for($project)->create(['created_by' => $user->id]);
    $reply = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => 'I read the export code.']);

    expect(app(TaskAttention::class)->of($task))->toMatchArray(['group' => TaskAttention::NEEDS_YOU, 'reason' => 'replied', 'key' => "questions:{$reply->id}"]);
});
