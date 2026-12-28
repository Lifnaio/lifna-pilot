<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\TaskTestRun;
use App\Models\User;
use App\Services\Tasks\PullRequestSync;
use App\Services\Tasks\TaskTesting;
use App\Services\Workflows\WorkflowService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/** A team with an owner and a client's tester who starts with nothing switched on, and a task ready to test before merging. */
function signOffTeam(OrganisationRole $role = OrganisationRole::Reviewer): array
{
    test()->mock(PullRequestSync::class)->shouldIgnoreMissing();
    $owner = User::factory()->create(['name' => 'Olive Owner']);
    $tester = User::factory()->create(['name' => 'Tess Tester']);
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($owner->id, ['role' => OrganisationRole::Owner]);
    $organisation->members()->attach($tester->id, ['role' => $role]);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop', 'github_repository_id' => 555]);
    $workflow = app(WorkflowService::class)->createFromTemplate($organisation, $owner, 'Testing', 'uat-before');
    $task = Task::factory()->for($project)->create([
        'project_repository_id' => $repository->id, 'created_by' => $owner->id, 'status' => Task::STATUS_PR_OPEN,
        'branch' => 'pilot/task-gift-wrap', 'pull_request_number' => 7, 'checks_state' => Task::CHECKS_PASSING, 'checks_sha' => str_repeat('a', 40),
        'workflow_version_id' => $workflow->latestVersion()->first()->id,
    ]);

    return [$owner, $tester, $project, $task, $organisation];
}

function signsOff(User $user): bool
{
    return (bool) DB::table('organisation_user')->where('user_id', $user->id)->value('signs_off_testing');
}

test('a member chosen only to test can be asked to test and record a pass, but not approve a plan', function (OrganisationRole $role) {
    [$owner, $tester, $project, $task, $organisation] = signOffTeam($role);
    $candidate = fn () => app(TaskTesting::class)->candidates($task->fresh())->first(fn (array $one) => $one['user']->is($tester));

    expect($candidate())->toMatchArray(['allowed' => false, 'note' => 'Can\'t sign off testing yet. An owner or admin can turn it on under Members']);

    $this->actingAs($owner)->put(route('settings.testers'), ['testers' => [$tester->id]])->assertSessionHas('status', 'Testers saved.');

    expect($candidate())->toMatchArray(['allowed' => true, 'note' => $role->label()])
        ->and($organisation->canSignOffTesting($tester))->toBeTrue()
        ->and($tester->can('approvePlan', $project))->toBeFalse()
        ->and(AuditEvent::where('action', 'organisation.testers_changed')->sole()->metadata)->toMatchArray(['added' => [$tester->id], 'removed' => []]);

    $this->post(route('projects.tasks.testing.store', [$project, $task]), ['tester_id' => $tester->id, 'email' => '0'])->assertSessionHasNoErrors()->assertSessionMissing('error');
    $run = $task->testRuns()->sole();
    $this->actingAs($tester)->get(route('projects.tasks.show', [$project, $task]))->assertOk()->assertSee('data-test-pass', false)->assertDontSee('data-review-card', false);
    $this->post(route('projects.tasks.testing.record', [$project, $task, $run]), ['result' => 'passed'])->assertSessionMissing('error');

    expect($run->fresh()->status)->toBe(TaskTestRun::STATUS_PASSED);
})->with([OrganisationRole::Reviewer, OrganisationRole::Developer]);

test('a fail from someone who only tests leads to a plan they can\'t approve', function () {
    Queue::fake();
    [$owner, $tester, $project, $task] = signOffTeam();
    $this->actingAs($owner)->put(route('settings.testers'), ['testers' => [$tester->id]]);
    $run = app(TaskTesting::class)->request($task->fresh(), $owner, $tester, false);

    $this->actingAs($tester)->post(route('projects.tasks.testing.record', [$project, $task, $run]), ['result' => 'failed', 'note' => 'The total is wrong.']);
    expect($run->fresh()->status)->toBe(TaskTestRun::STATUS_FAILED);

    $reply = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => 'A fix.']);
    $plan = $task->plans()->create(['task_message_id' => $reply->id, 'version' => 1, 'body' => 'Fix the total.', 'status' => TaskPlan::STATUS_PROPOSED]);
    $task->update(['status' => Task::STATUS_PLAN_READY]);

    $this->post(route('projects.tasks.plans.approve', [$project, $task, $plan]))->assertForbidden();
    expect($plan->fresh()->status)->toBe(TaskPlan::STATUS_PROPOSED);
});

test('approvers can still test, and saving testers leaves them and plan approval alone', function () {
    [$owner, $tester, , , $organisation] = signOffTeam();
    $organisation->members()->updateExistingPivot($tester->id, ['approves_plans' => true, 'signs_off_testing' => true]);

    expect($organisation->canSignOffTesting($tester))->toBeTrue();
    $this->actingAs($owner)->get('/settings/members')->assertSee('Yes, as an approver')->assertDontSee('name="testers[]"', false);
    $this->put(route('settings.testers'), [])->assertSessionHas('status');

    // Approval switched off again: what was chosen for testing still stands.
    $this->put(route('settings.approvals'), [])->assertSessionHas('status');
    expect($organisation->canApprovePlans($tester))->toBeFalse()
        ->and($organisation->canSignOffTesting($tester))->toBeTrue();
    $this->get('/settings/members')->assertSee('form="testers-form" name="testers[]" value="'.$tester->id.'"', false);

    $this->put(route('settings.testers'), []);
    expect($organisation->canSignOffTesting($tester))->toBeFalse();
});

test('only owners and admins choose testers, and never a viewer or someone from another team', function () {
    [$owner, $tester, , $task, $organisation] = signOffTeam();
    [$otherOwner, $otherTester] = signOffTeam();
    $viewer = User::factory()->create();
    $organisation->members()->attach($viewer->id, ['role' => OrganisationRole::Viewer]);

    $this->actingAs($tester)->put(route('settings.testers'), ['testers' => [$tester->id]])->assertForbidden();
    foreach ([$viewer, $otherTester] as $person) {
        $this->actingAs($owner)->put(route('settings.testers'), ['testers' => [$person->id]])->assertSessionHas('error');
        expect(signsOff($person))->toBeFalse();
    }

    $this->actingAs($owner)->put(route('settings.testers'), ['testers' => [$tester->id]]);
    $this->actingAs($otherOwner)->put(route('settings.testers'), []);
    expect(signsOff($tester))->toBeTrue();

    // A tester made a viewer loses it with the rest of their access.
    $this->actingAs($owner)->patch(route('members.update', $tester), ['role' => 'viewer']);
    expect($organisation->canSignOffTesting($tester))->toBeFalse();
    expect(app(TaskTesting::class)->candidates($task->fresh())->first(fn (array $one) => $one['user']->is($tester))['note'])->toStartWith('Viewers can\'t sign off testing.');
});
