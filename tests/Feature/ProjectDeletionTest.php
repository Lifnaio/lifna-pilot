<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;

function projectOwnedBy(OrganisationRole $role): array
{
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role]);
    $project = Project::factory()->for($organisation)->create(['name' => 'Auctioneer']);

    return [$user, $project];
}

test('owners and admins see the delete option in project settings', function (OrganisationRole $role) {
    [$user, $project] = projectOwnedBy($role);
    ProjectRepository::factory()->for($project)->create();
    Task::factory()->for($project)->count(2)->create();

    $this->actingAs($user)->get(route('projects.show', $project))->assertSee(route('projects.settings', $project));
    $this->actingAs($user)->get(route('projects.settings', $project))
        ->assertOk()
        ->assertSee('Delete project')
        ->assertSee('2 tasks')
        ->assertSee('1 repository')
        ->assertSee('Type <span class="font-semibold text-slate-900">Auctioneer</span> to confirm', false);
})->with([OrganisationRole::Owner, OrganisationRole::Admin]);

test('other members can neither see the settings nor delete the project', function (OrganisationRole $role) {
    [$user, $project] = projectOwnedBy($role);

    $this->actingAs($user)->get(route('projects.show', $project))->assertDontSee(route('projects.settings', $project));
    $this->actingAs($user)->get(route('projects.settings', $project))->assertForbidden();
    $this->actingAs($user)->delete(route('projects.destroy', $project), ['confirm_name' => 'Auctioneer'])->assertForbidden();

    expect($project->fresh()->trashed())->toBeFalse();
})->with([OrganisationRole::Developer, OrganisationRole::Reviewer, OrganisationRole::Viewer]);

test('an owner can delete a project by typing its name, and it is audited', function () {
    [$user, $project] = projectOwnedBy(OrganisationRole::Owner);
    $repository = ProjectRepository::factory()->for($project)->create();
    $task = Task::factory()->for($project)->create(['project_repository_id' => $repository->id]);

    $this->actingAs($user)->delete(route('projects.destroy', $project), ['confirm_name' => 'Auctioneer'])
        ->assertRedirect(route('projects.index'))
        ->assertSessionHas('status', 'Deleted Auctioneer.');

    // Soft deleted, so the tasks and repository links can be restored with the project.
    expect(Project::withTrashed()->find($project->id)->trashed())->toBeTrue()
        ->and(Task::find($task->id))->not->toBeNull()
        ->and(ProjectRepository::find($repository->id))->not->toBeNull();

    $event = AuditEvent::where('action', 'project.deleted')->sole();
    expect($event->actor_id)->toBe($user->id)
        ->and($event->organisation_id)->toBe($project->organisation_id)
        ->and($event->metadata)->toMatchArray(['name' => 'Auctioneer']);

    $this->get(route('projects.index'))->assertDontSee(route('projects.show', $project));
    $this->get(route('projects.show', $project))->assertNotFound();
    $this->get(route('projects.tasks.show', [$project, $task]))->assertNotFound();
});

test('the project is kept unless its name is typed exactly', function (?string $typed) {
    [$user, $project] = projectOwnedBy(OrganisationRole::Admin);

    $this->actingAs($user)->from(route('projects.settings', $project))
        ->delete(route('projects.destroy', $project), ['confirm_name' => $typed])
        ->assertRedirect(route('projects.settings', $project))
        ->assertSessionHasErrors('confirm_name');

    expect($project->fresh()->trashed())->toBeFalse()
        ->and(AuditEvent::where('action', 'project.deleted')->exists())->toBeFalse();
})->with([null, 'auctioneer', 'Auction', 'Something else']);

test('a name with commas still confirms', function () {
    [$user, $project] = projectOwnedBy(OrganisationRole::Owner);
    $project->update(['name' => 'Shop, checkout']);

    $this->actingAs($user)->delete(route('projects.destroy', $project), ['confirm_name' => 'Shop, checkout'])
        ->assertRedirect(route('projects.index'));

    expect($project->fresh()->trashed())->toBeTrue();
});

test('a project can\'t be deleted while Pilot is writing a change in it', function () {
    [$user, $project] = projectOwnedBy(OrganisationRole::Owner);
    Task::factory()->for($project)->create(['status' => Task::STATUS_IMPLEMENTING]);

    $this->actingAs($user)->from(route('projects.settings', $project))
        ->delete(route('projects.destroy', $project), ['confirm_name' => 'Auctioneer'])
        ->assertRedirect(route('projects.settings', $project))
        ->assertSessionHas('error', 'Pilot is writing a change in this project. Delete it once that has finished.');

    expect($project->fresh()->trashed())->toBeFalse();
});

test('an owner of another team can\'t see or delete the project', function () {
    [, $project] = projectOwnedBy(OrganisationRole::Owner);
    [$outsider] = projectOwnedBy(OrganisationRole::Owner);

    $this->actingAs($outsider)->get(route('projects.settings', $project))->assertNotFound();
    $this->actingAs($outsider)->delete(route('projects.destroy', $project), ['confirm_name' => 'Auctioneer'])->assertNotFound();

    expect($project->fresh()->trashed())->toBeFalse();
});

test('a deleted project\'s name can be used again', function () {
    [$user, $project] = projectOwnedBy(OrganisationRole::Owner);
    $this->actingAs($user)->delete(route('projects.destroy', $project), ['confirm_name' => 'Auctioneer']);

    $this->actingAs($user)->post('/projects', ['name' => 'Auctioneer'])->assertRedirect();

    expect(Project::where('name', 'Auctioneer')->sole()->id)->not->toBe($project->id);
});
