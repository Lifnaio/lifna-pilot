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
    $this->get('/settings/repository-defaults')->assertRedirect('/login');
});

test('projects and groups are gone: the old list lands on Repositories and nothing can create one', function () {
    [$user] = memberOf(OrganisationRole::Owner);

    $this->actingAs($user)->get('/projects')->assertRedirect(route('repositories.index'));
    $this->get('/projects/create')->assertNotFound();
    $this->post('/projects', ['name' => 'Nope'])->assertStatus(405);

    expect(Project::count())->toBe(0);
});

test('a team gets its one workspace the first time someone adds a repository, and only once', function () {
    [$user, $organisation] = memberOf(OrganisationRole::Admin);

    $this->actingAs($user)->get(route('repositories.add'))->assertRedirect();
    $this->get(route('repositories.add'))->assertRedirect();

    $project = Project::sole();
    expect($project->organisation_id)->toBe($organisation->id)
        ->and($project->name)->toBe($organisation->name)
        ->and(AuditEvent::where('action', 'project.created')->where('actor_id', $user->id)->count())->toBe(1);
});

test('developers, reviewers and viewers cannot add repositories', function (OrganisationRole $role) {
    [$user] = memberOf($role);

    $this->actingAs($user)->get(route('repositories.add'))->assertForbidden();

    expect(Project::count())->toBe(0);
})->with([OrganisationRole::Developer, OrganisationRole::Reviewer, OrganisationRole::Viewer]);

test('members can view the team\'s tasks', function () {
    [$user, $organisation] = memberOf(OrganisationRole::Viewer);
    $project = Project::factory()->for($organisation)->create(['name' => 'Visible']);

    $this->actingAs($user)->get(route('projects.show', $project))->assertOk()->assertSee('Tasks');
});

test('another organisation\'s project is a 404, not a 403', function () {
    [$user] = memberOf(OrganisationRole::Owner);
    $foreign = Project::factory()->create();

    $this->actingAs($user)->get(route('projects.show', $foreign))->assertNotFound();
});

test('switching team lands on the Overview of that team', function () {
    $user = User::factory()->create();
    [, $personal] = memberOf(OrganisationRole::Owner, $user);
    $personal->update(['personal' => true]);
    [, $team] = memberOf(OrganisationRole::Admin, $user);

    $this->actingAs($user)->post(route('organisations.switch', $team))->assertRedirect(route('dashboard'));
    $this->get(route('repositories.add'));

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

    $this->actingAs($user)->get(route('repositories.index'))->assertOk()->assertDontSee('Team secret');
});

test('the dashboard and sidebar render for a new user', function () {
    [$user] = memberOf(OrganisationRole::Owner);

    $this->actingAs($user)->get('/dashboard')
        ->assertOk()
        ->assertSee('Finish setting up Pilot')
        ->assertSeeInOrder(['Connect GitHub or GitLab', 'Add a repository', 'Add an AI provider key', 'Connect Jira', 'Invite your team'])
        ->assertSee(route('repositories.index'));
});

test('the sidebar never offers projects', function () {
    [$user, $organisation] = memberOf(OrganisationRole::Developer);
    $project = Project::factory()->for($organisation)->create(['name' => 'Sidebar project']);

    $this->actingAs($user)->get(route('projects.show', $project))
        ->assertOk()
        ->assertDontSee('Sidebar project')
        ->assertDontSee('New project')
        ->assertDontSee('New group');
});
