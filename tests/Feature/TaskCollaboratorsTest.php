<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Notifications\TaskSharedNotification;
use Illuminate\Support\Facades\Notification;

function sharedTaskTeam(): array
{
    $organisation = Organisation::factory()->create();
    $people = [];
    foreach (['owner' => OrganisationRole::Owner, 'sam' => OrganisationRole::Developer, 'priya' => OrganisationRole::Developer, 'rae' => OrganisationRole::Reviewer, 'vic' => OrganisationRole::Viewer] as $key => $role) {
        $people[$key] = User::factory()->create(['name' => ucfirst($key)]);
        $organisation->members()->attach($people[$key]->id, ['role' => $role]);
    }
    $project = Project::factory()->for($organisation)->create();
    $task = Task::factory()->for($project)->create(['created_by' => $people['sam']->id, 'title' => 'Fix the basket']);

    return [$project, $task, $people];
}

beforeEach(fn () => Notification::fake());

test('the owner adds a teammate, who is emailed and shown on the task', function () {
    [$project, $task, $people] = sharedTaskTeam();

    $this->actingAs($people['sam'])
        ->post(route('projects.tasks.collaborators.store', [$project, $task]), ['user_id' => $people['priya']->id])
        ->assertRedirect()
        ->assertSessionHas('status', 'Priya can now work on this task with you. They\'ve been emailed.');

    expect($task->involves($people['priya']))->toBeTrue()
        ->and($task->collaborators()->sole()->pivot->added_by)->toBe($people['sam']->id)
        ->and(AuditEvent::where('action', 'task.collaborator_added')->sole()->metadata)->toBe(['user_id' => $people['priya']->id]);
    Notification::assertSentTo($people['priya'], TaskSharedNotification::class, fn ($n) => $n->task->is($task) && $n->sharedBy->is($people['sam']));

    $this->actingAs($people['priya'])->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()
        ->assertSee('Working on it too')
        ->assertSee('Take yourself off this task');
});

test('collaborators can share further and see the task spend, but sharing grants no plan approval', function () {
    [$project, $task, $people] = sharedTaskTeam();
    $task->collaborators()->attach($people['priya']->id);

    $this->actingAs($people['priya'])
        ->post(route('projects.tasks.collaborators.store', [$project, $task]), ['user_id' => $people['owner']->id])
        ->assertSessionHas('status');

    $this->actingAs($people['priya'])->get(route('projects.tasks.show', [$project, $task]))->assertSee('AI spend');
    expect($people['priya']->can('approvePlan', $project))->toBeFalse();
});

test('a developer who is not on the task cannot share it, but an admin can', function () {
    [$project, $task, $people] = sharedTaskTeam();
    $outsider = User::factory()->create(['name' => 'Dev']);
    $project->organisation->members()->attach($outsider->id, ['role' => OrganisationRole::Developer]);

    $this->actingAs($outsider)
        ->post(route('projects.tasks.collaborators.store', [$project, $task]), ['user_id' => $outsider->id])
        ->assertSessionHas('error');
    $this->actingAs($outsider)->get(route('projects.tasks.show', [$project, $task]))->assertDontSee('Add someone');

    $this->actingAs($people['owner'])
        ->post(route('projects.tasks.collaborators.store', [$project, $task]), ['user_id' => $outsider->id])
        ->assertSessionHas('status');

    expect($task->involves($outsider))->toBeTrue();
});

test('viewers cannot be added, as they only read', function () {
    [$project, $task, $people] = sharedTaskTeam();

    $this->actingAs($people['sam'])
        ->post(route('projects.tasks.collaborators.store', [$project, $task]), ['user_id' => $people['vic']->id])
        ->assertSessionHas('error', 'Vic is a viewer, so they can only read tasks. Change their role under Members first.');

    expect($task->collaborators()->count())->toBe(0);
    $this->actingAs($people['sam'])->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('value="'.$people['rae']->id.'"', false)
        ->assertDontSee('value="'.$people['vic']->id.'"', false);
});

test('a reviewer added to a task can chat and answer on it, but not on other tasks or share it', function () {
    [$project, $task, $people] = sharedTaskTeam();
    $other = Task::factory()->for($project)->create(['created_by' => $people['sam']->id]);
    $rae = $people['rae'];

    expect($rae->can('chat', $task))->toBeFalse();
    $this->actingAs($rae)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Hi'])->assertForbidden();

    $this->actingAs($people['sam'])
        ->post(route('projects.tasks.collaborators.store', [$project, $task]), ['user_id' => $rae->id])
        ->assertSessionHas('status');

    expect($rae->can('chat', $task))->toBeTrue()
        ->and($rae->can('chat', $other))->toBeFalse()
        ->and($rae->can('createTask', $project))->toBeFalse()
        ->and($rae->can('approvePlan', $project))->toBeFalse();

    $this->actingAs($rae)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('Reply to the agent')
        ->assertDontSee('Add someone');
    $this->actingAs($rae)->get(route('projects.tasks.show', [$project, $other]))->assertDontSee('Reply to the agent');
    $this->actingAs($rae)->post(route('projects.tasks.messages.store', [$project, $other]), ['body' => 'Hi'])->assertForbidden();
    $this->actingAs($rae)
        ->post(route('projects.tasks.collaborators.store', [$project, $task]), ['user_id' => $people['priya']->id])
        ->assertSessionHas('error');
});

