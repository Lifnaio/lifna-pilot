<?php

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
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

test('your unfinished tasks lead the overview, and everyone else\'s follow', function () {
    [$user, $project] = overviewTeam();
    $teammate = User::factory()->create(['name' => 'Alex']);
    $project->organisation->members()->attach($teammate->id, ['role' => OrganisationRole::Developer]);

    $mine = Task::factory()->for($project)->create(['title' => 'Fix VAT rounding', 'created_by' => $user->id, 'status' => Task::STATUS_PLAN_READY]);
    $shared = Task::factory()->for($project)->create(['title' => 'Speed up search', 'created_by' => $teammate->id]);
    $shared->collaborators()->attach($user->id, ['added_by' => $teammate->id]);
    Task::factory()->for($project)->create(['title' => 'Gift wrap option', 'created_by' => $teammate->id]);
    Task::factory()->for($project)->create(['title' => 'Old typo', 'created_by' => $user->id, 'status' => Task::STATUS_PR_CLOSED]);

    $html = $this->actingAs($user)->get(route('projects.show', $project))
        ->assertOk()
        ->assertSeeInOrder(['Your tasks', 'Fix VAT rounding', 'Pick up next', 'Everything else in this project', 'Gift wrap option'])
        ->getContent();

    preg_match('/data-your-tasks.*?(?=data-pick-up-next)/s', $html, $yours);
    expect($yours[0])->toContain('Fix VAT rounding')->toContain('Speed up search')->toContain('Plan to review')
        ->not->toContain('Gift wrap option')->not->toContain('Old typo')
        ->and(substr_count($html, 'Fix VAT rounding</p>'))->toBe(1)
        ->and(substr_count($html, route('projects.tasks.show', [$project, $mine]).'"'))->toBeGreaterThanOrEqual(1);
});

test('repositories, their health and the live site are on their own tab', function () {
    [$user, $project, $repository] = overviewTeam(OrganisationRole::Admin);

    $this->actingAs($user)->get(route('projects.show', $project))
        ->assertOk()
        ->assertSee(route('projects.repositories.index', $project), false)
        ->assertDontSee('Repository health')
        ->assertDontSee(route('projects.repositories.notes', [$project, $repository]), false);

    $this->get(route('projects.repositories.index', $project))
        ->assertOk()
        ->assertSee('acme/shop')
        ->assertSee('Repository health · acme/shop')
        ->assertSee('data-confirm="Remove acme/shop from this project?', false)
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
