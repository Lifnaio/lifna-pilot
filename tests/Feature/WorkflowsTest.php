<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Models\Workflow;
use App\Services\Tasks\TaskService;
use App\Services\Workflows\WorkflowService;
use Illuminate\Support\Facades\Bus;

function workflowTeam(OrganisationRole $role = OrganisationRole::Admin): array
{
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role]);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);

    return [$user, $organisation, $project, $repository];
}

function workflowForm(array $overrides = []): array
{
    return [
        'name' => 'Standard',
        'answer_reviews' => '1',
        'fix_failed_checks' => '1',
        'resolve_conflicts' => '1',
        'uat' => '1',
        'uat_before_merge' => '1',
        ...$overrides,
    ];
}

test('every team starts with a default workflow: three automatic check fixes and suggested ticket updates', function () {
    [$user, $organisation] = workflowTeam(OrganisationRole::Developer);

    $this->actingAs($user)->get(route('settings.workflows'))
        ->assertOk()
        ->assertSee('Standard')
        ->assertSee('Team default')
        ->assertSee('Used by acme/shop.')
        ->assertSee('Owners and admins can change workflows.')
        ->assertDontSee('Add workflow');

    $workflow = $organisation->workflows()->sole();
    expect($workflow->is_default)->toBeTrue()
        ->and($workflow->latestVersion->version)->toBe(1)
        ->and($workflow->latestVersion->settings()->toArray())->toBe([
            'plan' => ['live_site' => false, 'approvals' => 1],
            'build' => ['enabled' => true],
            'code_review' => ['answer_reviews' => true, 'fix_failed_checks' => true, 'resolve_conflicts' => true, 'check_fix_limit' => 3],
            'uat' => ['enabled' => true, 'before_merge' => true],
            'tickets' => ['updates' => 'suggest'],
            'security' => ['tickets' => 'suggest', 'scan' => 'off', 'ticket_project' => '', 'ticket_type' => 'Task', 'ticket_labels' => 'security', 'ticket_priority' => '', 'ticket_assignee' => ''],
        ]);

    // Visiting again never makes a second default.
    $this->get(route('settings.workflows'))->assertOk();
    expect($organisation->workflows()->count())->toBe(1);
});

test('owners and admins change a workflow by saving a new version, and the change is audited', function () {
    [$user, $organisation] = workflowTeam();
    $workflow = app(WorkflowService::class)->defaultFor($organisation);

    $this->actingAs($user)->put(route('settings.workflows.update', $workflow), workflowForm(['fix_failed_checks' => '0', 'uat_before_merge' => '0']))
        ->assertRedirect();

    $workflow->refresh();
    expect($workflow->versions()->count())->toBe(2)
        ->and($workflow->latestVersion->settings()->fixFailedChecks)->toBeFalse()
        ->and($workflow->latestVersion->settings()->uatBeforeMerge)->toBeFalse()
        ->and($workflow->latestVersion->created_by)->toBe($user->id)
        ->and(AuditEvent::where('action', 'workflow.changed')->sole()->metadata)
        ->toMatchArray(['version' => 2, 'changed' => ['code_review.fix_failed_checks', 'uat.before_merge']]);

    // Saving with nothing changed adds no version and no audit event.
    $this->put(route('settings.workflows.update', $workflow), workflowForm(['fix_failed_checks' => '0', 'uat_before_merge' => '0']));
    expect($workflow->versions()->count())->toBe(2)
        ->and(AuditEvent::where('action', 'workflow.changed')->count())->toBe(1);

    // A rename alone keeps the version.
    $this->put(route('settings.workflows.update', $workflow), workflowForm(['name' => 'Agency', 'fix_failed_checks' => '0', 'uat_before_merge' => '0']));
    expect($workflow->fresh()->name)->toBe('Agency')->and($workflow->versions()->count())->toBe(2);
});

test('developers, reviewers and viewers can see workflows but not change them', function (OrganisationRole $role) {
    [$user, $organisation] = workflowTeam($role);
    $workflow = app(WorkflowService::class)->defaultFor($organisation);

    $this->actingAs($user)->put(route('settings.workflows.update', $workflow), workflowForm(['uat' => '0']))->assertForbidden();
    $this->post(route('settings.workflows.store'), ['name' => 'Mine'])->assertForbidden();

    expect($workflow->versions()->count())->toBe(1)->and($organisation->workflows()->count())->toBe(1);
})->with([OrganisationRole::Developer, OrganisationRole::Reviewer, OrganisationRole::Viewer]);

