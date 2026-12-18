<?php

use App\Enums\OrganisationRole;
use App\Models\AiCredential;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\User;
use App\Services\AI\AnthropicChat;
use App\Services\Tasks\AgentReplier;
use App\Services\Tasks\SuggestedReplies;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

function suggestionTeam(): array
{
    $user = User::factory()->create(['name' => 'Sam']);
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => OrganisationRole::Developer]);
    $organisation->aiCredentials()->create(['provider' => AiCredential::ANTHROPIC, 'api_key' => 'sk-ant-test-key', 'key_hint' => '-key']);
    $project = Project::factory()->for($organisation)->create(['name' => 'Auctioneer']);

    return [$user, $project, $organisation];
}

function suggestionClaude(Response ...$responses): ArrayObject
{
    $sent = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($sent));
    app()->instance(AnthropicChat::class, new AnthropicChat(new Client(['handler' => $stack])));

    return $sent;
}

function suggestionResponse(array $content, string $stopReason = 'end_turn'): Response
{
    return new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
        'content' => $content, 'stop_reason' => $stopReason, 'stop_sequence' => null,
        'usage' => ['input_tokens' => 100, 'output_tokens' => 50, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
    ]));
}

function suggestingReply(string $text = "The bid form posts to BidController.\n\n<next_replies>\n- Only change the minimum bid\n2. Check the auction end time too\n\"Leave the emails alone\"\n</next_replies>"): Response
{
    return suggestionResponse([['type' => 'text', 'text' => $text]]);
}

function startSuggestionTask($test, User $user, Project $project): Task
{
    $test->actingAs($user)->post(route('projects.tasks.store', $project), ['title' => 'Raise the minimum bid', 'description' => 'Bids under £5 should be refused.']);

    return Task::sole();
}

test('the agent is asked to suggest the next replies', function () {
    [$user, $project] = suggestionTeam();
    $sent = suggestionClaude(suggestingReply());

    startSuggestionTask($this, $user, $project);

    $system = json_decode((string) $sent[0]['request']->getBody(), true)['system'][0]['text'];
    expect($system)->toContain('<next_replies>')->toContain("Don't suggest approving a plan");
});

test('suggestions are taken out of the reply and kept with it', function () {
    [$user, $project] = suggestionTeam();
    suggestionClaude(suggestingReply());

    $reply = startSuggestionTask($this, $user, $project)->messages()->sole();

    expect($reply->body)->toBe('The bid form posts to BidController.')
        ->and($reply->suggested_replies)->toBe(['Only change the minimum bid', 'Check the auction end time too', 'Leave the emails alone']);
});

test('the agent does not see its own suggestions in the conversation', function () {
    [$user, $project] = suggestionTeam();
    $sent = suggestionClaude(suggestingReply(), suggestionResponse([['type' => 'text', 'text' => 'Noted.']]));
    $task = startSuggestionTask($this, $user, $project);

    $this->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Only change the minimum bid']);

    $messages = json_decode((string) $sent[1]['request']->getBody(), true)['messages'];
    expect(json_encode($messages))->not->toContain('next_replies')->not->toContain('Leave the emails alone');
});

test('the task page shows the latest reply\'s suggestions as chips that fill the chat box', function () {
    [$user, $project] = suggestionTeam();
    suggestionClaude(suggestingReply());
    $task = startSuggestionTask($this, $user, $project);

    $this->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()
        ->assertSee('data-suggested-replies', false)
        ->assertSee('data-suggested-reply="Only change the minimum bid"', false)
        ->assertSeeInOrder(['Only change the minimum bid', 'Check the auction end time too', 'Leave the emails alone'])
        ->assertDontSee('next_replies');
});

test('suggestions go once someone replies', function () {
    [$user, $project] = suggestionTeam();
    suggestionClaude(suggestingReply(), suggestionResponse([['type' => 'text', 'text' => 'Noted.']]));
    $task = startSuggestionTask($this, $user, $project);

    $this->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Only change the minimum bid']);

    $this->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()
        ->assertSee('Noted.')
        ->assertDontSee('data-suggested-replies', false);
});

test('people who can\'t chat on the task don\'t see suggestions', function () {
    [$user, $project, $organisation] = suggestionTeam();
    suggestionClaude(suggestingReply());
    $task = startSuggestionTask($this, $user, $project);
    $viewer = User::factory()->create();
    $organisation->members()->attach($viewer->id, ['role' => OrganisationRole::Viewer]);

    $this->actingAs($viewer)->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()
        ->assertSee('The bid form posts to BidController.')
        ->assertDontSee('data-suggested-replies', false);
});

test('another team can\'t see a task\'s suggestions', function () {
    [$user, $project] = suggestionTeam();
    suggestionClaude(suggestingReply());
    $task = startSuggestionTask($this, $user, $project);
    $outsider = User::factory()->create();
    Organisation::factory()->create()->members()->attach($outsider->id, ['role' => OrganisationRole::Owner]);

    $this->actingAs($outsider)->get(route('projects.tasks.show', [$project, $task]))->assertNotFound();
    $this->actingAs($outsider)->get(route('projects.tasks.messages', [$project, $task]))->assertNotFound();
});

test('suggestions are tidied, capped and dropped when cut off or empty', function () {
    expect(SuggestedReplies::extract('No tag here.'))->toBe(['No tag here.', null])
        ->and(SuggestedReplies::extract("Done.\n<next_replies>\n\n</next_replies>"))->toBe(['Done.', null])
        ->and(SuggestedReplies::extract("Done.\n<next_replies>\nA\nA\nB\n<b>C</b>\nD\nE\n</next_replies>"))->toBe(['Done.', ['A', 'B', 'D']])
        ->and(SuggestedReplies::extract("Cut short.\n<next_replies>\nCheck the"))->toBe(['Cut short.', ['Check the']]);

    [, $long] = SuggestedReplies::extract('<next_replies>'.str_repeat('a', 300).'</next_replies>');
    expect(mb_strlen($long[0]))->toBeLessThanOrEqual(SuggestedReplies::MAX_LENGTH + 3);
});

test('a ticket planned ahead is not asked for suggestions', function () {
    [$user, $project] = suggestionTeam();
    $task = Task::factory()->for($project)->create(['planned_ahead_at' => now(), 'source' => Task::SOURCE_JIRA, 'external_id' => 'AUC-1']);

    expect($task->isWaitingForPickup())->toBeTrue();
    $reply = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_PENDING]);
    $request = app(AgentReplier::class)->prepare($reply);

    expect($request['system'][0]['text'])->not->toContain('<next_replies>');
});
