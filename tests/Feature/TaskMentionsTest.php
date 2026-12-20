<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskNote;
use App\Models\User;
use App\Notifications\TaskSharedNotification;
use App\Services\Tasks\AgentReplier;
use Illuminate\Support\Facades\Notification;

function mentionTeam(): array
{
    $organisation = Organisation::factory()->create();
    $people = [];
    foreach (['owner' => ['Olive Owner', OrganisationRole::Owner], 'sam' => ['Sam Patel', OrganisationRole::Developer], 'priya' => ['Priya Shah', OrganisationRole::Developer], 'rae' => ['Rae Client', OrganisationRole::Reviewer], 'vic' => ['Vic Viewer', OrganisationRole::Viewer]] as $key => [$name, $role]) {
        $people[$key] = User::factory()->create(['name' => $name]);
        $organisation->members()->attach($people[$key]->id, ['role' => $role]);
    }
    $project = Project::factory()->for($organisation)->create(['name' => 'Auctioneer']);
    $task = Task::factory()->for($project)->create(['created_by' => $people['sam']->id, 'title' => 'Fix the basket']);

    return [$project, $task, $people];
}

beforeEach(function () {
    Notification::fake();
    // Notes must never reach the agent, so any attempt to reply fails the test.
    app()->instance(AgentReplier::class, Mockery::mock(AgentReplier::class)->shouldNotReceive('reply')->getMock());
});

test('mentioning a teammate adds them, emails them the note, and nothing goes to the agent', function () {
    [$project, $task, $people] = mentionTeam();

    $this->actingAs($people['sam'])
        ->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => "@Priya Shah can you check the copy on the empty basket?\nThanks"])
        ->assertRedirect(route('projects.tasks.show', [$project, $task]).'#latest')
        ->assertSessionHas('status', 'Note sent to Priya Shah. The agent doesn\'t see notes.');

    expect($task->involves($people['priya']))->toBeTrue()
        ->and($task->messages()->count())->toBe(0)
        ->and(TaskNote::sole()->mentioned_user_ids)->toBe([$people['priya']->id])
        ->and(AuditEvent::where('action', 'task.note_posted')->sole()->metadata)->toBe(['mentioned' => [$people['priya']->id]])
        ->and(AuditEvent::where('action', 'task.collaborator_added')->count())->toBe(1);

    Notification::assertSentTo($people['priya'], TaskSharedNotification::class, function ($n) use ($people) {
        $mail = $n->toMail($people['priya']);

        return $n->added && $mail->subject === 'Sam Patel added you to "Fix the basket"'
            && str_contains(implode("\n", $mail->introLines), 'can you check the copy on the empty basket?');
    });
    Notification::assertCount(1);

    $this->actingAs($people['priya'])->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('data-task-note', false)
        ->assertSee('note to Priya Shah')
        ->assertSee('<span class="font-medium text-accent-fg">@Priya Shah</span>', false)
        ->assertSee('The agent doesn\'t.', false);
});

test('mentioning someone already on the task emails them without adding them again', function () {
    [$project, $task, $people] = mentionTeam();
    $task->collaborators()->attach($people['priya']->id);

    $this->actingAs($people['sam'])
        ->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => '@priya shah over to you'])
        ->assertSessionHas('status');

    expect($task->collaborators()->count())->toBe(1);
    Notification::assertSentTo($people['priya'], TaskSharedNotification::class, fn ($n) => ! $n->added
        && $n->toMail($people['priya'])->subject === 'Sam Patel mentioned you on "Fix the basket"');
});

