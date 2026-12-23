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
use App\Services\Tasks\PlanImplementer;
use App\Services\Tasks\TaskService;
use App\Services\Tasks\TaskStopper;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;

/** @return array{0: User, 1: Project, 2: Task, 3: TaskMessage} a task whose agent is still replying */
function waitingTeam(): array
{
    $user = User::factory()->create(['name' => 'Sam']);
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => OrganisationRole::Developer, 'approves_plans' => true]);
    $organisation->aiCredentials()->create(['provider' => AiCredential::ANTHROPIC, 'api_key' => 'sk-ant-test-key', 'key_hint' => '-key']);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);
    $task = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'created_by' => $user->id]);
    $reply = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_PENDING]);

    return [$user, $project, $task, $reply];
}

function waitingMember(Project $project, OrganisationRole $role): User
{
    $user = User::factory()->create();
    $project->organisation->members()->attach($user->id, ['role' => $role]);

    return $user;
}

/** The conversation as role and text, without what is still waiting. */
function waitingChat(Task $task): array
{
    return $task->messages()->get()->map(fn (TaskMessage $m) => $m->role.':'.($m->body ?? $m->status))->all();
}

beforeEach(fn () => Bus::fake([GenerateAgentReply::class, ImplementApprovedPlan::class]));

test('a message sent while the agent replies waits, and joins the conversation once the reply has finished', function () {
    [$user, $project, $task, $reply] = waitingTeam();
    $send = fn (string $body) => $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => $body]);

    $send('Also show the video title.')->assertSessionMissing('composer_error')
        ->assertRedirect(route('projects.tasks.show', [$project, $task]).'#waiting-'.$task->waitingMessages()->sole()->id);
    $send('And its length.');

    // Nothing the agent reads, or that asks what happened last, sees them yet.
    expect(waitingChat($task))->toBe(['assistant:pending'])
        ->and($task->waitingMessages()->pluck('body')->all())->toBe(['Also show the video title.', 'And its length.'])
        ->and($task->fresh()->latestMessage->id)->toBe($reply->id);
    Bus::assertNotDispatchedAfterResponse(GenerateAgentReply::class);
    $this->get(route('projects.tasks.show', [$project, $task]))->assertSee('Waiting, sends when Pilot finishes');

    $reply->update(['status' => TaskMessage::STATUS_COMPLETE, 'body' => 'Here is what I found.']);
    app(TaskService::class)->releaseWaiting($task);

    // Together, for one reply.
    expect(waitingChat($task))->toBe(['assistant:Here is what I found.', 'user:Also show the video title.', 'user:And its length.', 'assistant:pending'])
        ->and($task->waitingMessages()->exists())->toBeFalse();
    Bus::assertDispatchedAfterResponseTimes(GenerateAgentReply::class, 1);
});

test('waiting messages stay while the agent is still busy', function () {
    [$user, , $task] = waitingTeam();
    app(TaskService::class)->sendMessage($task, $user, 'Later.');

    app(TaskService::class)->releaseWaiting($task);

    expect(waitingChat($task))->toBe(['assistant:pending'])->and($task->waitingMessages()->count())->toBe(1);
});

test('questions from the agent stay open, and the waiting message goes with the answers', function () {
    [$user, $project, $task, $reply] = waitingTeam();
    app(TaskService::class)->sendMessage($task, $user, 'Also show the title.');
    $reply->update(['status' => TaskMessage::STATUS_COMPLETE, 'body' => 'One question.', 'questions' => [['question' => 'Where?', 'context' => null, 'options' => [['label' => 'Top', 'description' => null], ['label' => 'Bottom', 'description' => null]], 'recommended' => null]]]);

    app(TaskService::class)->releaseWaiting($task);

    expect($reply->fresh()->hasOpenQuestions())->toBeTrue()->and($task->waitingMessages()->count())->toBe(1);
    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertSee('Waiting, sends with your answers')->assertSee('Pilot has a question for you');

    $this->post(route('projects.tasks.messages.answer', [$project, $task, $reply]), ['answers' => [['choice' => '0']]])->assertSessionMissing('question_error');

    $chat = waitingChat($task);
    expect($chat)->toHaveCount(4)->and($chat[1])->toBe('user:Also show the title.')->and($chat[2])->toContain('Top')
        ->and($task->waitingMessages()->exists())->toBeFalse();
    Bus::assertDispatchedAfterResponseTimes(GenerateAgentReply::class, 1);
});

