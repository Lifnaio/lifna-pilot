<?php

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Services\OrganisationService;
use App\Services\ProjectService;

function organisationWith(User $user, OrganisationRole $role): Organisation
{
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role]);

    return $organisation;
}

test('users only see projects in organisations they belong to', function () {
    $alice = User::factory()->create();
    $bob = User::factory()->create();
    $aliceProject = Project::factory()->for(organisationWith($alice, OrganisationRole::Viewer))->create();
    $bobProject = Project::factory()->for(organisationWith($bob, OrganisationRole::Owner))->create();

    expect(Project::visibleTo($alice)->pluck('id')->all())->toBe([$aliceProject->id])
        ->and(Project::visibleTo($bob)->pluck('id')->all())->toBe([$bobProject->id]);
});

test('a user with no organisation sees no projects', function () {
    Project::factory()->create();

    expect(Project::visibleTo(User::factory()->create())->count())->toBe(0);
});

test('non-members are denied every project ability', function (string $ability) {
    $outsider = User::factory()->create();
    $project = Project::factory()->for(organisationWith(User::factory()->create(), OrganisationRole::Owner))->create();

    expect($outsider->can($ability, $project))->toBeFalse();
})->with(['view', 'update', 'delete', 'createTask', 'review']);

test('non-members are denied every organisation ability', function (string $ability) {
    $organisation = organisationWith(User::factory()->create(), OrganisationRole::Owner);

    expect(User::factory()->create()->can($ability, $organisation))->toBeFalse();
})->with(['view', 'manageMembers', 'createProject', 'delete']);

test('project abilities follow the member role', function (OrganisationRole $role, array $allowed) {
    $user = User::factory()->create();
    $project = Project::factory()->for(organisationWith($user, $role))->create();

    $granted = collect(['view', 'update', 'delete', 'createTask', 'review'])
        ->filter(fn (string $ability) => $user->can($ability, $project))
        ->values()
        ->all();

    expect($granted)->toBe($allowed);
})->with([
    'owner' => [OrganisationRole::Owner, ['view', 'update', 'delete', 'createTask', 'review']],
    'admin' => [OrganisationRole::Admin, ['view', 'update', 'delete', 'createTask', 'review']],
    'developer' => [OrganisationRole::Developer, ['view', 'createTask', 'review']],
    'reviewer' => [OrganisationRole::Reviewer, ['view', 'review']],
    'viewer' => [OrganisationRole::Viewer, ['view']],
]);

test('only owners can delete an organisation', function (OrganisationRole $role, bool $allowed) {
    $user = User::factory()->create();

    expect($user->can('delete', organisationWith($user, $role)))->toBe($allowed);
})->with([
    [OrganisationRole::Owner, true],
    [OrganisationRole::Admin, false],
    [OrganisationRole::Developer, false],
]);

test('project slugs are unique per organisation, not globally', function () {
    $owner = User::factory()->create();
    $organisations = app(OrganisationService::class);
    $projects = app(ProjectService::class);
    $acme = $organisations->create($owner, 'Acme');
    $globex = $organisations->create($owner, 'Globex');

    $a = $projects->create($acme, $owner, ['name' => 'Website']);
    $b = $projects->create($acme, $owner, ['name' => 'Website']);
    $c = $projects->create($globex, $owner, ['name' => 'Website']);

    expect([$a->slug, $b->slug, $c->slug])->toBe(['website', 'website-2', 'website']);
});

test('deleting a project soft-deletes it and audits the actor', function () {
    $owner = User::factory()->create();
    $organisation = app(OrganisationService::class)->create($owner, 'Acme');
    $project = app(ProjectService::class)->create($organisation, $owner, ['name' => 'Website']);

    app(ProjectService::class)->delete($project, $owner);

    expect(Project::withTrashed()->find($project->id)->trashed())->toBeTrue()
        ->and($organisation->auditEvents()->where('action', 'project.deleted')->value('actor_id'))->toBe($owner->id);
});
