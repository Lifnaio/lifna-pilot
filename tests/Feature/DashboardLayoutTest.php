<?php

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Services\Reports\DashboardLayout;

function layoutTeam(OrganisationRole $role = OrganisationRole::Owner): array
{
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role]);
    $project = Project::factory()->for($organisation)->create(['name' => 'Shop']);
    ProjectRepository::factory()->for($project)->create();

    return [$user, $organisation, $project];
}

function columnOrder(string $html, string $column): array
{
    preg_match('/data-dashboard-column="'.$column.'">(.*?)(?=data-dashboard-column=|data-dashboard-parked)/s', $html, $match);
    preg_match_all('/data-dashboard-card="([a-z-]+)"/', $match[1] ?? '', $cards);

    return $cards[1];
}

test('everyone starts with the standard layout', function () {
    [$owner] = layoutTeam();

    $html = $this->actingAs($owner)->get(route('dashboard'))->assertOk()->assertSee('Arrange')->getContent();

    expect(columnOrder($html, 'main'))->toBe(['needs-you', 'pick-up-next', 'in-progress'])
        ->and(columnOrder($html, 'side'))->toBe(['stats', 'spend-chart', 'recently-merged', 'projects']);
});

test('people can reorder, move between columns, hide and add cards', function () {
    [$owner, , $project] = layoutTeam();
    $project->tasks()->create([
        'project_repository_id' => $project->repositories()->first()->id, 'created_by' => $owner->id,
        'title' => 'Show stock levels', 'description' => 'x', 'status' => Task::STATUS_PR_OPEN, 'pull_request_number' => 58,
    ]);

    $this->actingAs($owner)->put(route('dashboard.layout'), [
        'main' => ['in-progress', 'projects', 'needs-you', 'open-pull-requests'],
        'side' => ['spend-chart', 'stats'],
        'hidden' => ['pick-up-next', 'recently-merged', 'spend-by-project'],
    ])->assertRedirect(route('dashboard'))->assertSessionHas('status', 'Your Dashboard layout is saved.');

    $html = $this->actingAs($owner)->get(route('dashboard'))->assertOk()
        ->assertSee('Show stock levels')
        ->assertDontSee('data-lazy-fragment', false)
        ->getContent();

    expect(columnOrder($html, 'main'))->toBe(['in-progress', 'projects', 'needs-you', 'open-pull-requests'])
        ->and(columnOrder($html, 'side'))->toBe(['spend-chart', 'stats']);
});

test('a layout belongs to one person', function () {
    [$owner, $organisation] = layoutTeam();
    $teammate = User::factory()->create();
    $organisation->members()->attach($teammate->id, ['role' => OrganisationRole::Developer]);

    $this->actingAs($owner)->put(route('dashboard.layout'), ['main' => ['projects'], 'hidden' => ['needs-you']]);

    $html = $this->actingAs($teammate)->get(route('dashboard'))->getContent();
    expect(columnOrder($html, 'main'))->toBe(['needs-you', 'pick-up-next', 'in-progress']);
});

test('the same layout follows a person into another team, minus cards that team does not offer them', function () {
    [$owner] = layoutTeam();
    $otherTeam = Organisation::factory()->create();
    $otherTeam->members()->attach($owner->id, ['role' => OrganisationRole::Viewer]);
    Project::factory()->for($otherTeam)->create();

    $this->actingAs($owner)->put(route('dashboard.layout'), ['main' => ['spend-chart', 'needs-you'], 'side' => ['projects']]);
    $owner->refresh();

    $layout = app(DashboardLayout::class)->for($owner, ['needs-you', 'projects', 'stats']);
    expect($layout['main'])->toBe(['needs-you'])->and($layout['side'])->toBe(['projects', 'stats']);

    // Saving where spend isn't offered keeps the spend card where they put it.
    app(DashboardLayout::class)->save($owner, ['main' => ['needs-you'], 'side' => ['projects', 'stats']]);
    $owner->refresh();
    expect(app(DashboardLayout::class)->for($owner, array_keys(DashboardLayout::CARDS))['main'])->toBe(['needs-you', 'spend-chart', 'pick-up-next', 'in-progress']);
});

test('cards added to Pilot later appear where everyone gets them', function () {
    [$owner] = layoutTeam();
    $owner->forceFill(['dashboard_layout' => [['card' => 'projects', 'column' => 'main', 'hidden' => false]]])->save();

    $layout = app(DashboardLayout::class)->for($owner, array_keys(DashboardLayout::CARDS));

    expect($layout['main'])->toBe(['projects', 'needs-you', 'pick-up-next', 'in-progress'])
        ->and($layout['hidden'])->toBe(['open-pull-requests', 'spend-by-project']);
});

test('unknown cards and columns are refused or ignored', function () {
    [$owner] = layoutTeam();

    $this->actingAs($owner)->put(route('dashboard.layout'), ['main' => ['<script>']])->assertSessionHasErrors('main.0');
    expect($owner->fresh()->dashboard_layout)->toBeNull();

    $owner->forceFill(['dashboard_layout' => [['card' => 'nope'], 'junk', ['card' => 'projects', 'column' => 'sideways']]])->save();
    expect(app(DashboardLayout::class)->for($owner->fresh(), ['projects'])['side'])->toBe(['projects']);
});

test('people can reset to the standard layout', function () {
    [$owner] = layoutTeam();
    $this->actingAs($owner)->put(route('dashboard.layout'), ['main' => ['projects']]);

    $this->actingAs($owner)->delete(route('dashboard.layout.reset'))->assertRedirect(route('dashboard'));

    expect($owner->fresh()->dashboard_layout)->toBeNull();
});

test('people who cannot see spend are not offered the spend cards', function () {
    [$owner, $organisation] = layoutTeam();
    $viewer = User::factory()->create();
    $organisation->members()->attach($viewer->id, ['role' => OrganisationRole::Viewer]);

    $this->actingAs($viewer)->get(route('dashboard'))
        ->assertDontSee('data-dashboard-card="spend-chart"', false)
        ->assertDontSee('data-dashboard-add="spend-by-project"', false);
});

test('spend by project shows the team\'s spend this month', function () {
    [$owner, , $project] = layoutTeam();
    $task = $project->tasks()->create([
        'project_repository_id' => $project->repositories()->first()->id, 'created_by' => $owner->id,
        'title' => 'Fix VAT', 'description' => 'x', 'status' => Task::STATUS_PLANNING,
    ]);
    $task->messages()->create(['role' => 'assistant', 'status' => 'complete', 'body' => 'x', 'model' => 'claude-opus-5-5', 'input_tokens' => 1_000_000, 'output_tokens' => 0]);
    $this->actingAs($owner)->put(route('dashboard.layout'), ['side' => ['spend-by-project']]);

    $this->actingAs($owner)->get(route('dashboard'))->assertSeeInOrder(['Spend by project', 'Shop', '$4.00']);
});