test('a new workflow starts as a copy of the default, and names are unique within a team', function () {
    [$user, $organisation, , $repository] = workflowTeam();
    changeWorkflow($repository, $user, ['uat' => ['enabled' => false]]);

    $this->actingAs($user)->post(route('settings.workflows.store'), ['name' => 'Client sites'])->assertRedirect();

    $workflow = $organisation->workflows()->where('name', 'Client sites')->sole();
    expect($workflow->is_default)->toBeFalse()
        ->and($workflow->latestVersion->settings()->uat)->toBeFalse()
        ->and(AuditEvent::where('action', 'workflow.created')->where('subject_id', $workflow->id)->exists())->toBeTrue();

    $this->post(route('settings.workflows.store'), ['name' => 'Client sites'])->assertSessionHasErrorsIn('newWorkflow', 'name');
});

test('a repository can follow another of its team\'s workflows, and new tasks keep the version they started with', function () {
    Bus::fake();
    [$user, $organisation, $project, $repository] = workflowTeam();
    $service = app(WorkflowService::class);
    $clients = $service->create($organisation, $user, 'Client sites');

    $this->actingAs($user)->put(route('projects.repositories.settings.update', [$project, $repository]), [
        'open_as_draft' => '1', 'workflow_id' => $clients->id,
    ])->assertRedirect();

    expect($repository->fresh()->workflow_id)->toBe($clients->id);

    $task = app(TaskService::class)->create($project, $user, 'Docs', 'Add a README', $repository->fresh());
    expect($task->workflow_version_id)->toBe($clients->latestVersion->id);

    // Turning UAT off later doesn't change the task already under way.
    changeWorkflow($repository->fresh(), $user, ['uat' => ['enabled' => false]]);
    expect($service->settingsFor($task->fresh())->uat)->toBeTrue();

    $this->get(route('settings.workflows'))->assertSee('Used by acme/shop.');

    // Back to the team default.
    $this->put(route('projects.repositories.settings.update', [$project, $repository]), ['open_as_draft' => '1', 'workflow_id' => ''])->assertRedirect();
    expect($repository->fresh()->workflow_id)->toBeNull();
});

test('the progress steps follow the workflow\'s UAT setting', function () {
    [$user, , $project, $repository] = workflowTeam(OrganisationRole::Owner);
    $task = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'created_by' => $user->id]);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSeeInOrder(['Pull request', 'Testing', 'Before merging, on the preview', 'Merged']);

    changeWorkflow($repository, $user, ['uat' => ['before_merge' => false]]);
    $this->get(route('projects.tasks.show', [$project, $task]))->assertSeeInOrder(['Pull request', 'Merged', 'Testing', 'After merging']);

    changeWorkflow($repository, $user, ['uat' => ['enabled' => false]]);
    $this->get(route('projects.tasks.show', [$project, $task]))->assertSee('Merged')->assertDontSee('Before merging, on the preview')->assertDontSee('After merging');
});

test('a workflow can be made the default, and is only removed once nothing follows it', function () {
    Bus::fake();
    [$user, $organisation, $project, $repository] = workflowTeam();
    $service = app(WorkflowService::class);
    $standard = $service->defaultFor($organisation);
    $clients = $service->create($organisation, $user, 'Client sites');
    $repository->update(['workflow_id' => $clients->id]);

    $this->actingAs($user)->delete(route('settings.workflows.destroy', $standard))->assertSessionHas('error', 'Choose another default workflow before removing this one.');
    $this->delete(route('settings.workflows.destroy', $clients))->assertSessionHas('error', 'Move its repositories to another workflow first.');

    $repository->update(['workflow_id' => null]);
    $task = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'created_by' => $user->id, 'workflow_version_id' => $clients->latestVersion->id]);
    $this->delete(route('settings.workflows.destroy', $clients))->assertSessionHas('error');

    $task->update(['status' => Task::STATUS_MERGED]);
    $this->delete(route('settings.workflows.destroy', $clients))->assertSessionHas('status', 'Client sites removed.');
    expect(Workflow::find($clients->id))->toBeNull()
        ->and(AuditEvent::where('action', 'workflow.deleted')->exists())->toBeTrue();

    $other = $service->create($organisation, $user, 'Internal');
    $this->post(route('settings.workflows.default', $other))->assertRedirect();
    expect($other->fresh()->is_default)->toBeTrue()
        ->and($standard->fresh()->is_default)->toBeFalse()
        ->and($service->currentVersionFor($repository->fresh())->workflow_id)->toBe($other->id)
        ->and(AuditEvent::where('action', 'workflow.default_changed')->sole()->metadata)->toMatchArray(['from' => 'Standard', 'to' => 'Internal']);
});

