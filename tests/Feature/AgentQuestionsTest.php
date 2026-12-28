<?php

use App\Enums\OrganisationRole;
use App\Models\AiCredential;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\User;
use App\Services\AI\AnthropicChat;
use App\Services\Tasks\AgentQuestions;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

function questionTeam(OrganisationRole $role = OrganisationRole::Developer): array
{
    $user = User::factory()->create(['name' => 'Sam']);
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role]);
    $organisation->aiCredentials()->create(['provider' => AiCredential::ANTHROPIC, 'api_key' => 'sk-ant-test-key', 'key_hint' => '-key']);
    // No repository, so the only tool on offer is ask_questions.
    $project = Project::factory()->for($organisation)->create(['name' => 'Atelier']);

    return [$user, $project];
}

function questionClaude(Response ...$responses): ArrayObject
{
    $sent = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($sent));
    app()->instance(AnthropicChat::class, new AnthropicChat(new Client(['handler' => $stack])));

    return $sent;
}

function questionResponse(array $content, string $stopReason = 'end_turn'): Response
{
    return new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
        'content' => $content, 'stop_reason' => $stopReason, 'stop_sequence' => null,
        'usage' => ['input_tokens' => 100, 'output_tokens' => 50, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
    ]));
}

function askingReply(array $questions, string $text = 'The Customs spec lists UNITTYPE but not the unit.'): Response
{
    return questionResponse([
        ['type' => 'text', 'text' => $text],
        ['type' => 'tool_use', 'id' => 'toolu_q', 'name' => 'ask_questions', 'input' => ['questions' => $questions]],
    ], 'tool_use');
}

function customsQuestions(): array
{
    return [
        [
            'question' => 'Should UNITTYPE be units or litres?',
            'context' => 'The supplier recommends counting boxes.',
            'options' => [['label' => 'Units (UNS)', 'description' => 'One per box'], ['label' => 'Litres']],
            'recommended' => 0,
        ],
        ['question' => 'Check other fields as well?', 'options' => [['label' => 'Yes'], ['label' => 'No']]],
    ];
}

function questionSentBody(ArrayObject $sent, int $index): array
{
    return json_decode((string) $sent[$index]['request']->getBody(), true);
}

function startQuestionTask($test, User $user, Project $project): Task
{
    $test->actingAs($user)->post(route('projects.tasks.store', $project), ['title' => 'Add UNITTYPE', 'description' => 'Customs needs UNITTYPE.']);

    return Task::sole();
}

test('the agent is offered the ask_questions tool and told to use it', function () {
    [$user, $project] = questionTeam();
    $sent = questionClaude(questionResponse([['type' => 'text', 'text' => 'Here is what I found.']]));

    startQuestionTask($this, $user, $project);

    $body = questionSentBody($sent, 0);
    expect(collect($body['tools'])->pluck('name')->all())->toBe(['ask_questions'])
        ->and($body['system'][0]['text'])->toContain('ask_questions tool')
        ->and($body['system'][0]['text'])->toContain('including when the team asks what your questions are')
        ->and($body)->not->toHaveKey('tool_choice');
});

test('questions the agent asks end its reply and are kept with it', function () {
    [$user, $project] = questionTeam();
    $sent = questionClaude(askingReply(customsQuestions()));

    $task = startQuestionTask($this, $user, $project);

    $reply = $task->messages()->sole();
    expect($sent)->toHaveCount(1)
        ->and($reply->status)->toBe(TaskMessage::STATUS_COMPLETE)
        ->and($reply->body)->toBe('The Customs spec lists UNITTYPE but not the unit.')
        ->and($reply->questions)->toHaveCount(2)
        ->and($reply->questions[0]['question'])->toBe('Should UNITTYPE be units or litres?')
        ->and($reply->questions[0]['recommended'])->toBe(0)
        ->and($reply->questions[0]['options'][0])->toBe(['label' => 'Units (UNS)', 'description' => 'One per box'])
        ->and($reply->questions[1]['recommended'])->toBeNull()
        ->and($reply->questions[1]['context'])->toBeNull()
        ->and($reply->hasOpenQuestions())->toBeTrue();
});

