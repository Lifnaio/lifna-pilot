<?php

use App\Enums\OrganisationRole;
use App\Models\AiCredential;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\User;

function dashboardTeam(OrganisationRole $role = OrganisationRole::Owner): array
{
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create(['monthly_ai_budget' => 50]);
    $organisation->members()->attach($user->id, ['role' => $role]);
    $project = Project::factory()->for($organisation)->create(['name' => 'Shop']);
    $repository = ProjectRepository::factory()->for($project)->create();

    return [$user, $organisation, $project, $repository];
}

function dashboardTask(Project $project, User $user, string $title, string $status, array $extra = []): Task
{
    return $project->tasks()->create([
        'project_repository_id' => $project->repositories()->first()->id,
        'created_by' => $user->id,
        'title' => $title,
        'description' => $title,
        'status' => $status,
        ...$extra,
    ]);
}

test('the dashboard shows what is waiting on me, work in progress, merges and spend', function () {
    [$owner, , $project] = dashboardTeam();
    $plan = dashboardTask($project, $owner, 'Add gift wrapping', Task::STATUS_PLAN_READY);
    $plan->plans()->create(['version' => 1, 'body' => 'Plan']);
    dashboardTask($project, $owner, 'Show stock levels', Task::STATUS_PR_OPEN, ['pull_request_number' => 58]);
    dashboardTask($project, $owner, 'Fix VAT rounding', Task::STATUS_MERGED, ['pull_request_number' => 55, 'merged_at' => now()]);
    dashboardTask($project, $owner, 'Old merge', Task::STATUS_MERGED, ['pull_request_number' => 12, 'merged_at' => now()->subMonths(2)]);
    $plan->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => 'x', 'model' => 'claude-opus-5-5', 'input_tokens' => 1_000_000, 'output_tokens' => 0]);

    $this->actingAs($owner)->get(route('dashboard'))
        ->assertOk()
        ->assertSeeInOrder(['Needs you', 'Add gift wrapping', 'Plan to review'])
        ->assertSee('data-stat="active">2<', false)
        ->assertSee('data-stat="pull-requests">1<', false)
        ->assertSee('data-stat="merged">1<', false)
        ->assertSee('data-stat="spend">$4.00<', false)
        ->assertSee('of $50.00 budget')
        ->assertSee('data-chart="bar"', false)
        ->assertSeeInOrder(['AI spend', now()->format('F').' so far', '$4.00', 'Monthly budget'])
        ->assertSeeInOrder(['Recently merged', 'Fix VAT rounding'])
        ->assertDontSee('Old merge');
});

test('people who cannot approve or see spend get a quieter dashboard', function () {
    [$owner, $organisation, $project] = dashboardTeam();
    $viewer = User::factory()->create();
    $organisation->members()->attach($viewer->id, ['role' => OrganisationRole::Viewer]);
    $plan = dashboardTask($project, $owner, 'Add gift wrapping', Task::STATUS_PLAN_READY);
    $plan->plans()->create(['version' => 1, 'body' => 'Plan']);

    $this->actingAs($viewer)->get(route('dashboard'))
        ->assertOk()
        ->assertSee('Nothing needs you right now.')
        ->assertDontSee('AI spend this month')
        ->assertDontSee('Finish setting up Pilot');
});

test('the dashboard never shows another team\'s tasks', function () {
    [$owner] = dashboardTeam();
    [$otherOwner, , $otherProject] = dashboardTeam();
    $plan = dashboardTask($otherProject, $otherOwner, 'Secret project plan', Task::STATUS_PLAN_READY);
    $plan->plans()->create(['version' => 1, 'body' => 'Plan']);

    $this->actingAs($owner)->get(route('dashboard'))->assertOk()->assertDontSee('Secret project plan');
});

test('managers see a setup checklist until the essentials are done', function () {
    [$owner, $organisation, $project] = dashboardTeam();

    $this->actingAs($owner)->get(route('dashboard'))->assertSee('Finish setting up Pilot')->assertSee('Add an AI provider key');

    $organisation->aiCredentials()->create(['provider' => AiCredential::ANTHROPIC, 'api_key' => 'sk-ant-x', 'key_hint' => 'x']);
    $organisation->githubInstallations()->create(['installation_id' => 1, 'account_login' => 'acme', 'account_type' => 'Organization']);

    $this->actingAs($owner)->get(route('dashboard'))->assertDontSee('Finish setting up Pilot');
});