test('after a failed reply the waiting message goes with Try again', function () {
    [$user, $project, $task, $reply] = waitingTeam();
    app(TaskService::class)->sendMessage($task, $user, 'Also show the title.');
    $reply->update(['status' => TaskMessage::STATUS_FAILED, 'error' => 'No reply.']);

    app(TaskService::class)->releaseWaiting($task);
    expect($task->waitingMessages()->count())->toBe(1);
    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertSee('Waiting, sends when you try again')->assertDontSee('Send now');

    $this->post(route('projects.tasks.retry', [$project, $task]));

    expect(waitingChat($task))->toBe(['user:Also show the title.', 'assistant:pending']);
});

test('after Stop nothing goes until someone presses Send now', function () {
    [$user, $project, $task] = waitingTeam();
    $task->update(['status' => Task::STATUS_IMPLEMENTING]);
    TaskPlan::create(['task_id' => $task->id, 'version' => 1, 'body' => 'x', 'status' => TaskPlan::STATUS_APPROVED, 'decided_by' => $user->id, 'decided_at' => now()]);
    app(TaskService::class)->sendMessage($task, $user, 'Use the other field.');
    app(TaskStopper::class)->stop($task->fresh(), $user);

    app(TaskService::class)->releaseWaiting($task);
    // Activity from outside doesn't undo the stop.
    $task->messages()->create(['role' => TaskMessage::ROLE_USER, 'source' => TaskMessage::SOURCE_GITHUB, 'external_id' => 'comment:1', 'body' => 'Nice.']);
    app(TaskService::class)->releaseWaiting($task);
    expect($task->waitingMessages()->count())->toBe(1);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertSee('Waiting for you to send it')->assertSee('Send now');
    $this->post(route('projects.tasks.waiting.send', [$project, $task]))->assertSessionMissing('error');

    expect($task->waitingMessages()->exists())->toBeFalse()->and($task->messages()->where('status', TaskMessage::STATUS_PENDING)->count())->toBe(1);
    Bus::assertDispatchedAfterResponseTimes(GenerateAgentReply::class, 1);

    $this->post(route('projects.tasks.waiting.send', [$project, $task]))->assertSessionHas('error');
});

test('a finished change sends what waited for it', function () {
    [$user, , $task, $progress] = waitingTeam();
    $task->update(['status' => Task::STATUS_IMPLEMENTING]);
    $plan = TaskPlan::create(['task_id' => $task->id, 'version' => 1, 'body' => 'x', 'status' => TaskPlan::STATUS_APPROVED, 'decided_by' => $user->id, 'decided_at' => now()]);
    app(TaskService::class)->sendMessage($task, $user, 'Next, the footer.');
    $implementer = Mockery::mock(PlanImplementer::class);
    $implementer->shouldReceive('run')->once()->andReturnUsing(function () use ($task, $progress) {
        $progress->update(['status' => TaskMessage::STATUS_COMPLETE, 'body' => 'Opened a pull request.']);
        $task->update(['status' => Task::STATUS_PR_OPEN]);
    });

    (new ImplementApprovedPlan($plan, $progress))->handle($implementer);

    expect(waitingChat($task))->toBe(['assistant:Opened a pull request.', 'user:Next, the footer.', 'assistant:pending']);
});

test('a message left behind when the server stopped is sent the next time someone opens the task', function () {
    [$user, $project, $task, $reply] = waitingTeam();
    app(TaskService::class)->sendMessage($task, $user, 'Still here?');
    $reply->update(['status' => TaskMessage::STATUS_COMPLETE, 'body' => 'Done.']);

    $page = fn () => $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertOk();
    // Just finished: the run itself is about to send it, and the page keeps refreshing until it has.
    $page()->assertSee('data-poll-url="'.route('projects.tasks.messages', [$project, $task]).'"', false);
    expect($task->waitingMessages()->count())->toBe(1);

    $this->travel(2)->minutes();
    $page();
    expect(waitingChat($task))->toBe(['assistant:Done.', 'user:Still here?', 'assistant:pending']);
});

