<?php

use App\Enums\OrganisationRole;
use App\Jobs\ImplementApprovedPlan;
use App\Models\AiCredential;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\User;
use App\Services\Tasks\ConflictResolver;
use App\Services\Tasks\PlanImplementer;
use App\Services\Tasks\TaskService;
use App\Services\Workflows\WorkflowService;
use App\Services\Workflows\WorkflowSettings;
use App\Services\Workflows\WorkflowSteps;
use App\Services\Workflows\WorkflowTemplates;
use Illuminate\Support\Facades\Bus;

function builderTeam(OrganisationRole $role = OrganisationRole::Admin): array
{
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role]);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);

    return [$user, $organisation, $project, $repository];
}

function builderForm(array $overrides = []): array
{
    return [
        'name' => 'Standard', 'live_site' => '0', 'answer_reviews' => '1', 'fix_failed_checks' => '1', 'resolve_conflicts' => '1',
        'uat' => '1', 'uat_before_merge' => '1', 'check_fix_limit' => '3', 'ticket_updates' => 'suggest', 'plan_approvals' => '1',
        'build' => '1', 'security_tickets' => 'suggest', 'security_scan' => 'off',
        ...$overrides,
    ];
}

function builderTask(Project $project, ProjectRepository $repository, User $user): Task
{
    $task = Task::factory()->for($project)->create([
        'project_repository_id' => $repository->id, 'created_by' => $user->id, 'status' => Task::STATUS_PLAN_READY,
        'workflow_version_id' => app(WorkflowService::class)->currentVersionFor($repository)->id,
    ]);
    $reply = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => 'Here is the plan.']);
    $task->plans()->create(['task_message_id' => $reply->id, 'version' => 1, 'body' => 'Change the VAT rate in the basket.']);

    return $task;
}

test('the library offers every template, and a workflow made from one starts with that template\'s steps', function () {
    [$user, $organisation] = builderTeam();

    $page = $this->actingAs($user)->get(route('settings.workflows'))->assertOk();
    foreach (WorkflowTemplates::all() as $template) {
        $page->assertSee($template['name']);
    }

    $this->post(route('settings.workflows.store'), ['name' => 'Research', 'template' => 'investigation'])->assertRedirect();
    $workflow = $organisation->workflows()->where('name', 'Research')->sole();
    $settings = $workflow->latestVersion->settings();

    expect($workflow->template)->toBe('investigation')
        ->and($settings->build)->toBeFalse()
        ->and($settings->uat)->toBeFalse()
        ->and($settings->problems())->toBe([]);

    $this->post(route('settings.workflows.store'), ['name' => 'Odd', 'template' => 'not-a-template'])->assertSessionHasErrorsIn('newWorkflow', 'template');
});

test('every template is valid and can be published as it stands', function () {
    foreach (WorkflowTemplates::all() as $key => $template) {
        expect($template['settings']->problems())->toBe([], "template {$key}");
    }
});

test('the wizard asks its questions in order and shows the steps in the four states, and merging always stays with people', function () {
    [$user, $organisation] = builderTeam();
    $workflow = app(WorkflowService::class)->defaultFor($organisation);

    $this->actingAs($user)->get(route('settings.workflows.show', $workflow))
        ->assertOk()
        ->assertSeeInOrder(['data-step-panel="plan"', 'data-step-panel="build"', 'data-step-panel="followups"', 'data-step-panel="uat"', 'data-step-panel="tickets"', 'data-step-panel="scan"', 'data-step-panel="check"'], false)
        ->assertSee('A person merges. Pilot never merges or deploys')
        ->assertSee('Publish');

    $lanes = collect(WorkflowSteps::lanes(new WorkflowSettings));
    $merge = $lanes->flatMap(fn ($lane) => $lane['steps'])->firstWhere('key', 'merge');

    expect($lanes->pluck('key')->all())->toBe(['plan', 'implement', 'feedback', 'done'])
        ->and($merge['state'])->toBe('always');
});

