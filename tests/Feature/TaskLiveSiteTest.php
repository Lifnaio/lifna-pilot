<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\SiteFinding;
use App\Models\Task;
use App\Models\User;
use App\Models\Workflow;
use App\Services\Tasks\TaskLiveSite;
use App\Services\Workflows\WorkflowService;
use App\Services\Workflows\WorkflowSettings;

function liveSiteTeam(OrganisationRole $role = OrganisationRole::Developer): array
{
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role]);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop', 'hosting_site_name' => 'Shop live']);

    return [$user, $organisation, $project, $repository];
}

function liveSiteTask(Project $project, ProjectRepository $repository): Task
{
    return Task::factory()->for($project)->create(['project_repository_id' => $repository->id]);
}

test('a new team\'s tasks start with the live site off, and the sidebar says it\'s off by default', function () {
    [$user, $organisation, $project, $repository] = liveSiteTeam();
    app(WorkflowService::class)->defaultFor($organisation);
    $repository->update(['watch_site' => true]);
    $task = liveSiteTask($project, $repository);

    expect(app(TaskLiveSite::class)->isOn($task))->toBeFalse();

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()
        ->assertSee('data-live-site="off"', false)
        ->assertSee('Live site monitoring')
        ->assertSee('Off for this task')
        ->assertSee('Turned on, the agent can read what site watching has seen for Shop live.')
        ->assertSee('Off by default.')
        ->assertSee('Turn on live site monitoring');
});

test('anyone working on a task turns the live site on and off, and each change is audited', function () {
    [$user, $organisation, $project, $repository] = liveSiteTeam();
    $repository->update(['log_provider' => 'logzio', 'log_scope' => 'env:production']);
    $task = liveSiteTask($project, $repository);
    changeWorkflow($repository, $user, ['plan' => ['live_site' => false]]);

    $this->actingAs($user)->put(route('projects.tasks.live-site', [$project, $task]), ['live_site' => '1'])
        ->assertSessionHas('status', 'Turned on live server logs for this task.');

    expect($task->fresh()->live_site)->toBeTrue()
        ->and(app(TaskLiveSite::class)->isOn($task->fresh()))->toBeTrue();

    $this->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('Live server logs (Logz.io)')
        ->assertSee('On for this task')
        ->assertSee('Turn off live server logs')
        ->assertSee('The agent can search its error logs for Shop live.')
        ->assertDontSee('Off by default.');

    // Saying the same again changes nothing worth recording.
    $this->put(route('projects.tasks.live-site', [$project, $task]), ['live_site' => '1']);
    $this->put(route('projects.tasks.live-site', [$project, $task]), ['live_site' => '0']);

    expect($task->fresh()->live_site)->toBeFalse()
        ->and(AuditEvent::where('organisation_id', $organisation->id)->where('action', 'like', 'task.live_site%')->orderBy('id')->pluck('action')->all())
        ->toBe(['task.live_site_on', 'task.live_site_off']);
});

test('the switch is named after what the repository has set up', function () {
    [, , $project, $repository] = liveSiteTeam();
    $task = liveSiteTask($project, $repository);
    $liveSite = app(TaskLiveSite::class);

    $repository->update(['log_provider' => 'logzio', 'log_scope' => 'env:production']);
    expect($liveSite->label($task->fresh()))->toBe('Live server logs (Logz.io)')
        ->and($liveSite->shortLabel($task->fresh()))->toBe('live server logs');

    $repository->update(['watch_site' => true]);
    expect($liveSite->label($task->fresh()))->toBe('Live server logs and monitoring');

    $repository->update(['log_provider' => null]);
    expect($liveSite->label($task->fresh()))->toBe('Live site monitoring');
});

test('a person\'s choice on the task wins over the workflow', function () {
    [$user, , $project, $repository] = liveSiteTeam();
    $repository->update(['watch_site' => true]);
    $task = liveSiteTask($project, $repository);
    changeWorkflow($repository, $user, ['plan' => ['live_site' => true]]);
    $task->update(['live_site' => false]);

    expect(app(TaskLiveSite::class)->isOn($task))->toBeFalse();
});

test('viewers, and reviewers not added to the task, can\'t change the live site', function (OrganisationRole $role) {
    [$user, $organisation, $project, $repository] = liveSiteTeam($role);
    app(WorkflowService::class)->defaultFor($organisation);
    $repository->update(['watch_site' => true]);
    $task = liveSiteTask($project, $repository);

    $this->actingAs($user)->put(route('projects.tasks.live-site', [$project, $task]), ['live_site' => '1'])->assertForbidden();
    $this->get(route('projects.tasks.show', [$project, $task]))->assertSee('Off for this task')->assertDontSee('Turn on');

    expect($task->fresh()->live_site)->toBeNull();
})->with([OrganisationRole::Viewer, OrganisationRole::Reviewer]);

