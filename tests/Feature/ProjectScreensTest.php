<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;

function memberOf(OrganisationRole $role, ?User $user = null): array
{
    $user ??= User::factory()->create();
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role]);

    return [$user, $organisation];
}

test('guests are sent to the login page', function () {
    $this->get('/projects')->assertRedirect('/login');
    $this->get('/projects/create')->assertRedirect('/login');
});

test('the projects list shows only the current organisation\'s projects', function () {
    [$user, $organisation] = memberOf(OrganisationRole::Developer);
    Project::factory()->for($organisation)->create(['name' => 'Ours']);
    Project::factory()->create(['name' => 'Someone else\'s']);

    $this->actingAs($user)->get('/projects')
        ->assertOk()
        ->assertSee('Ours')
        ->assertDontSee('Someone else\'s');
});

test('an admin can create a project and it is audited', function () {
    [$user, $organisation] = memberOf(OrganisationRole::Admin);

    $response = $this->actingAs($user)->post('/projects', ['name' => 'Checkout', 'description' => 'Shop']);

    $project = Project::sole();
    $response->assertRedirect(route('projects.show', $project));
    expect($project->organisation_id)->toBe($organisation->id)
        ->and($project->description)->toBe('Shop')
        ->and(AuditEvent::where('action', 'project.created')->where('actor_id', $user->id)->exists())->toBeTrue();
});

test('developers, reviewers and viewers cannot create projects', function (OrganisationRole $role) {
    [$user] = memberOf($role);

    $this->actingAs($user)->get('/projects/create')->assertForbidden();
    $this->actingAs($user)->post('/projects', ['name' => 'Nope'])->assertForbidden();

    expect(Project::count())->toBe(0);
})->with([OrganisationRole::Developer, OrganisationRole::Reviewer, OrganisationRole::Viewer]);

test('a project name is required and bounded', function () {
    [$user] = memberOf(OrganisationRole::Owner);

    $this->actingAs($user)->post('/projects', ['name' => ''])->assertSessionHasErrors('name');
    $this->actingAs($user)->post('/projects', ['name' => str_repeat('a', 101)])->assertSessionHasErrors('name');
});

test('members can view a project', function () {
    [$user, $organisation] = memberOf(OrganisationRole::Viewer);
    $project = Project::factory()->for($organisation)->create(['name' => 'Visible']);

    $this->actingAs($user)->get(route('projects.show', $project))->assertOk()->assertSee('Visible');
});

test('another organisation\'s project is a 404, not a 403', function () {
    [$user] = memberOf(OrganisationRole::Owner);
    $foreign = Project::factory()->create();

    $this->actingAs($user)->get(route('projects.show', $foreign))->assertNotFound();
});

test('a project is created in the organisation the user switched to', function () {
    $user = User::factory()->create();
    [, $personal] = memberOf(OrganisationRole::Owner, $user);
    $personal->update(['personal' => true]);
    [, $team] = memberOf(OrganisationRole::Admin, $user);

    $this->actingAs($user)->post(route('organisations.switch', $team))->assertRedirect(route('projects.index'));
    $this->actingAs($user)->post('/projects', ['name' => 'Team project']);

    expect(Project::sole()->organisation_id)->toBe($team->id);
});

test('users cannot switch to an organisation they do not belong to', function () {
    [$user] = memberOf(OrganisationRole::Owner);
    $foreign = Organisation::factory()->create();

    $this->actingAs($user)->post(route('organisations.switch', $foreign))->assertNotFound();
    expect(session('current_organisation_id'))->toBeNull();
});

test('removal from an organisation drops it as the current one', function () {
    $user = User::factory()->create();
    [, $personal] = memberOf(OrganisationRole::Owner, $user);
    $personal->update(['personal' => true]);
    [, $team] = memberOf(OrganisationRole::Developer, $user);
    Project::factory()->for($team)->create(['name' => 'Team secret']);

    $this->actingAs($user)->post(route('organisations.switch', $team));
    $team->members()->detach($user->id);

    $this->actingAs($user)->get('/projects')->assertOk()->assertDontSee('Team secret');
});

test('the dashboard and sidebar render for a new user', function () {
    [$user] = memberOf(OrganisationRole::Owner);

    $this->actingAs($user)->get('/dashboard')
        ->assertOk()
        ->assertSee('Finish setting up Pilot')
        ->assertSeeInOrder(['Connect GitHub or GitLab', 'Add a repository', 'Add an AI provider key', 'Connect Jira', 'Invite your team'])
        ->assertSee(route('repositories.index'));
});

test('the sidebar lists the current organisation\'s projects only', function () {
    [$user, $organisation] = memberOf(OrganisationRole::Developer);
    $project = Project::factory()->for($organisation)->create(['name' => 'Sidebar project']);
    Project::factory()->create(['name' => 'Not mine']);

    $this->actingAs($user)->get(route('projects.show', $project))
        ->assertOk()
        ->assertSee('Sidebar project')
        ->assertDontSee('Not mine')
        ->assertDontSee('New project');
});