test('a draft changes nothing until it is published, and can be discarded', function () {
    [$user, $organisation, , $repository] = builderTeam();
    $service = app(WorkflowService::class);
    $workflow = $service->defaultFor($organisation);

    $this->actingAs($user)->put(route('settings.workflows.update', $workflow), builderForm(['check_fix_limit' => '5', 'action' => 'draft']))
        ->assertRedirect(route('settings.workflows.show', $workflow));

    $workflow->refresh();
    expect($workflow->versions()->count())->toBe(1)
        ->and($workflow->draft()->checkFixLimit)->toBe(5)
        ->and($service->currentVersionFor($repository)->settings()->checkFixLimit)->toBe(3)
        ->and(AuditEvent::where('action', 'workflow.draft_saved')->sole()->metadata['changed'])->toBe(['code_review.check_fix_limit']);

    $this->get(route('settings.workflows.show', $workflow))->assertSee('Draft')->assertSee('Discard draft');

    $this->delete(route('settings.workflows.draft.destroy', $workflow))->assertRedirect();
    expect($workflow->fresh()->draft())->toBeNull()
        ->and(AuditEvent::where('action', 'workflow.draft_discarded')->exists())->toBeTrue();

    $this->put(route('settings.workflows.update', $workflow), builderForm(['check_fix_limit' => '5', 'action' => 'draft']));
    $this->put(route('settings.workflows.update', $workflow), builderForm(['check_fix_limit' => '5', 'action' => 'publish']))->assertRedirect();

    $workflow->refresh();
    expect($workflow->versions()->count())->toBe(2)
        ->and($workflow->draft())->toBeNull()
        ->and($service->currentVersionFor($repository)->settings()->checkFixLimit)->toBe(5);
});

test('saving or publishing with nothing changed makes no version, draft or audit entry', function (string $action) {
    [$user, $organisation] = builderTeam();
    $workflow = app(WorkflowService::class)->defaultFor($organisation);
    $this->actingAs($user)->put(route('settings.workflows.update', $workflow), builderForm(['check_fix_limit' => '5', 'action' => 'publish']));
    $audited = AuditEvent::count();

    $this->put(route('settings.workflows.update', $workflow), builderForm(['check_fix_limit' => '5', 'action' => $action]))
        ->assertSessionHas('status', 'Nothing has changed, so version 2 stays in use.');

    expect($workflow->versions()->count())->toBe(2)
        ->and($workflow->fresh()->draft())->toBeNull()
        ->and(AuditEvent::count())->toBe($audited);
})->with(['draft', 'publish']);

test('a workflow that contradicts itself is kept as a draft and not published', function () {
    [$user, $organisation] = builderTeam();
    $workflow = app(WorkflowService::class)->defaultFor($organisation);

    $this->actingAs($user)->put(route('settings.workflows.update', $workflow), builderForm(['security_scan' => 'daily', 'security_tickets' => 'create', 'action' => 'publish']))
        ->assertRedirect(route('settings.workflows.show', $workflow).'#step-check')
        ->assertSessionHas('error');

    $workflow->refresh();
    expect($workflow->versions()->count())->toBe(1)
        ->and($workflow->draft()->securityScan)->toBe('daily')
        ->and(session('error'))->toContain('Choose the Jira project');

    $this->get(route('settings.workflows.show', $workflow))->assertSee('data-workflow-problems', false);

    $contradiction = new WorkflowSettings(build: false);
    expect(implode(' ', $contradiction->problems()))->toContain('turn off UAT');

    expect(fn () => app(WorkflowService::class)->publish($workflow, $user))->toThrow(InvalidArgumentException::class);
});

test('stopping at the plan turns off what needs a pull request, whatever the form still holds', function () {
    [$user, $organisation] = builderTeam();
    $workflow = app(WorkflowService::class)->defaultFor($organisation);

    $this->actingAs($user)->put(route('settings.workflows.update', $workflow), [
        ...builderForm(['build' => '0', 'security_scan' => 'daily', 'security_tickets' => 'create', 'action' => 'publish']), 'testing' => 'before',
    ])->assertSessionMissing('error');

    $settings = $workflow->fresh()->latestVersion->settings();
    expect($settings->build)->toBeFalse()
        ->and($settings->uat)->toBeFalse()
        ->and($settings->answerReviews || $settings->fixFailedChecks || $settings->resolveConflicts)->toBeFalse()
        ->and($settings->securityScan)->toBe('off')
        ->and($settings->problems())->toBe([]);
});

test('the wizard\'s one testing question sets whether and when a change is tested', function (string $testing, bool $uat, bool $before) {
    [$user, $organisation] = builderTeam();
    $workflow = app(WorkflowService::class)->defaultFor($organisation);
    $form = collect(builderForm(['check_fix_limit' => '4', 'action' => 'publish']))->except(['uat', 'uat_before_merge'])->all();

    $this->actingAs($user)->put(route('settings.workflows.update', $workflow), [...$form, 'testing' => $testing])->assertSessionHasNoErrors();

    $settings = $workflow->fresh()->latestVersion->settings();
    expect($settings->uat)->toBe($uat)->and($settings->uatBeforeMerge)->toBe($before);
})->with([['before', true, true], ['after', true, false], ['none', false, true]]);