test('the task page shows the questions as an answer card and the Progress panel points to it', function () {
    [$user, $project] = questionTeam();
    questionClaude(askingReply(customsQuestions()));
    $task = startQuestionTask($this, $user, $project);

    $this->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()
        ->assertSee('data-question-card', false)
        ->assertSee('Pilot has 2 questions for you')
        ->assertSeeInOrder(['Should UNITTYPE be units or litres?', 'The supplier recommends counting boxes.', 'Units (UNS)', 'Recommended', 'One per box', 'Litres', 'Something else'])
        ->assertSeeInOrder(['Check other fields as well?', 'Yes', 'No', 'Something else'])
        ->assertSee('Send answers')
        ->assertSee('Pilot has 2 questions. Answer them to carry on.')
        ->assertSee('href="#questions"', false);
});

test('the box for writing your own answer sits under the Something else option, not inside it', function () {
    [$user, $project] = questionTeam();
    questionClaude(askingReply(customsQuestions()));
    $task = startQuestionTask($this, $user, $project);

    $this->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()
        ->assertSeeInOrder(['data-other-choice', 'Something else</span>', '</label>', 'name="answers[0][other]"', 'data-other-text'], false)
        ->assertSee('aria-label="Your own answer"', false);
});

test('answering sends every answer back to the agent as one message', function () {
    [$user, $project] = questionTeam();
    $sent = questionClaude(askingReply(customsQuestions()), questionResponse([['type' => 'text', 'text' => 'Thanks, planning now.']]));
    $task = startQuestionTask($this, $user, $project);
    $asked = $task->messages()->sole();

    $this->post(route('projects.tasks.messages.answer', [$project, $task, $asked]), [
        'answers' => [['choice' => '0'], ['choice' => 'other', 'other' => 'Only the mandatory ones']],
        'note' => 'Pack sizes come later.',
    ])->assertRedirect(route('projects.tasks.show', [$project, $task]).'#latest');

    $answer = $task->messages()->where('role', TaskMessage::ROLE_USER)->sole();
    expect($answer->user_id)->toBe($user->id)
        ->and($answer->body)->toBe("Answers to your questions:\n\n1. Should UNITTYPE be units or litres?\n   Answer: Units (UNS)\n\n2. Check other fields as well?\n   Answer: Only the mandatory ones\n\nNote: Pack sizes come later.")
        ->and($asked->fresh()->hasOpenQuestions())->toBeFalse();

    // The agent sees its own questions as text, then the answers.
    $messages = questionSentBody($sent, 1)['messages'];
    expect($messages[1]['role'])->toBe('assistant')
        ->and($messages[1]['content'])->toContain('The Customs spec lists UNITTYPE')->toContain('1. Should UNITTYPE be units or litres?')
        ->toContain('a) Units (UNS) (One per box) [recommended]')->toContain('b) Litres')
        ->and($messages[2]['content'])->toStartWith('Sam: Answers to your questions:');

    $this->get(route('projects.tasks.show', [$project, $task]))
        ->assertDontSee('data-question-card', false)
        ->assertSee('Questions asked')
        ->assertSee('Thanks, planning now.');
});

test('questions left blank are left to the agent, but an empty answer is refused', function () {
    [$user, $project] = questionTeam();
    questionClaude(askingReply(customsQuestions()), questionResponse([['type' => 'text', 'text' => 'OK.']]));
    $task = startQuestionTask($this, $user, $project);
    $asked = $task->messages()->sole();

    $this->post(route('projects.tasks.messages.answer', [$project, $task, $asked]), ['answers' => [['choice' => 'other', 'other' => '  ']]])
        ->assertSessionHas('question_error', 'Pick an answer to at least one question, or add a note.');
    expect($task->messages()->count())->toBe(1);

    $this->post(route('projects.tasks.messages.answer', [$project, $task, $asked]), ['answers' => [1 => ['choice' => '1']]]);

    expect($task->messages()->where('role', TaskMessage::ROLE_USER)->sole()->body)
        ->toContain("1. Should UNITTYPE be units or litres?\n   No answer: use your judgement and say what you assumed.")
        ->toContain("2. Check other fields as well?\n   Answer: No");
});

test('when answers cannot be sent, the reason shows on the card and the answers are kept', function () {
    [$user, $project] = questionTeam();
    questionClaude(askingReply(customsQuestions()));
    $task = startQuestionTask($this, $user, $project);
    $asked = $task->messages()->sole();

    $this->from(route('projects.tasks.show', [$project, $task]))
        ->post(route('projects.tasks.messages.answer', [$project, $task, $asked]), ['answers' => [['choice' => 'other', 'other' => '  ']], 'note' => ''])
        ->assertRedirect(route('projects.tasks.show', [$project, $task]).'#questions');

    $this->get(route('projects.tasks.show', [$project, $task]))
        ->assertSeeInOrder(['data-question-card', 'data-question-error', 'Pick an answer to at least one question, or add a note.', 'Should UNITTYPE be units or litres?'], false);
});

