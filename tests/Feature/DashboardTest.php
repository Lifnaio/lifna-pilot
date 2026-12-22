<?php

use App\Enums\OrganisationRole;
use App\Models\AiCredential;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\User;
use App\Models\Workflow;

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
        ->assertSeeInOrder(['Needs your attention', 'Add gift wrapping', 'Plan to review', 'Waiting on someone else', 'Show stock levels', 'Recent activity and usage', 'Merged #55', 'Fix VAT rounding'])
        ->assertSee('data-stat="active">2<', false)
        ->assertSee('data-stat="pull-requests">1<', false)
        ->assertSee('data-stat="merged">1<', false)
        ->assertSee('data-stat="spend">$4.00<', false)
        ->assertSee('of $50.00 budget')
        ->assertDontSee('Arrange')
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

    // Choosing a workflow and starting the first task are steps too, so the list stays until then.
    $this->actingAs($owner)->get(route('dashboard'))->assertSee('Finish setting up Pilot')->assertSee('3 of 5');

    $organisation->forceFill(['workflow_chosen_at' => now()])->save();
    dashboardTask($project, $owner, 'First task', Task::STATUS_PLANNING);

    $this->actingAs($owner)->get(route('dashboard'))->assertDontSee('Finish setting up Pilot');
});

test('the first run resumes at the first unfinished step, keeps optional steps apart, and keeping the default workflow is recorded', function () {
    [$owner, $organisation] = dashboardTeam();
    $organisation->githubInstallations()->create(['installation_id' => 1, 'account_login' => 'acme', 'account_type' => 'Organization']);

    $page = $this->actingAs($owner)->get(route('dashboard'))->assertOk()
        ->assertSee('Welcome to Pilot')->assertSee('2 of 5')->assertSee('Optional, whenever you like')->assertSee('Invite your team')
        ->getContent();
    // Git and repository are done; the AI key is the current step, and nothing past it is.
    expect($page)->toMatch('/data-setup-step="current" data-setup-key="ai"/')
        ->and(substr_count($page, 'data-setup-step="current"'))->toBe(1);

    $organisation->aiCredentials()->create(['provider' => AiCredential::ANTHROPIC, 'api_key' => 'sk-ant-x', 'key_hint' => 'x']);
    $this->actingAs($owner)->get(route('dashboard'))->assertSee('Keep '.Workflow::DEFAULT_NAME);

    $this->actingAs($owner)->post(route('onboarding.workflow'))->assertRedirect(route('dashboard'));
    expect($organisation->fresh()->workflow_chosen_at)->not->toBeNull()
        ->and(AuditEvent::where('action', 'workflow.default_kept')->where('organisation_id', $organisation->id)->exists())->toBeTrue();

    expect($this->actingAs($owner)->get(route('dashboard'))->assertSee('4 of 5')->getContent())
        ->toMatch('/data-setup-step="current" data-setup-key="task"/');
});

test('a personal workspace has nothing to invite people to', function () {
    [$owner, $organisation] = dashboardTeam();
    $organisation->forceFill(['personal' => true])->save();

    $this->actingAs($owner)->get(route('dashboard'))->assertSee('Connect Jira')->assertDontSee('Invite your team');
});

test('only people who manage workflows can keep the default for the team', function () {
    [$developer] = dashboardTeam(OrganisationRole::Developer);

    $this->actingAs($developer)->post(route('onboarding.workflow'))->assertForbidden();
});

test('members who cannot set Pilot up are told whether it is ready instead of seeing steps', function () {
    [$owner, $organisation] = dashboardTeam();
    $developer = User::factory()->create();
    $organisation->members()->attach($developer->id, ['role' => OrganisationRole::Developer]);

    $this->actingAs($developer)->get(route('dashboard'))->assertOk()
        ->assertSee('Welcome to Pilot')->assertSee('is still being set up')->assertDontSee('Finish setting up Pilot')->assertDontSee('Add an AI provider key');

    $organisation->aiCredentials()->create(['provider' => AiCredential::ANTHROPIC, 'api_key' => 'sk-ant-x', 'key_hint' => 'x']);
    $this->actingAs($developer)->get(route('dashboard'))->assertSee('Pilot is ready for')->assertSee('data-member-first-run="ready"', false);
});

test('the first run offers GitHub and GitLab by name, and a step waiting on another offers no action', function () {
    $user = User::factory()->create(['name' => 'Alex Kim']);
    $organisation = Organisation::factory()->create(['name' => 'Alex Kim', 'personal' => true]);
    $organisation->members()->attach($user->id, ['role' => OrganisationRole::Owner]);
    config()->set('services.github.app_id', '123');
    config()->set('services.github.private_key', base64_encode('key'));

    $page = $this->actingAs($user)->get(route('dashboard'))->assertOk()
        ->assertSee('Welcome to Pilot, Alex')
        // The workspace isn't named after the person a second time under the greeting.
        ->assertSee('Your personal workspace')
        ->assertSee(route('repositories.add').'#gitlab', false)
        ->assertSee('Connect GitLab')
        ->getContent();

    expect($page)->toMatch('/data-setup-step="current" data-setup-key="git"[\s\S]*data-setup-next/')
        // Adding a repository needs a Git provider, and the first task needs a repository and a key: no buttons yet.
        ->and($page)->toMatch('/data-setup-key="repository"[\s\S]*?data-setup-waiting>After “Connect GitHub or GitLab”/')
        ->and($page)->toMatch('/data-setup-key="task"[\s\S]*?data-setup-waiting>After “Add a repository”/');
});
