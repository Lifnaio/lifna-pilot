<?php

use App\Enums\OrganisationRole;
use App\Jobs\GenerateAgentReply;
use App\Jobs\ImplementApprovedPlan;
use App\Models\AiCredential;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\User;
use App\Services\AI\AnthropicChat;
use App\Services\GitHub\GitHubApp;
use App\Services\Tasks\PlanSections;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Http;

const CONCERNS_PLAN = "Real thumbnails for videos.\n\n## Check before approving\n- The ticket asks to speak to Alex first. Alex can settle it. Approved as it is, all three parts are built.\n\n## Changes\nChange `src/shop.php`.";

/** @return array{0: Task, 1: User, 2: Project} */
function concernsTask(): array
{
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => OrganisationRole::Developer, 'approves_plans' => true]);
    $organisation->aiCredentials()->create(['provider' => AiCredential::ANTHROPIC, 'api_key' => 'sk-ant-test-key', 'key_hint' => '-key']);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);

    return [Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'created_by' => $user->id,
        'description' => 'Please liaise with Alex on this feedback before doing any work.']), $user, $project];
}

/** Answers the agent's request once, and holds what it was sent. */
function concernsClaude(array $content): ArrayObject
{
    $sent = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'content' => [$content],
        'stop_reason' => $content['type'] === 'tool_use' ? 'tool_use' : 'end_turn', 'stop_sequence' => null,
        'usage' => ['input_tokens' => 100, 'output_tokens' => 50, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
    ]))]));
    $stack->push(Middleware::history($sent));
    app()->instance(AnthropicChat::class, new AnthropicChat(new Client(['handler' => $stack])));

    return $sent;
}

function concernsMessage(Task $task, string $status, ?string $body = null, string $role = TaskMessage::ROLE_ASSISTANT): TaskMessage
{
    return $task->messages()->create(['role' => $role, 'status' => $status, 'body' => $body]);
}

test('Pilot is told to raise what could hold the work up before it writes a plan, and the plan shows what is still open', function () {
    [$task, $user, $project] = concernsTask();
    concernsMessage($task, TaskMessage::STATUS_COMPLETE, 'Go ahead without Alex.', TaskMessage::ROLE_USER);
    $sent = concernsClaude(['type' => 'text', 'text' => 'Here is the plan. <plan>'.CONCERNS_PLAN.'</plan>']);

    GenerateAgentReply::dispatchSync(concernsMessage($task, TaskMessage::STATUS_PENDING));

    expect((string) $sent[0]['request']->getBody())->toContain('not after approval')->toContain('Check before approving')
        ->toContain('Never write that someone agreed')
        ->and($task->latestPlan()->status)->toBe(TaskPlan::STATUS_PROPOSED);
    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertOk()
        ->assertSee('Check before approving')->assertSee('The ticket asks to speak to Alex first.');
});

test('the build is told that approval accepted what the plan lists as open, and a real stop still says why', function () {
    [$task, $user] = concernsTask();
    $plan = $task->plans()->create(['version' => 1, 'body' => CONCERNS_PLAN, 'status' => TaskPlan::STATUS_APPROVED, 'decided_by' => $user->id, 'decided_at' => now()]);
    $task->update(['status' => Task::STATUS_IMPLEMENTING]);
    $this->mock(GitHubApp::class)->shouldIgnoreMissing()->shouldReceive('branchHead')->andReturn('head');
    Http::fake(['*' => Http::response([])]);
    $sent = concernsClaude(['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'choose_files', 'input' => ['read' => [], 'write' => [], 'note' => 'src/shop.php does not exist.']]);

    ImplementApprovedPlan::dispatchSync($plan, $progress = concernsMessage($task, TaskMessage::STATUS_PENDING));

    expect((string) $sent[0]['request']->getBody())->toContain('they have accepted: build it as the plan says')->toContain('Stop without writing only when')
        ->toContain('The ticket asks to speak to Alex first.')
        ->and($progress->fresh()->status)->toBe(TaskMessage::STATUS_FAILED)
        ->and($progress->fresh()->body)->toBe('src/shop.php does not exist.');
});

test('what is still open is a warning beside Approve plan, and an ordinary section once the plan is decided', function () {
    [$task, $user, $project] = concernsTask();
    $plan = $task->plans()->create(['version' => 1, 'body' => CONCERNS_PLAN, 'status' => TaskPlan::STATUS_PROPOSED,
        'task_message_id' => concernsMessage($task, TaskMessage::STATUS_COMPLETE, 'Here is the plan.')->id]);
    $task->update(['status' => Task::STATUS_PLAN_READY]);
    $page = fn () => $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertOk();

    // Once, in the warning: not also folded away in the list of sections.
    expect(substr_count($page()->assertSee('data-plan-concerns', false)->assertSee('If you approve now')->getContent(), 'The ticket asks to speak to Alex first.'))->toBe(1);

    $plan->update(['status' => TaskPlan::STATUS_APPROVED, 'decided_by' => $user->id, 'decided_at' => now()]);
    $task->update(['status' => Task::STATUS_APPROVED]);
    $page()->assertDontSee('data-plan-concerns', false)->assertSee('The ticket asks to speak to Alex first.');
});

test('a plan with nothing open shows no warning, and the agent\'s text can\'t bring its own HTML', function () {
    expect(PlanSections::concerns("Summary.\n\n## Changes\nChange `src/shop.php`."))->toBeNull()
        ->and(PlanSections::concerns("Summary.\n\n## CHECK BEFORE APPROVING\n- One thing."))->toBe('- One thing.');

    [$task, $user, $project] = concernsTask();
    $task->plans()->create(['version' => 1, 'body' => "Summary.\n\n## Check before approving\n- <script>bad()</script>Open.", 'status' => TaskPlan::STATUS_PROPOSED,
        'task_message_id' => concernsMessage($task, TaskMessage::STATUS_COMPLETE, 'Here is the plan.')->id]);
    $task->update(['status' => Task::STATUS_PLAN_READY]);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertSee('data-plan-concerns', false)->assertDontSee('<script>bad()', false);
});
