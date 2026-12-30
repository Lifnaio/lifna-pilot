<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Services\Repositories\BranchNamer;

function settingsTeam(OrganisationRole $role = OrganisationRole::Admin): array
{
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role]);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop', 'default_branch' => 'main']);

    return [$user, $project, $repository];
}

test('admins save branch and pull request settings, and it is audited', function () {
    [$user, $project, $repository] = settingsTeam();

    $this->actingAs($user)->get(route('projects.repositories.settings', [$project, $repository]))->assertOk()->assertSee('Branch name pattern');

    $this->put(route('projects.repositories.settings.update', [$project, $repository]), [
        'branch_pattern' => 'feature/{issue}-{slug}',
        'base_branch' => 'develop',
        'open_as_draft' => '0',
        'pr_title_format' => '[Pilot] {title}',
        'close_issue_on_merge' => '1',
    ])->assertRedirect(route('projects.repositories.settings', [$project, $repository]));

    $repository->refresh();
    expect($repository->branch_pattern)->toBe('feature/{issue}-{slug}')
        ->and($repository->pullRequestBase())->toBe('develop')
        ->and($repository->open_as_draft)->toBeFalse()
        ->and($repository->pr_title_format)->toBe('[Pilot] {title}')
        ->and(AuditEvent::where('action', 'repository.settings_updated')->value('metadata')['changed'])
        ->toEqualCanonicalizing(['branch_pattern', 'base_branch', 'open_as_draft', 'pr_title_format']);
});

test('bad patterns and branch names are refused with a clear message', function (array $input, string $field) {
    [$user, $project, $repository] = settingsTeam();

    $this->actingAs($user)->put(route('projects.repositories.settings.update', [$project, $repository]), [...['open_as_draft' => '1'], ...$input])
        ->assertSessionHasErrors($field);
})->with([
    'unknown placeholder' => [['branch_pattern' => 'feature/{ticket}'], 'branch_pattern'],
    'space in pattern' => [['branch_pattern' => 'my branch/{slug}'], 'branch_pattern'],
    'double dot' => [['branch_pattern' => 'a..b/{task}'], 'branch_pattern'],
    'bad base branch' => [['base_branch' => 'main~1'], 'base_branch'],
    'title without title' => [['pr_title_format' => '{jira}'], 'pr_title_format'],
]);

test('only owners and admins can change repository settings', function (OrganisationRole $role) {
    [$user, $project, $repository] = settingsTeam($role);

    $this->actingAs($user)->get(route('projects.repositories.settings', [$project, $repository]))->assertForbidden();
    $this->put(route('projects.repositories.settings.update', [$project, $repository]), ['open_as_draft' => '0'])->assertForbidden();
})->with([OrganisationRole::Developer, OrganisationRole::Reviewer, OrganisationRole::Viewer]);

test('repository settings cannot be reached across teams or projects', function () {
    [$user, $project] = settingsTeam();
    [, $otherProject, $otherRepository] = settingsTeam();

    $this->actingAs($user)->get(route('projects.repositories.settings', [$otherProject, $otherRepository]))->assertNotFound();
    $this->get(route('projects.repositories.settings', [$project, $otherRepository]))->assertNotFound();
});

test('branch names follow the pattern and drop empty placeholders', function () {
    [, $project, $repository] = settingsTeam();
    $namer = app(BranchNamer::class);
    $task = Task::factory()->for($project)->create(['title' => 'Fix the empty basket!']);
    $issueTask = Task::factory()->for($project)->create(['title' => 'Gift wrap', 'source' => Task::SOURCE_GITHUB_ISSUE, 'external_id' => 'acme/shop#12', 'external_url' => 'https://github.com/acme/shop/issues/12']);

    expect($namer->branch($repository, $task))->toBe("pilot/task-{$task->id}-fix-the-empty-basket");

    $repository->branch_pattern = 'feature/{jira}-{slug}';
    expect($namer->branch($repository, $task))->toBe('feature/fix-the-empty-basket');

    $repository->branch_pattern = 'fix/{issue}-{slug}';
    expect($namer->branch($repository, $issueTask))->toBe('fix/12-gift-wrap');

    $repository->pr_title_format = '{issue} {title}';
    expect($namer->title($repository, $issueTask, 'Add gift wrap'))->toBe('#12 Add gift wrap')
        ->and($namer->title($repository, $task, 'Fix basket'))->toBe('Fix basket');
});

test('a pattern with only a ticket in it still names a branch for a task without one', function (string $pattern, string $expected) {
    [, $project, $repository] = settingsTeam();
    $repository->branch_pattern = $pattern;
    $task = Task::factory()->for($project)->create(['title' => 'Fix the empty basket!']);

    expect(app(BranchNamer::class)->branch($repository, $task))->toBe(str_replace('ID', (string) $task->id, $expected));

    $task->update(['source' => Task::SOURCE_JIRA, 'external_id' => 'SHOP-12', 'external_url' => 'https://acme.atlassian.net/browse/SHOP-12']);
    expect(app(BranchNamer::class)->branch($repository, $task))->toBe(str_replace(['task-ID-fix-the-empty-basket'], 'SHOP-12', $expected));
})->with([
    'after a folder' => ['feature/{jira}', 'feature/task-ID-fix-the-empty-basket'],
    'on its own' => ['{jira}', 'task-ID-fix-the-empty-basket'],
    'before more words' => ['feature/{jira}-pilot', 'feature/task-ID-fix-the-empty-basket-pilot'],
    'with an issue number too' => ['feature/{jira}-{issue}', 'feature/task-ID-fix-the-empty-basket'],
]);