test('another team\'s workflows can\'t be seen, changed, chosen or followed', function () {
    [$user, $organisation, $project, $repository] = workflowTeam();
    [$otherUser, $otherOrganisation, , $otherRepository] = workflowTeam();
    $service = app(WorkflowService::class);
    $theirs = $service->create($otherOrganisation, $otherUser, 'Their secret workflow');

    $this->actingAs($user)->get(route('settings.workflows'))->assertDontSee('Their secret workflow');
    $this->put(route('settings.workflows.update', $theirs), workflowForm(['name' => 'Hijacked', 'uat' => '0']))->assertNotFound();
    $this->post(route('settings.workflows.default', $theirs))->assertNotFound();
    $this->delete(route('settings.workflows.destroy', $theirs))->assertNotFound();

    $this->put(route('projects.repositories.settings.update', [$project, $repository]), ['open_as_draft' => '1', 'workflow_id' => $theirs->id])
        ->assertSessionHasErrors('workflow_id');

    // Even if a row pointed at it, a repository follows its own team's default instead.
    $repository->update(['workflow_id' => $theirs->id]);
    expect($service->workflowFor($repository->fresh())->organisation_id)->toBe($organisation->id)
        ->and($theirs->fresh()->name)->toBe('Their secret workflow')
        ->and($theirs->versions()->count())->toBe(1);
});

test('a ticket planned ahead overnight follows the workflow as it is when someone picks it up', function () {
    [$user, $organisation, $project, $repository] = workflowTeam();
    $service = app(WorkflowService::class);
    $before = $service->currentVersionFor($repository);
    $task = Task::factory()->for($project)->create([
        'project_repository_id' => $repository->id, 'created_by' => $user->id,
        'planned_ahead_at' => now(), 'workflow_version_id' => $before->id,
    ]);

    changeWorkflow($repository, $user, ['uat' => ['enabled' => false]]);
    expect(app(TaskService::class)->pickUp($task, $user))->toBeTrue();

    expect($task->fresh()->workflow_version_id)->not->toBe($before->id)
        ->and($service->settingsFor($task->fresh())->uat)->toBeFalse();
});

test('the workflows page leads with New workflow, summarises each workflow in a line and opens its steps on demand', function () {
    [$user, $organisation] = workflowTeam();
    app(WorkflowService::class)->createFromTemplate($organisation, $user, 'Look into it', 'investigation');

    $page = $this->actingAs($user)->get(route('settings.workflows'))->assertOk();
    $page->assertSee('data-new-workflow', false)
        ->assertSee('data-lifna-open="new-workflow"', false)
        ->assertSee('<dialog id="new-workflow"', false)
        ->assertDontSee('data-open-on-load', false)
        ->assertSeeInOrder(['Standard', 'One plan approval · Testing before merge · Up to 3 automatic check fixes'])
        ->assertSee('Investigation only, no code · One plan approval')
        ->assertSee('<details class="group/steps', false);

    // A refused name reopens the dialog so the error is beside the field.
    $this->from(route('settings.workflows'))->followingRedirects()->post(route('settings.workflows.store'), ['template' => 'standard', 'name' => ''])
        ->assertSee('data-open-on-load', false);
});

test('people who can\'t change workflows get no New workflow action', function () {
    [$user] = workflowTeam(OrganisationRole::Developer);

    $this->actingAs($user)->get(route('settings.workflows'))->assertOk()
        ->assertDontSee('data-new-workflow', false)
        ->assertDontSee('<dialog id="new-workflow"', false);
});