test('saving a draft comes back to the step that was open, and only to a real step', function () {
    [$user, $organisation] = builderTeam();
    $workflow = app(WorkflowService::class)->defaultFor($organisation);
    $show = route('settings.workflows.show', $workflow);

    $this->actingAs($user)->put(route('settings.workflows.update', $workflow), builderForm(['check_fix_limit' => '5', 'action' => 'draft', 'step' => 'followups']))
        ->assertRedirect($show.'#step-followups');
    $this->put(route('settings.workflows.update', $workflow), builderForm(['check_fix_limit' => '6', 'action' => 'draft', 'step' => 'nowhere']))
        ->assertSessionHasErrorsIn('workflow'.$workflow->id, 'step');
});

test('people who can\'t change a workflow see what it does without the questions\' buttons', function () {
    [$user, $organisation] = builderTeam(OrganisationRole::Developer);
    $workflow = app(WorkflowService::class)->defaultFor($organisation);

    $this->actingAs($user)->get(route('settings.workflows.show', $workflow))
        ->assertOk()->assertSee('data-view-only', false)->assertSee('Owners and admins can change workflows.')
        ->assertDontSee('data-next', false)->assertDontSee('data-workflow-publish', false);
});

test('only owners and admins save, publish or discard a draft', function (OrganisationRole $role) {
    [$user, $organisation] = builderTeam($role);
    $workflow = app(WorkflowService::class)->defaultFor($organisation);

    $this->actingAs($user)->get(route('settings.workflows.show', $workflow))->assertOk()->assertDontSee('Save draft');
    $this->put(route('settings.workflows.update', $workflow), builderForm(['check_fix_limit' => '9', 'action' => 'draft']))->assertForbidden();
    $this->delete(route('settings.workflows.draft.destroy', $workflow))->assertForbidden();

    expect($workflow->fresh()->draft())->toBeNull();
})->with([OrganisationRole::Developer, OrganisationRole::Reviewer, OrganisationRole::Viewer]);

test('another team can\'t open, draft or discard a workflow', function () {
    [, $organisation] = builderTeam();
    $workflow = app(WorkflowService::class)->defaultFor($organisation);
    [$outsider] = builderTeam(OrganisationRole::Owner);

    $this->actingAs($outsider)->get(route('settings.workflows.show', $workflow))->assertNotFound();
    $this->put(route('settings.workflows.update', $workflow), builderForm(['action' => 'draft', 'check_fix_limit' => '9']))->assertNotFound();
    $this->delete(route('settings.workflows.draft.destroy', $workflow))->assertNotFound();

    expect($workflow->fresh()->draft())->toBeNull();
});

test('a workflow asking for two approvals starts building only after two different people approve', function () {
    Bus::fake();
    [$user, $organisation, $project, $repository] = builderTeam();
    $second = User::factory()->create();
    $organisation->members()->attach($second->id, ['role' => OrganisationRole::Admin]);
    changeWorkflow($repository, $user, ['plan' => ['approvals' => 2]]);
    $task = builderTask($project, $repository, $user);
    $plan = $task->plans()->sole();

    $this->actingAs($user)->post(route('projects.tasks.plans.approve', [$project, $task, $plan]))
        ->assertSessionHas('status', 'Your approval of plan v1 is recorded. It needs another approver before Pilot starts.');

    expect($plan->fresh()->status)->toBe(TaskPlan::STATUS_PROPOSED)
        ->and($task->fresh()->status)->toBe(Task::STATUS_PLAN_READY)
        ->and(AuditEvent::where('action', 'task.plan_approval_added')->sole()->metadata)->toMatchArray(['approvals' => 1, 'needed' => 2]);

    $this->get(route('projects.tasks.show', [$project, $task]))->assertSee('data-plan-approvals', false)->assertSee('1 of 2 approvals');

    // The same person can't supply both approvals.
    $this->post(route('projects.tasks.plans.approve', [$project, $task, $plan]))->assertSessionHas('error');
    expect($plan->fresh()->status)->toBe(TaskPlan::STATUS_PROPOSED);

    $this->actingAs($second)->post(route('projects.tasks.plans.approve', [$project, $task, $plan]))->assertSessionHas('status', 'Plan v1 approved.');
    expect($plan->fresh()->status)->toBe(TaskPlan::STATUS_APPROVED)
        ->and($task->fresh()->status)->toBe(Task::STATUS_IMPLEMENTING);
});

