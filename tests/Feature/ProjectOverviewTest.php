<?php

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\User;

function overviewTeam(OrganisationRole $role = OrganisationRole::Developer): array
{
    $user = User::factory()->create(['name' => 'Sam']);
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role]);
    $project = Project::factory()->for($organisation)->create(['name' => 'Shop']);
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);

    return [$user, $project, $repository];
}

test('an old project link lands on the team\'s tasks, and another team\'s project is still not found', function () {
    [$user, $project] = overviewTeam();
    $foreign = Project::factory()->create();

    $this->actingAs($user)->get(route('projects.show', $project))->assertRedirect(route('tasks.index', ['scope' => 'all']));
    $this->get(route('projects.show', [$project, 'archived' => 1]))->assertRedirect(route('tasks.index', ['scope' => 'archived']));
    $this->get(route('projects.show', $foreign))->assertNotFound();
});

test('repository health and the live site have their own page, reached from Repositories', function () {
    [$user, $project, $repository] = overviewTeam(OrganisationRole::Admin);

    $this->actingAs($user)->get(route('repositories.index'))
        ->assertOk()
        ->assertSee(route('projects.repositories.index', [$project, 'repository' => $repository->id]).'#repository-'.$repository->id, false);

    $this->get(route('projects.repositories.index', $project))
        ->assertOk()
        ->assertSee('acme/shop')
        ->assertSee('id="repository-'.$repository->id.'"', false)
        ->assertSee('Repository health')
        ->assertSee('data-confirm="Remove acme/shop from Pilot?', false)
        ->assertSee(route('projects.repositories.create', $project), false);
});

test('viewers can see the repositories tab but not change it', function () {
    [$user, $project, $repository] = overviewTeam(OrganisationRole::Viewer);

    $this->actingAs($user)->get(route('projects.repositories.index', $project))
        ->assertOk()
        ->assertSee('acme/shop')
        ->assertDontSee('action="'.route('projects.repositories.destroy', [$project, $repository]).'"', false)
        ->assertDontSee(route('projects.repositories.create', $project), false);
});

test('another team cannot open a project\'s repositories tab', function () {
    [, $project] = overviewTeam();
    $outsider = User::factory()->create();
    Organisation::factory()->create()->members()->attach($outsider->id, ['role' => OrganisationRole::Owner]);

    $this->actingAs($outsider)->get(route('projects.repositories.index', $project))->assertNotFound();
});

test('an address Pilot doesn\'t know keeps a signed-in person inside the app, and a visitor gets the plain page', function () {
    [$user] = overviewTeam();

    $this->get('/no-such-page')->assertNotFound()->assertDontSee('data-lifna-app-header', false);
    $this->actingAs($user)->get('/no-such-page')->assertNotFound()->assertSee('data-lifna-app-header', false)->assertSee('We can\'t find that page');
});
