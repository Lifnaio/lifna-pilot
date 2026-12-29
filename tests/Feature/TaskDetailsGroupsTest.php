<?php

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Http;

function detailsTask(OrganisationRole $role, array $extra = []): array
{
    Http::fake();
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role]);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);
    $task = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'created_by' => $user->id, 'title' => 'Fix VAT rounding', ...$extra]);

    return [$user, $project, $task];
}

/** @return array<string, string> each group's HTML, by its name, in page order */
function detailsGroups(string $html): array
{
    $parts = preg_split('/data-details-group="([a-z]+)"/', substr($html, strpos($html, 'data-task-details')), flags: PREG_SPLIT_DELIM_CAPTURE);
    array_shift($parts);

    return array_combine(...array_map(fn ($offset) => array_values(array_filter($parts, fn ($i) => $i % 2 === $offset, ARRAY_FILTER_USE_KEY)), [0, 1]));
}

test('Task details sorts its cards into Progress, Development, Context and Advanced', function () {
    [$owner, $project, $task] = detailsTask(OrganisationRole::Owner, ['source' => Task::SOURCE_JIRA, 'external_id' => 'SHOP-12', 'external_url' => 'https://acme.atlassian.net/browse/SHOP-12']);

    $groups = detailsGroups($this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))->assertOk()->getContent());

    expect(array_keys($groups))->toBe(['progress', 'development', 'context', 'advanced'])
        ->and($groups['progress'])->toContain('data-task-state')->toContain('data-outstanding')
        ->and($groups['development'])->toContain('data-task-repositories')->toContain('acme/shop')
        ->and($groups['context'])->toContain('data-task-ticket')->toContain('SHOP-12')->toContain('data-task-people')
        ->and($groups['advanced'])->toContain('data-task-spend-card');
});

test('a group with nothing this person may see leaves no heading behind', function () {
    // Spend is for managers and the people on the task, so a viewer looking at someone else's has nothing under Advanced.
    [$viewer, $project, $task] = detailsTask(OrganisationRole::Viewer, ['created_by' => User::factory()]);

    $groups = detailsGroups($this->actingAs($viewer)->get(route('projects.tasks.show', [$project, $task]))->assertOk()->assertDontSee('data-task-spend-card', false)->getContent());

    expect(array_keys($groups))->toBe(['progress', 'development', 'context']);
});