test('several people can be mentioned at once, and a longer name is not also read as a shorter one', function () {
    [$project, $task, $people] = mentionTeam();
    $sam = User::factory()->create(['name' => 'Rae']);
    $project->organisation->members()->attach($sam->id, ['role' => OrganisationRole::Developer]);

    $this->actingAs($people['sam'])
        ->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => '@Rae Client and @Olive Owner please sign this off'])
        ->assertSessionHas('status', 'Note sent to Olive Owner and Rae Client. The agent doesn\'t see notes.');

    expect(collect(TaskNote::sole()->mentioned_user_ids)->sort()->values()->all())->toBe(collect([$people['rae']->id, $people['owner']->id])->sort()->values()->all())
        ->and($task->involves($sam))->toBeFalse();
});

test('a message with no mention, or only an email address, goes to the agent as before', function () {
    [$project, $task, $people] = mentionTeam();
    app()->instance(AgentReplier::class, Mockery::mock(AgentReplier::class)->shouldReceive('reply')->once()->getMock());

    $this->actingAs($people['sam'])
        ->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Write to priya@Priya Shah.example please'])
        ->assertRedirect();

    expect(TaskNote::count())->toBe(0)
        ->and($task->messages()->where('role', TaskMessage::ROLE_USER)->count())->toBe(1);
});

test('viewers, other teams and yourself cannot be mentioned, so the message goes to the agent as usual', function () {
    [$project, $task, $people] = mentionTeam();
    app()->instance(AgentReplier::class, Mockery::mock(AgentReplier::class)->shouldReceive('reply')->getMock());
    $stranger = User::factory()->create(['name' => 'Stan Stranger']);
    Organisation::factory()->create()->members()->attach($stranger->id, ['role' => OrganisationRole::Owner]);

    foreach (['@Vic Viewer please look', '@Stan Stranger please look', '@Sam Patel note to self'] as $body) {
        $this->actingAs($people['sam'])->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => $body]);
    }

    expect(TaskNote::count())->toBe(0)
        ->and($task->collaborators()->count())->toBe(0);
    Notification::assertNothingSent();
});

test('a reviewer on the task can mention people already on it but cannot bring someone new in', function () {
    [$project, $task, $people] = mentionTeam();
    $task->collaborators()->attach($people['rae']->id);

    $this->actingAs($people['rae'])
        ->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => '@Priya Shah can you help?'])
        ->assertSessionHas('composer_error');
    expect($task->involves($people['priya']))->toBeFalse()->and(TaskNote::count())->toBe(0);

    $this->actingAs($people['rae'])
        ->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => '@Sam Patel looks good to me'])
        ->assertSessionHas('status');
    Notification::assertSentTo($people['sam'], TaskSharedNotification::class);
});

test('the chat box suggests only teammates who can be mentioned', function () {
    [$project, $task, $people] = mentionTeam();
    $stranger = User::factory()->create(['name' => 'Stan Stranger']);
    Organisation::factory()->create()->members()->attach($stranger->id, ['role' => OrganisationRole::Owner]);

    $html = $this->actingAs($people['sam'])->get(route('projects.tasks.show', [$project, $task]))->getContent();
    preg_match('/data-mention-people=(?:\'([^\']*)\'|"([^"]*)")/', $html, $found);
    $found[1] = ($found[1] ?? '') !== '' ? $found[1] : ($found[2] ?? '');
    $names = collect(json_decode(html_entity_decode($found[1]), true))->pluck('name')->all();

    expect($names)->toBe(['Olive Owner', 'Priya Shah', 'Rae Client']);
});

test('a note from another task or team never shows on this one', function () {
    [$project, $task, $people] = mentionTeam();
    [$otherProject, $otherTask, $otherPeople] = mentionTeam();
    TaskNote::create(['task_id' => $otherTask->id, 'user_id' => $otherPeople['sam']->id, 'body' => 'Secret elsewhere', 'mentioned_user_ids' => [$otherPeople['priya']->id]]);

    $this->actingAs($people['sam'])->get(route('projects.tasks.show', [$project, $task]))->assertDontSee('Secret elsewhere');
    $this->actingAs($people['sam'])->get(route('projects.tasks.show', [$otherProject, $otherTask]))->assertNotFound();
});