test('viewers and reviewers not on a task still cannot chat on it', function (string $who) {
    [$project, $task, $people] = sharedTaskTeam();

    expect($people[$who]->can('chat', $task))->toBeFalse()
        ->and($people['priya']->can('chat', $task))->toBeTrue();
})->with(['rae', 'vic']);

test('a task planned ahead cannot be shared until someone picks it up', function () {
    [$project, $task, $people] = sharedTaskTeam();
    $task->forceFill(['created_by' => null, 'planned_ahead_at' => now(), 'picked_up_at' => null])->save();

    $this->actingAs($people['owner'])
        ->post(route('projects.tasks.collaborators.store', [$project, $task]), ['user_id' => $people['priya']->id])
        ->assertSessionHas('error');
    $this->actingAs($people['owner'])->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('Nobody yet')
        ->assertDontSee('Add someone');
});

test('the owner and existing collaborators cannot be added twice', function () {
    [$project, $task, $people] = sharedTaskTeam();
    $task->collaborators()->attach($people['priya']->id);

    foreach (['sam', 'priya'] as $who) {
        $this->actingAs($people['sam'])
            ->post(route('projects.tasks.collaborators.store', [$project, $task]), ['user_id' => $people[$who]->id])
            ->assertSessionHas('error', ucfirst($who).' is already on this task.');
    }
    expect($task->collaborators()->count())->toBe(1);
});

test('people from another team cannot be added, and cannot add themselves or see the task', function () {
    [$project, $task, $people] = sharedTaskTeam();
    $stranger = User::factory()->create(['name' => 'Stranger']);
    $otherTeam = Organisation::factory()->create();
    $otherTeam->members()->attach($stranger->id, ['role' => OrganisationRole::Owner]);

    $this->actingAs($people['sam'])
        ->post(route('projects.tasks.collaborators.store', [$project, $task]), ['user_id' => $stranger->id])
        ->assertSessionHas('error', 'That person isn\'t in this team.');
    $this->actingAs($people['sam'])->get(route('projects.tasks.show', [$project, $task]))->assertDontSee('Stranger');

    $this->actingAs($stranger)
        ->post(route('projects.tasks.collaborators.store', [$project, $task]), ['user_id' => $stranger->id])
        ->assertNotFound();
    $this->actingAs($stranger)->get(route('projects.tasks.show', [$project, $task]))->assertNotFound();

    expect($task->collaborators()->count())->toBe(0)
        ->and($task->involves($stranger))->toBeFalse();
    Notification::assertNothingSent();
});

test('a task from another project cannot be shared through this project', function () {
    [$project, $task, $people] = sharedTaskTeam();
    $other = Project::factory()->for($project->organisation)->create();

    $this->actingAs($people['sam'])
        ->post(route('projects.tasks.collaborators.store', [$other, $task]), ['user_id' => $people['priya']->id])
        ->assertNotFound();
});

test('collaborators can leave, and the owner can take them off', function () {
    [$project, $task, $people] = sharedTaskTeam();
    $task->collaborators()->attach([$people['priya']->id, $people['owner']->id]);

    $this->actingAs($people['priya'])
        ->delete(route('projects.tasks.collaborators.destroy', [$project, $task, $people['priya']]))
        ->assertRedirect(route('projects.show', $project));

    $this->actingAs($people['sam'])
        ->delete(route('projects.tasks.collaborators.destroy', [$project, $task, $people['owner']]))
        ->assertSessionHas('status', 'Owner is no longer on this task.');

    expect($task->collaborators()->count())->toBe(0)
        ->and(AuditEvent::where('action', 'task.collaborator_removed')->count())->toBe(2);
});

test('someone not on the task cannot take collaborators off it', function () {
    [$project, $task, $people] = sharedTaskTeam();
    $task->collaborators()->attach($people['priya']->id);
    $dev = User::factory()->create();
    $project->organisation->members()->attach($dev->id, ['role' => OrganisationRole::Developer]);

    $this->actingAs($dev)
        ->delete(route('projects.tasks.collaborators.destroy', [$project, $task, $people['priya']]))
        ->assertSessionHas('error');
    // Only collaborators resolve in the route, so the owner's id can't be "removed".
    $this->actingAs($people['owner'])
        ->delete(route('projects.tasks.collaborators.destroy', [$project, $task, $people['sam']]))
        ->assertNotFound();

    expect($task->collaborators()->count())->toBe(1);
});