test('an answer that fails validation is explained on the card too', function () {
    [$user, $project] = questionTeam();
    questionClaude(askingReply(customsQuestions()));
    $task = startQuestionTask($this, $user, $project);
    $asked = $task->messages()->sole();

    $this->post(route('projects.tasks.messages.answer', [$project, $task, $asked]), ['answers' => [['choice' => 'other', 'other' => str_repeat('a', 2001)]]])
        ->assertRedirect(route('projects.tasks.show', [$project, $task]).'#questions')
        ->assertSessionHas('question_error')
        ->assertSessionHasInput('answers');

    expect($task->messages()->count())->toBe(1);
    $this->get(route('projects.tasks.show', [$project, $task]))->assertSee('data-question-error', false);
});

test('questions can only be answered once', function () {
    [$user, $project] = questionTeam();
    questionClaude(askingReply(customsQuestions()), questionResponse([['type' => 'text', 'text' => 'OK.']]));
    $task = startQuestionTask($this, $user, $project);
    $asked = $task->messages()->sole();

    $this->post(route('projects.tasks.messages.answer', [$project, $task, $asked]), ['answers' => [['choice' => '0']]]);
    $this->post(route('projects.tasks.messages.answer', [$project, $task, $asked]), ['answers' => [['choice' => '1']]])
        ->assertSessionHas('question_error', 'These questions have already been answered.');

    expect($task->messages()->where('role', TaskMessage::ROLE_USER)->count())->toBe(1);
});

test('a plain reply in the chat box still works while questions are open', function () {
    [$user, $project] = questionTeam();
    questionClaude(askingReply(customsQuestions()), questionResponse([['type' => 'text', 'text' => 'OK.']]));
    $task = startQuestionTask($this, $user, $project);

    $this->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Use units throughout.']);

    expect($task->messages()->first()->hasOpenQuestions())->toBeFalse()
        ->and($task->messages()->where('role', TaskMessage::ROLE_USER)->sole()->body)->toBe('Use units throughout.');
});

test('malformed questions from the model are cleaned up or dropped', function () {
    expect(AgentQuestions::parse(['questions' => [
        ['question' => 'Only one option?', 'options' => [['label' => 'Yes']]],
        ['question' => '  ', 'options' => [['label' => 'A'], ['label' => 'B']]],
        ['question' => 'Fine?', 'options' => [['label' => 'A'], ['label' => ''], 'B', ['label' => 'C'], ['label' => 'D'], ['label' => 'E']], 'recommended' => 9],
        'not a question',
    ]]))->toBe([[
        'question' => 'Fine?',
        'context' => null,
        'options' => [['label' => 'A', 'description' => null], ['label' => 'B', 'description' => null], ['label' => 'C', 'description' => null], ['label' => 'D', 'description' => null]],
        'recommended' => null,
    ]])
        ->and(AgentQuestions::parse(['questions' => 'nope']))->toBeNull()
        ->and(AgentQuestions::parse([]))->toBeNull();
});

test('an unusable ask_questions call is sent back to the agent as an error so it can try again', function () {
    [$user, $project] = questionTeam();
    $sent = questionClaude(
        askingReply([['question' => 'Units?', 'options' => [['label' => 'Yes']]]]),
        questionResponse([['type' => 'text', 'text' => 'Should UNITTYPE be units?']]),
    );

    $task = startQuestionTask($this, $user, $project);

    $result = collect(questionSentBody($sent, 1)['messages'])->last()['content'][0];
    expect($sent)->toHaveCount(2)
        ->and($result['tool_use_id'])->toBe('toolu_q')
        ->and($result['is_error'])->toBeTrue()
        ->and($task->messages()->sole()->questions)->toBeNull()
        ->and($task->messages()->sole()->body)->toBe('Should UNITTYPE be units?');
});

