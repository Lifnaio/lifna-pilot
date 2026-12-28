<?php

use App\Enums\OrganisationRole;
use App\Models\AiCredential;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\User;
use App\Services\AI\AnthropicChat;
use App\Services\AI\PromptSecrets;
use App\Services\Tasks\AgentReplier;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

test('credentials are masked', function (string $text, string $secret) {
    expect(PromptSecrets::mask($text))->not->toContain($secret)->toContain(PromptSecrets::REMOVED);
})->with([
    // Put together here so secret scanners don't take them for real ones.
    'Anthropic key' => ['use sk-ant-'.'api03-abcdefghijklmnopqrstuv please', 'abcdefghijklmnopqrstuv'],
    'Stripe key' => ['STRIPE_SECRET=sk_'.'live_abcdefghijklmnop', 'abcdefghijklmnop'],
    'GitHub token' => ['ghp_'.'abcdefghijklmnopqrstuvwxyz0123456789', 'abcdefghijklmnop'],
    'GitLab token' => ['token glpat-'.'abcdefghijklmnopqrst', 'abcdefghijklmnop'],
    'AWS key id' => ['AKIA'.'ABCDEFGHIJKLMNOP', 'ABCDEFGHIJKLMNOP'],
    'JWT' => ['eyJhbGciOiJI'.'UzI1NiJ9.eyJzdWIiOiIxMjM0NTY3.abcdefghijkl', 'abcdefghijkl'],
    'database address' => ['mysql://shop:hunter2@db.internal/shop', 'hunter2'],
    'authorisation header' => ['Authorization: Bearer abcdef123456', 'abcdef123456'],
    'password in a ticket' => ["Log in as admin\nPassword: hunter2!", 'hunter2!'],
    'bold password in Markdown' => ['**Password:** `Tr0ub4dor`', 'Tr0ub4dor'],
    'private key' => ["-----BEGIN RSA PRIVATE KEY-----\nMIIabc\nxyz\n-----END RSA PRIVATE KEY-----", 'MIIabc'],
    'private key with no end' => ["-----BEGIN PRIVATE KEY-----\nMIIabc\nxyz", 'MIIabc'],
]);

test('requirements and code that only mention credentials reach the agent as written', function (string $text) {
    expect(PromptSecrets::mask($text))->toBe($text);
})->with([
    'Password: at least 12 characters, with a digit',
    'Session: 30 minutes. Token: rotate every 24 hours.',
    '\'password\' => env(\'DB_PASSWORD\', \'\'),',
    'password = $request->input(\'password1\')',
    'const password: string = form.value;',
    'Change the API key: label to say "Access key".',
    'See https://example.com/users/12@home and commit 9f86d081884c7d659a2feaa0c55ad015a3bf4f1b.',
    'Fix the task-sk-switcher and the risk-assessment-form-component-heading.',
]);

test('what the task, a teammate and Jira say is masked on the way to Claude, and kept as written in Pilot', function () {
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => OrganisationRole::Developer]);
    $organisation->aiCredentials()->create(['provider' => AiCredential::ANTHROPIC, 'api_key' => 'sk-ant-test-key', 'key_hint' => '-key']);
    $task = Task::factory()->for(Project::factory()->for($organisation))->create(['description' => "Checkout fails.\nPassword: fromticket1", 'project_repository_id' => null]);
    $said = $task->messages()->create(['user_id' => $user->id, 'role' => TaskMessage::ROLE_USER, 'body' => 'Staging is https://shop:fromchat1@staging.example.com']);
    $task->messages()->create(['role' => TaskMessage::ROLE_USER, 'source' => TaskMessage::SOURCE_JIRA, 'external_id' => 'c1', 'body' => 'api key: fromjira1']);
    $reply = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_PENDING]);

    $sent = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-6', 'content' => [['type' => 'text', 'text' => 'Which page?']],
        'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
    ]))]));
    $stack->push(Middleware::history($sent));
    app()->instance(AnthropicChat::class, new AnthropicChat(new Client(['handler' => $stack])));

    app(AgentReplier::class)->reply($reply);

    expect($sent)->toHaveCount(1)
        ->and((string) $sent[0]['request']->getBody())
        ->toContain('Checkout fails.')->toContain('staging.example.com')->toContain('[secret removed by Pilot]')
        ->not->toContain('fromticket1')->not->toContain('fromchat1')->not->toContain('fromjira1')
        ->and($said->fresh()->body)->toContain('fromchat1');
});