test('someone who leaves the team drops off the task', function () {
    [$project, $task, $people] = sharedTaskTeam();
    $task->collaborators()->attach($people['priya']->id);
    $project->organisation->members()->detach($people['priya']->id);

    expect($task->involves($people['priya']))->toBeFalse();
    $this->actingAs($people['sam'])->get(route('projects.tasks.show', [$project, $task]))->assertDontSee('Working on it too');
});

test('shared tasks are marked in the sidebar, on the project page and on the overview', function () {
    [$project, $task, $people] = sharedTaskTeam();
    $solo = Task::factory()->for($project)->create(['created_by' => $people['sam']->id, 'title' => 'Tidy the footer']);
    $task->collaborators()->attach([$people['priya']->id, $people['rae']->id]);

    expect(Task::withSharedCount()->find($task->id)->shared_with_count)->toBe(2)
        ->and(Task::withSharedCount()->find($solo->id)->shared_with_count)->toBe(0);

    $this->actingAs($people['sam'])->get(route('projects.show', $project))
        ->assertSee('shared with 2 others')
        ->assertSee('Shared task');
    $this->actingAs($people['sam'])->get(route('dashboard'))->assertSee('shared with 2 others');

    // Someone who left the team no longer makes the task look shared.
    $project->organisation->members()->detach([$people['priya']->id, $people['rae']->id]);
    expect(Task::withSharedCount()->find($task->id)->shared_with_count)->toBe(0);
    $this->actingAs($people['sam'])->get(route('projects.show', $project))
        ->assertDontSee('shared with')
        ->assertDontSee('Shared task');
});

test('people can be added from beside Send in the chat box, landing back at the conversation', function () {
    [$project, $task, $people] = sharedTaskTeam();
    $task->collaborators()->attach($people['rae']->id);

    $page = $this->actingAs($people['sam'])->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()
        ->assertSee('data-add-person', false)
        ->assertSee('Add person')
        ->assertSee('form="add-person-'.$people['priya']->id.'"', false)
        ->assertSee('id="add-person-'.$people['priya']->id.'"', false)
        ->assertDontSee('id="add-person-'.$people['vic']->id.'"', false)
        ->assertDontSee('id="add-person-'.$people['rae']->id.'"', false);
    expect($page->getContent())->toContain('Sam and Rae');

    $this->actingAs($people['sam'])
        ->post(route('projects.tasks.collaborators.store', [$project, $task]), ['user_id' => $people['priya']->id, 'from' => 'chat'])
        ->assertRedirect(route('projects.tasks.show', [$project, $task]).'#latest');

    expect($task->involves($people['priya']))->toBeTrue();
});

test('the chat bar keeps to one calm row: icon buttons, faces for the people involved and a short hint', function () {
    [$project, $task, $people] = sharedTaskTeam();
    $task->collaborators()->attach($people['rae']->id);

    $page = $this->actingAs($people['sam'])->get(route('projects.tasks.show', [$project, $task]))->assertOk();

    $page->assertSeeInOrder(['data-composer-bar', '<span class="sr-only">Attach screenshots</span>', 'title="Working on this: Sam and Rae"', 'data-composer-people', 'Enter to send, Shift+Enter for a new line', '<span class="sr-only">Add person</span>', 'Send'], false)
        ->assertDontSee('Paste or drop screenshots here.');
    expect(substr_count($page->getContent(), 'data-composer-person='))->toBe(2);
});

test('the chat box offers no Add person to someone who cannot share the task', function () {
    [$project, $task, $people] = sharedTaskTeam();
    $dev = User::factory()->create();
    $project->organisation->members()->attach($dev->id, ['role' => OrganisationRole::Developer]);

    $this->actingAs($dev)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('Reply to the agent')
        ->assertDontSee('data-add-person', false)
        ->assertDontSee('id="add-person-', false);
});

test('the email says who added you, to what, where it is at, and links to the task', function () {
    [$project, $task, $people] = sharedTaskTeam();
    $task->update(['status' => Task::STATUS_PLAN_READY]);

    $mail = (new TaskSharedNotification($task->fresh(), $people['sam']))->toMail($people['priya']);

    expect($mail->subject)->toBe('Sam added you to "Fix the basket"')
        ->and(implode("\n", $mail->introLines))->toContain('Sam added you to "Fix the basket" in '.$project->name)->toContain('Plan ready for review')
        ->and($mail->actionUrl)->toBe(route('projects.tasks.show', [$project, $task]));
});