test('an investigation-only workflow ends at the approved plan: nothing is built', function () {
    Bus::fake();
    [$user, , $project, $repository] = builderTeam();
    changeWorkflow($repository, $user, [
        'build' => ['enabled' => false], 'uat' => ['enabled' => false],
        'code_review' => ['answer_reviews' => false, 'fix_failed_checks' => false, 'resolve_conflicts' => false],
    ]);
    $task = builderTask($project, $repository, $user);

    $this->actingAs($user)->post(route('projects.tasks.plans.approve', [$project, $task, $task->plans()->sole()]))->assertRedirect();

    expect($task->fresh()->status)->toBe(Task::STATUS_INVESTIGATED)
        ->and($task->messages()->count())->toBe(1);
    Bus::assertNotDispatched(ImplementApprovedPlan::class);

    // Finished, with no branch, pull request or merge stage, and filed with completed work.
    $fresh = $task->fresh();
    expect($fresh->branch)->toBeNull()->and($fresh->pull_request_number)->toBeNull()
        ->and(Task::query()->finishedWork()->pluck('id')->all())->toContain($task->id)
        ->and(Task::query()->openWork()->pluck('id')->all())->not->toContain($task->id);
    $page = $this->get(route('projects.tasks.show', [$project, $task]))->assertOk()->assertSee('Findings delivered')->assertSee('Investigation only');
    $details = substr($page->getContent(), strpos($page->getContent(), 'data-task-details'));
    expect($details)->not->toContain('Merged')->not->toContain('Merging stays')->not->toContain('No branch yet')->not->toContain('Building')->not->toContain('Hand to a tester');
    $this->get(route('tasks.index', ['scope' => 'completed']))->assertSee($task->title);
    $this->get(route('tasks.index', ['scope' => 'mine']))->assertDontSee('data-task-row>'.$task->title, false);
});

test('an investigation-only task never writes code, pushes or resolves conflicts, whatever asks for it', function () {
    [$user, , $project, $repository] = builderTeam();
    changeWorkflow($repository, $user, [
        'build' => ['enabled' => false], 'uat' => ['enabled' => false],
        'code_review' => ['answer_reviews' => false, 'fix_failed_checks' => false, 'resolve_conflicts' => false],
    ]);
    $task = builderTask($project, $repository, $user);
    $plan = $task->plans()->sole();
    $plan->update(['status' => TaskPlan::STATUS_APPROVED]);
    // Even pretending a build was asked for directly, the job refuses before anything reaches the repository.
    $progress = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_PENDING]);
    $task->update(['status' => Task::STATUS_IMPLEMENTING]);

    (new ImplementApprovedPlan($plan, $progress))->handle(app(PlanImplementer::class));

    expect($progress->fresh()->status)->toBe(TaskMessage::STATUS_FAILED)
        ->and($progress->fresh()->error)->toContain('investigation-only')
        ->and($task->fresh()->status)->toBe(Task::STATUS_INVESTIGATED)
        ->and($task->fresh()->branch)->toBeNull();

    $task->forceFill(['status' => Task::STATUS_PR_OPEN, 'pull_request_number' => 9, 'branch' => 'x'])->save();
    expect(app(TaskService::class)->canFixAndPush($task->fresh(), $user))->toBeFalse()
        ->and(fn () => app(ConflictResolver::class)->start($task->fresh(), $user))->toThrow(InvalidArgumentException::class, 'investigation-only');
});

test('a task-level workflow choice can never lower the approvals a repository requires', function () {
    [$user, $organisation, $project, $shop] = builderTeam();
    $api = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/api']);
    $service = app(WorkflowService::class);

    $strict = $service->createFromTemplate($organisation, $user, 'Payments', 'standard');
    $service->update($strict, $user, 'Payments', new WorkflowSettings(planApprovals: 2));
    $api->update(['workflow_id' => $strict->id]);
    $light = $service->createFromTemplate($organisation, $user, 'Quick fixes', 'bugs');

    // With no choice, the strictest of the task's repositories decides.
    expect($service->versionForTask($shop, [$api->fresh()])->workflow_id)->toBe($strict->id)
        ->and($service->versionForTask($shop, [], $light)->workflow_id)->toBe($light->id);

    expect(fn () => $service->versionForTask($shop, [$api->fresh()], $light))->toThrow(InvalidArgumentException::class, 'fewer plan approvals');

    $this->actingAs($user)->post(route('tasks.store'), ['description' => 'Change VAT everywhere.', 'repository_id' => $shop->id, 'also' => [$api->id], 'workflow_id' => $light->id])
        ->assertSessionHasErrors('workflow_id');
    expect(Task::count())->toBe(0);

    Bus::fake();
    $this->post(route('tasks.store'), ['description' => 'Fix the basket total.', 'repository_id' => $shop->id, 'workflow_id' => $light->id])->assertRedirect();
    expect(Task::sole()->workflowVersion->workflow_id)->toBe($light->id);
});