test('another team can\'t change a task\'s live site', function () {
    [, , $project, $repository] = liveSiteTeam();
    $task = liveSiteTask($project, $repository);
    [$outsider, , $theirProject] = liveSiteTeam(OrganisationRole::Owner);

    $this->actingAs($outsider)->put(route('projects.tasks.live-site', [$project, $task]), ['live_site' => '1'])->assertNotFound();
    $this->actingAs($outsider)->put(route('projects.tasks.live-site', [$theirProject, $task]), ['live_site' => '1'])->assertNotFound();

    expect($task->fresh()->live_site)->toBeNull()
        ->and(AuditEvent::where('action', 'like', 'task.live_site%')->exists())->toBeFalse();
});

test('there is no live site card when the repository has neither log search nor site watching', function () {
    [$user, , $project, $repository] = liveSiteTeam();
    // Filters kept from when log search was on don't count while it's off.
    $repository->update(['log_scope' => 'env:production', 'log_errors' => 'level:error']);
    $task = liveSiteTask($project, $repository);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()
        ->assertDontSee('data-live-site', false);
});

test('owners and admins choose in the workflow whether new tasks start with the live site on', function () {
    [$user, $organisation, $project, $repository] = liveSiteTeam(OrganisationRole::Admin);
    $workflow = app(WorkflowService::class)->defaultFor($organisation);

    $this->actingAs($user)->get(route('settings.workflows'))->assertSee('Turn on live server logs and monitoring for every new task');
    $this->put(route('settings.workflows.update', $workflow), [
        'name' => 'Standard', 'live_site' => '1', 'answer_reviews' => '1', 'fix_failed_checks' => '1', 'resolve_conflicts' => '1', 'uat' => '1', 'uat_before_merge' => '1',
    ])->assertRedirect();

    expect($workflow->latestVersion()->first()->settings()->liveSite)->toBeTrue()
        ->and(AuditEvent::where('action', 'workflow.changed')->sole()->metadata['changed'])->toBe(['plan.live_site']);

    $repository->update(['watch_site' => true]);
    expect(app(TaskLiveSite::class)->isOn(liveSiteTask($project, $repository)))->toBeTrue();
});

test('live server logs are off by default, even for workflows saved before the option and teams that already set them up', function () {
    expect(WorkflowSettings::fromArray(['code_review' => ['answer_reviews' => true]])->liveSite)->toBeFalse()
        ->and((new WorkflowSettings)->liveSite)->toBeFalse();

    [, $organisation, , $repository] = liveSiteTeam();
    $repository->update(['log_provider' => 'logzio', 'log_scope' => 'env:production', 'watch_site' => true]);

    expect(app(WorkflowService::class)->defaultFor($organisation)->latestVersion()->first()->settings()->liveSite)->toBeFalse();
});

test('default workflows Pilot switched on by itself are turned off, while ones a person chose keep their choice', function () {
    [$user, $organisation, $project, $repository] = liveSiteTeam(OrganisationRole::Admin);
    $automatic = app(WorkflowService::class)->defaultFor($organisation)->latestVersion()->first();
    $automatic->update(['settings' => ['plan' => ['live_site' => true]]]);
    $chosen = app(WorkflowService::class)->create($organisation, $user, 'Support')->latestVersion()->first();
    $chosen->update(['settings' => ['plan' => ['live_site' => true]], 'created_by' => $user->id]);

    (require database_path('migrations/2026_12_16_000200_turn_off_automatic_live_site_defaults.php'))->up();

    expect($automatic->fresh()->settings()->liveSite)->toBeFalse()
        ->and($chosen->fresh()->settings()->liveSite)->toBeTrue();
});

test('a task started from a site finding starts with live site monitoring off too', function () {
    [$user, , $project, $repository] = liveSiteTeam(OrganisationRole::Admin);
    $repository->update(['watch_site' => true]);
    $finding = SiteFinding::factory()->create(['project_repository_id' => $repository->id, 'environment' => 'main']);

    $this->actingAs($user)->post(route('projects.findings.task', [$project, $finding]))->assertRedirect();

    expect(Task::sole()->live_site)->toBeNull()
        ->and(app(TaskLiveSite::class)->isOn(Task::sole()))->toBeFalse()
        ->and(Workflow::count())->toBe(1);
});