test('Fix and push does not wait in line', function () {
    [$user, $project, $task] = waitingTeam();
    $task->update(['status' => Task::STATUS_PR_OPEN, 'branch' => 'b', 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7']);

    $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Fix it.', 'fix_and_push' => '1'])->assertSessionHas('composer_error');

    expect($task->waitingMessages()->exists())->toBeFalse();
});

test('attachments wait with their message and move with it', function () {
    Storage::fake('local');
    [$user, $project, $task, $reply] = waitingTeam();
    $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Like this.', 'images' => [UploadedFile::fake()->image('page.png', 20, 20)]]);
    $image = $task->images()->sole();

    $reply->update(['status' => TaskMessage::STATUS_COMPLETE, 'body' => 'Done.']);
    app(TaskService::class)->releaseWaiting($task);

    $sent = $task->messages()->where('body', 'Like this.')->sole();
    expect($sent->images()->sole()->id)->toBe($image->id)->and($image->fresh()->contents())->not->toBeNull();
});

test('its author can take a waiting message back to change it, or remove it, attachments and all', function () {
    Storage::fake('local');
    [$user, $project, $task] = waitingTeam();
    $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Like this.', 'images' => [UploadedFile::fake()->image('page.png', 20, 20)]]);
    $path = $task->images()->sole()->path;
    $edit = route('projects.tasks.waiting.edit', [$project, $task, $task->waitingMessages()->sole()->id]);

    $this->post($edit)->assertRedirect(route('projects.tasks.show', [$project, $task]).'#composer')->assertSessionHasInput('body', 'Like this.');
    expect($task->waitingMessages()->exists())->toBeFalse()->and(Storage::disk('local')->exists($path))->toBeFalse();
    // Gone to Pilot, or taken back in another tab.
    $this->post($edit, [], ['X-Requested-With' => 'XMLHttpRequest'])->assertStatus(409);

    $waiting = app(TaskService::class)->sendMessage($task, $user, 'Never mind.');
    $this->delete(route('projects.tasks.waiting.destroy', [$project, $task, $waiting->id]))->assertSessionMissing('error');
    expect($task->waitingMessages()->exists())->toBeFalse();
});

test('teammates cannot edit each other\'s waiting messages, and only an admin can remove one', function () {
    [$user, $project, $task, $reply] = waitingTeam();
    $waiting = app(TaskService::class)->sendMessage($task, $user, 'Mine.');
    $edit = route('projects.tasks.waiting.edit', [$project, $task, $waiting->id]);
    $remove = route('projects.tasks.waiting.destroy', [$project, $task, $waiting->id]);

    $this->actingAs(waitingMember($project, OrganisationRole::Developer))->post($edit)->assertForbidden();
    $this->delete($remove)->assertForbidden();
    $this->actingAs($admin = waitingMember($project, OrganisationRole::Admin))->post($edit)->assertForbidden();
    // Only a waiting message can be removed, never one in the conversation.
    $this->delete(route('projects.tasks.waiting.destroy', [$project, $task, $reply->id]))->assertSessionHas('error');
    $this->delete($remove);

    expect($task->waitingMessages()->exists())->toBeFalse()->and($reply->fresh())->not->toBeNull();
    $this->assertDatabaseHas('audit_events', ['action' => 'task.waiting_message_removed', 'actor_id' => $admin->id]);
});

test('another team cannot reach a waiting message, even through its own task', function () {
    [$user, $project, $task] = waitingTeam();
    $waiting = app(TaskService::class)->sendMessage($task, $user, 'Ours.');
    [$outsider, $theirProject, $theirTask] = waitingTeam();
    $this->actingAs($outsider);

    foreach ([[$project, $task], [$theirProject, $task], [$theirProject, $theirTask]] as [$inProject, $inTask]) {
        $this->post(route('projects.tasks.waiting.edit', [$inProject, $inTask, $waiting->id]));
        $this->delete(route('projects.tasks.waiting.destroy', [$inProject, $inTask, $waiting->id]));
        $this->post(route('projects.tasks.waiting.send', [$inProject, $inTask]));
    }

    expect($task->waitingMessages()->sole()->body)->toBe('Ours.');
});

test('a message from someone who has since lost access is never sent', function () {
    [$user, $project, $task, $reply] = waitingTeam();
    $gone = waitingMember($project, OrganisationRole::Developer);
    app(TaskService::class)->sendMessage($task, $gone, 'From someone who left.');
    app(TaskService::class)->sendMessage($task, $user, 'From Sam.');
    $project->organisation->members()->detach($gone->id);
    $reply->update(['status' => TaskMessage::STATUS_COMPLETE, 'body' => 'Done.']);

    app(TaskService::class)->releaseWaiting($task);

    expect(waitingChat($task))->toBe(['assistant:Done.', 'user:From Sam.', 'assistant:pending'])
        ->and($task->waitingMessages()->sole()->body)->toBe('From someone who left.');
});
