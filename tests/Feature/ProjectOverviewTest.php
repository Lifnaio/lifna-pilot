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

test('an address Pilot doesn\'t know keeps a signed-in person inside the app, and a visitor gets the plain page', function () {
    [$user] = overviewTeam();

    $this->get('/no-such-page')->assertNotFound()->assertDontSee('data-lifna-app-header', false);
    $this->actingAs($user)->get('/no-such-page')->assertNotFound()->assertSee('data-lifna-app-header', false)->assertSee('We can\'t find that page');
});