test('viewers see the questions but cannot answer them', function () {
    [$user, $project] = questionTeam();
    questionClaude(askingReply(customsQuestions()));
    $task = startQuestionTask($this, $user, $project);
    $asked = $task->messages()->sole();
    $viewer = User::factory()->create();
    $project->organisation->members()->attach($viewer->id, ['role' => OrganisationRole::Viewer]);

    $this->actingAs($viewer)->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()
        ->assertDontSee('data-question-card', false)
        ->assertSee('Waiting for an answer from the team')
        ->assertSee('Should UNITTYPE be units or litres?');

    $this->post(route('projects.tasks.messages.answer', [$project, $task, $asked]), ['answers' => [['choice' => '0']]])->assertForbidden();
});

test('another team cannot answer the questions', function () {
    [$user, $project] = questionTeam();
    questionClaude(askingReply(customsQuestions()));
    $task = startQuestionTask($this, $user, $project);
    $asked = $task->messages()->sole();
    [$outsider, $otherProject] = questionTeam(OrganisationRole::Owner);

    $this->actingAs($outsider)->post(route('projects.tasks.messages.answer', [$project, $task, $asked]), ['answers' => [['choice' => '0']]])->assertNotFound();

    // A question card from another team's task can't be answered through one of your own tasks either.
    $ownTask = $otherProject->tasks()->create(['created_by' => $outsider->id, 'title' => 'Mine', 'description' => 'Mine']);
    $this->post(route('projects.tasks.messages.answer', [$otherProject, $ownTask, $asked]), ['answers' => [['choice' => '0']]])->assertNotFound();

    expect($task->messages()->count())->toBe(1);
});

test('the dashboard lists tasks with open questions for people who can answer them', function () {
    [$user, $project] = questionTeam();
    questionClaude(askingReply(customsQuestions()));
    $task = startQuestionTask($this, $user, $project);
    $viewer = User::factory()->create();
    $project->organisation->members()->attach($viewer->id, ['role' => OrganisationRole::Viewer]);

    $this->actingAs($user)->get(route('dashboard'))->assertSeeInOrder(['Needs you', 'Add UNITTYPE', 'Questions to answer']);
    // Viewers can't answer, so it isn't theirs; they see it as waiting on a teammate.
    $this->actingAs($viewer)->get(route('dashboard'))->assertSee('Nothing needs you right now.')->assertSeeInOrder(['Waiting on someone else', 'Add UNITTYPE', 'Questions to answer']);

    $task->messages()->create(['user_id' => $user->id, 'role' => TaskMessage::ROLE_USER, 'body' => 'Units.']);
    $this->actingAs($user)->get(route('dashboard'))->assertDontSee('Questions to answer');
});

test('overnight replies are not offered the tool, since batch requests cannot use one', function () {
    [$user, $project] = questionTeam();
    $sent = questionClaude(new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msgbatch_1', 'type' => 'message_batch', 'processing_status' => 'in_progress',
        'request_counts' => ['processing' => 1, 'succeeded' => 0, 'errored' => 0, 'canceled' => 0, 'expired' => 0],
        'created_at' => now()->toIso8601String(), 'expires_at' => now()->addDay()->toIso8601String(),
        'ended_at' => null, 'cancel_initiated_at' => null, 'archived_at' => null, 'results_url' => null,
    ])));

    $this->actingAs($user)->post(route('projects.tasks.store', $project), ['title' => 'Add UNITTYPE', 'description' => 'Customs.', 'overnight' => '1']);

    $params = questionSentBody($sent, 0)['requests'][0]['params'];
    expect($params)->not->toHaveKey('tools')
        ->and($params['system'][0]['text'])->not->toContain('ask_questions');
});

test('answering works when the screenshot disk is not configured', function () {
    config()->set('pilot.chat_images.disk', 'chat-images');
    [$user, $project] = questionTeam();
    questionClaude(askingReply(customsQuestions()), questionResponse([['type' => 'text', 'text' => 'Thanks, planning now.']]));
    $task = startQuestionTask($this, $user, $project);
    $asked = $task->messages()->sole();

    $this->post(route('projects.tasks.messages.answer', [$project, $task, $asked]), ['answers' => [['choice' => '0']]])
        ->assertRedirect(route('projects.tasks.show', [$project, $task]).'#latest')
        ->assertSessionMissing('question_error');

    expect($task->messages()->where('role', TaskMessage::ROLE_USER)->count())->toBe(1)
        ->and($asked->fresh()->hasOpenQuestions())->toBeFalse();
});
