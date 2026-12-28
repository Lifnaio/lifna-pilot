<?php

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\User;

function linkedPhoto(): string
{
    return 'https://avatars.githubusercontent.com/u/777?s=96&amp;v=4';
}

function photoTeam(): array
{
    $organisation = Organisation::factory()->create(['name' => 'Acme Agency']);
    $linked = User::factory()->create(['name' => 'Sam Patel']);
    $linked->forceFill(['github_user_id' => 777, 'github_username' => 'sam-gh', 'github_linked_at' => now()])->save();
    $unlinked = User::factory()->create(['name' => 'Priya Shah', 'github_username' => 'priya-typed']);
    $organisation->members()->attach($linked->id, ['role' => OrganisationRole::Owner]);
    $organisation->members()->attach($unlinked->id, ['role' => OrganisationRole::Developer]);
    $project = Project::factory()->for($organisation)->create();
    $task = Task::factory()->for($project)->create(['created_by' => $linked->id]);
    $task->collaborators()->attach($unlinked->id, ['added_by' => $linked->id]);

    return [$organisation, $project, $task, $linked, $unlinked];
}

test('only a linked GitHub account gives a photo, found by its account number', function () {
    [, , , $linked, $unlinked] = photoTeam();

    expect($linked->avatarUrl())->toBe('https://avatars.githubusercontent.com/u/777?s=64&v=4')
        ->and($unlinked->avatarUrl())->toBeNull();
});

test('a linked person\'s GitHub photo shows in the account menu, members list, task chat and people card', function () {
    [, $project, $task, $linked] = photoTeam();

    $this->actingAs($linked)->get(route('dashboard'))->assertOk()->assertSee(linkedPhoto(), false);
    $this->get(route('members.index'))->assertOk()->assertSee(linkedPhoto(), false);
    $this->get(route('settings.account'))->assertOk()->assertSee(linkedPhoto(), false);
    $this->get(route('projects.tasks.show', [$project, $task]))->assertOk()->assertSee(linkedPhoto(), false);
});

test('the task chat shows the photo of whoever wrote each message', function () {
    [, $project, $task, $linked, $unlinked] = photoTeam();
    $task->messages()->create(['role' => TaskMessage::ROLE_USER, 'user_id' => $linked->id, 'body' => 'From Sam']);

    $this->actingAs($unlinked)->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()
        ->assertSeeInOrder(['id="task-chat"', linkedPhoto(), 'Owner'], false)
        ->assertSeeInOrder([linkedPhoto(), 'From Sam', 'data-task-people'], false);

    // Each message carries the photo twice, beside it on wide screens and inline on phones, and the people card has it once.
    expect(substr_count($this->get(route('projects.tasks.show', [$project, $task]))->getContent(), linkedPhoto()))->toBe(5);
});

test('people without a linked GitHub account keep their initial, even with a typed username', function () {
    [, $project, $task, , $unlinked] = photoTeam();

    $this->actingAs($unlinked)->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('avatars.githubusercontent.com/u/'.$unlinked->id, false)
        ->assertDontSee('priya-typed.png', false);

    $this->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()
        ->assertSee(linkedPhoto(), false)
        ->assertSeeInOrder(['data-collaborator="'.$unlinked->id.'"', 'P', 'Priya Shah'], false);
});

test('super admins see GitHub photos on the people list and team page', function () {
    [$organisation] = photoTeam();
    $admin = User::factory()->create();
    $admin->forceFill(['super_admin_at' => now(), 'two_factor_secret' => 'set', 'two_factor_confirmed_at' => now()])->save();

    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('admin.users'))->assertOk()->assertSee(linkedPhoto(), false);
    $this->get(route('admin.teams.show', $organisation))->assertOk()->assertSee(linkedPhoto(), false);
});

test('unlinking GitHub removes the photo straight away', function () {
    [, , , $linked] = photoTeam();

    $this->actingAs($linked)->delete(route('settings.account.github.destroy'))->assertRedirect();

    $this->get(route('dashboard'))->assertOk()->assertDontSee('avatars.githubusercontent.com', false);
});

test('the photo is loaded without telling GitHub which Pilot page it is on', function () {
    [, , , $linked] = photoTeam();

    $this->actingAs($linked)->get(route('dashboard'))
        ->assertOk()
        ->assertSee('referrerpolicy="no-referrer"', false);
});

test('team notes show the photo of whoever wrote them', function () {
    [, $project, $task, $linked, $unlinked] = photoTeam();
    $task->notes()->create(['user_id' => $linked->id, 'body' => 'A note from Sam', 'mentioned_user_ids' => []]);

    $this->actingAs($unlinked)->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()
        ->assertSeeInOrder([linkedPhoto(), 'A note from Sam'], false);
});