test('a task can\'t be started on another team\'s workflow', function () {
    [$user, , , $shop] = builderTeam();
    [$outsider, $theirs] = builderTeam(OrganisationRole::Owner);
    $foreign = app(WorkflowService::class)->defaultFor($theirs);

    $this->actingAs($user)->post(route('tasks.store'), ['description' => 'Use their rules.', 'repository_id' => $shop->id, 'workflow_id' => $foreign->id])->assertSessionHasErrors(['workflow_id' => WorkflowService::UNAVAILABLE]);

    expect(Task::count())->toBe(0)
        ->and(fn () => app(WorkflowService::class)->versionForTask($shop, [], $foreign))->toThrow(InvalidArgumentException::class, 'another team');
});

test('adding a repository to a task sets the waiting plan aside, with its approvals, and asks for a new one', function () {
    Bus::fake();
    [$user, $organisation, $project, $shop] = builderTeam();
    $organisation->aiCredentials()->create(['provider' => AiCredential::ANTHROPIC, 'api_key' => 'sk-ant-test-key', 'key_hint' => '-key']);
    $api = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/api']);
    $strict = app(WorkflowService::class)->createFromTemplate($organisation, $user, 'Payments', 'standard');
    app(WorkflowService::class)->update($strict, $user, 'Payments', new WorkflowSettings(planApprovals: 2));
    $api->update(['workflow_id' => $strict->id]);

    $task = builderTask($project, $shop, $user);
    $plan = $task->plans()->sole();

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertSee('data-add-repository', false)->assertSee('acme/api');
    $this->post(route('projects.tasks.repositories.store', [$project, $task]), ['repository_id' => $api->id])
        ->assertRedirect(route('projects.tasks.show', [$project, $task]));

    $task->refresh();
    expect($task->repositories->pluck('full_name')->all())->toBe(['acme/shop', 'acme/api'])
        ->and($plan->fresh()->status)->toBe(TaskPlan::STATUS_CHANGES_REQUESTED)
        ->and($plan->fresh()->decision_note)->toContain('acme/api was added')
        ->and($task->status)->toBe(Task::STATUS_PLANNING)
        // The added repository asks for two approvals, so the task now does too.
        ->and(app(WorkflowService::class)->settingsFor($task)->planApprovals)->toBe(2)
        ->and(AuditEvent::where('action', 'task.plan_approval_invalidated')->sole()->metadata)->toMatchArray(['reason' => 'repository_added'])
        ->and($task->messages()->where('role', TaskMessage::ROLE_USER)->latest('id')->first()->body)->toContain('I added acme/api');

    // The old plan can no longer be approved.
    $this->post(route('projects.tasks.plans.approve', [$project, $task, $plan]))->assertSessionHas('error');
    expect($plan->fresh()->status)->toBe(TaskPlan::STATUS_CHANGES_REQUESTED);
});

test('a repository can\'t be added while Pilot is writing the change, to a finished task, or from another team', function () {
    Bus::fake();
    [$user, , $project, $shop] = builderTeam();
    $api = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/api']);
    [, , , $foreign] = builderTeam();
    $task = builderTask($project, $shop, $user);

    $this->actingAs($user)->post(route('projects.tasks.repositories.store', [$project, $task]), ['repository_id' => $foreign->id])->assertNotFound();

    $task->update(['status' => Task::STATUS_IMPLEMENTING]);
    $this->post(route('projects.tasks.repositories.store', [$project, $task]), ['repository_id' => $api->id])->assertSessionHas('error');

    $task->update(['status' => Task::STATUS_MERGED]);
    $this->post(route('projects.tasks.repositories.store', [$project, $task]), ['repository_id' => $api->id])->assertSessionHas('error');

    expect($task->fresh()->repositories->pluck('full_name')->all())->toBe(['acme/shop']);
});

test('viewers and reviewers can\'t add a repository to a task', function (OrganisationRole $role) {
    [$user, , $project, $shop] = builderTeam($role);
    $api = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/api']);
    $task = builderTask($project, $shop, $user);

    $this->actingAs($user)->post(route('projects.tasks.repositories.store', [$project, $task]), ['repository_id' => $api->id])->assertForbidden();

    expect($task->fresh()->repositories->count())->toBe(1);
})->with([OrganisationRole::Reviewer, OrganisationRole::Viewer]);
