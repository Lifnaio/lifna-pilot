<?php

use App\Enums\OrganisationRole;
use App\Jobs\ImplementApprovedPlan;
use App\Models\AiCredential;
use App\Models\AuditEvent;
use App\Models\JiraComment;
use App\Models\JiraDelivery;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\User;
use App\Services\Jira\JiraCommentService;
use App\Services\Tasks\AgentReplier;
use App\Services\Tasks\PlanService;
use App\Services\Tasks\TaskAttention;
use App\Services\Tasks\TaskLifecycle;
use App\Services\Tasks\TaskProgress;
use App\Services\Tasks\TaskService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

/** SHOP-12 as a task with plan v1 waiting for approval, in a team whose owner has linked Atlassian. */
function rejectTeam(array $task = []): array
{
    $owner = User::factory()->create(['name' => 'Sam Picker']);
    $organisation = Organisation::factory()->create(['jira_cloud_id' => 'cloud-1', 'jira_site_url' => 'https://acme.atlassian.net', 'jira_site_name' => 'Acme']);
    $organisation->members()->attach($owner->id, ['role' => OrganisationRole::Owner]);
    $organisation->jiraConnections()->create(['user_id' => $owner->id, 'access_token' => 'at-live', 'refresh_token' => 'rt-1', 'expires_at' => now()->addHour()]);
    $organisation->aiCredentials()->create(['provider' => AiCredential::ANTHROPIC, 'api_key' => 'sk-ant-test', 'key_hint' => 'test']);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);
    $task = Task::factory()->for($project)->create([
        'project_repository_id' => $repository->id, 'created_by' => $owner->id, 'title' => 'Fix VAT',
        'source' => Task::SOURCE_JIRA, 'external_id' => 'SHOP-12', 'external_url' => 'https://acme.atlassian.net/browse/SHOP-12', ...$task,
    ]);
    rejectReply($task, "Here is the plan.\n\n<plan>\nChange the VAT rate.\n</plan>");

    return [$owner, $project, $task->fresh(), $task->latestPlan()];
}

/** A finished agent reply, recorded the way AgentReplier records one. */
function rejectReply(Task $task, string $body): TaskMessage
{
    $reply = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => $body]);
    app(JiraCommentService::class)->recordFromReply($task->fresh(), $reply) ?? app(PlanService::class)->recordFromReply($task->fresh(), $reply);

    return $reply;
}

/** Rejects the plan in favour of a comment and has the agent's reply arrive. */
function rejectForComment(User $owner, Project $project, Task $task, TaskPlan $plan): JiraComment
{
    test()->actingAs($owner)->post(route('projects.tasks.plans.reject', [$project, $task, $plan]), ['comment' => '1', 'reason' => 'It is a setting.']);
    $task->messages()->where('status', TaskMessage::STATUS_PENDING)->delete();
    rejectReply($task, 'Here is a comment. <jira_comment>VAT is a setting.</jira_comment>');

    return $task->jiraComments()->latest('id')->first();
}

beforeEach(fn () => Bus::fake());

test('rejecting a plan without a comment finishes the task and builds nothing', function () {
    [$owner, $project, $task, $plan] = rejectTeam();
    $task->update(['plan_reviewer_id' => $owner->id]);

    $this->actingAs($owner)->post(route('projects.tasks.plans.reject', [$project, $task, $plan]), ['reason' => 'It is a setting.'])
        ->assertRedirect(route('projects.tasks.show', [$project, $task]))->assertSessionHas('status', 'Plan v1 rejected.');

    $task->refresh();
    $plan->refresh();
    expect($plan->status)->toBe(TaskPlan::STATUS_REJECTED)
        ->and($plan->decided_by)->toBe($owner->id)
        ->and($plan->decision_note)->toBe('It is a setting.')
        ->and($task->status)->toBe(Task::STATUS_NOT_NEEDED)
        ->and($task->statusLabel())->toBe('No change needed')
        ->and($task->plan_reviewer_id)->toBeNull()
        ->and($task->messages()->where('status', TaskMessage::STATUS_PENDING)->exists())->toBeFalse()
        ->and($task->messages()->reorder('id', 'desc')->first()->body)->toBe('Plan v1 rejected: It is a setting.')
        ->and(app(TaskAttention::class)->of($task)['group'])->toBe(TaskAttention::DONE)
        ->and(app(TaskLifecycle::class)->stateOf($task))->toBe(TaskLifecycle::DONE)
        ->and(Task::openWork()->whereKey($task->id)->exists())->toBeFalse()
        ->and(Task::finishedWork()->whereKey($task->id)->exists())->toBeTrue()
        ->and(array_column(app(TaskProgress::class)->steps($task), 'label'))->toBe(['Planning', 'Plan rejected', 'No change needed'])
        ->and(AuditEvent::where('action', 'task.plan_rejected')->sole()->metadata)->toEqual(['task_id' => $task->id, 'version' => 1, 'comment' => false]);
    Bus::assertNotDispatched(ImplementApprovedPlan::class);

    $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))->assertOk();
});

test('a rejected plan cannot be approved, sent back or rejected again', function () {
    [$owner, $project, $task, $plan] = rejectTeam();
    app(PlanService::class)->reject($plan, $owner);

    foreach (['approve' => [], 'changes' => ['note' => 'More'], 'reject' => []] as $action => $data) {
        $this->actingAs($owner)->post(route("projects.tasks.plans.{$action}", [$project, $task, $plan]), $data)
            ->assertSessionHas('error', 'This plan has already been decided or replaced by a newer one.');
    }
    expect($task->fresh()->status)->toBe(Task::STATUS_NOT_NEEDED);
});

test('rejecting in favour of a comment asks Pilot for a draft, and posting it finishes the task', function () {
    [$owner, $project, $task, $plan] = rejectTeam();
    Http::fake(['api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/SHOP-12/comment' => Http::response(['id' => '901'], 201)]);

    $this->actingAs($owner)->post(route('projects.tasks.plans.reject', [$project, $task, $plan]), ['comment' => '1', 'reason' => 'It is a setting.'])
        ->assertRedirect(route('projects.tasks.show', [$project, $task]).'#latest');

    $pending = $task->messages()->where('status', TaskMessage::STATUS_PENDING)->sole();
    $system = app(AgentReplier::class)->prepare($pending)['system'][0]['text'];
    expect($task->fresh()->status)->toBe(Task::STATUS_PLANNING)
        ->and($task->messages()->where('role', TaskMessage::ROLE_USER)->sole()->body)->toBe("Plan v1 rejected: It is a setting.\n\nDraft a comment for SHOP-12 instead.")
        ->and($system)->toContain('rejected plan v1')->toContain('<jira_comment>')
        ->and(array_column(app(TaskProgress::class)->steps($task->fresh()), 'state', 'label'))->toMatchArray(['Plan rejected' => 'done', 'Drafting the comment' => 'current']);
    Http::assertNothingSent();

    $pending->delete();
    $reply = rejectReply($task, 'Here is a comment. <jira_comment>VAT is a setting.</jira_comment> <plan>Stray plan</plan>');
    $comment = $task->jiraComments()->sole();
    expect($comment->body)->toBe('VAT is a setting.')
        ->and($reply->fresh()->body)->toBe('Here is a comment.')
        ->and($task->plans()->count())->toBe(1)
        ->and($task->fresh()->status)->toBe(Task::STATUS_COMMENT_READY);
    Http::assertNothingSent();

    $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))->assertOk()->assertSee('Comment for SHOP-12')->assertSee('Post to Jira');
    $this->actingAs($owner)->post(route('projects.tasks.jira-comments.post', [$project, $task, $comment]), ['body' => 'VAT is a setting, under Tax.'])
        ->assertSessionHas('status', 'Comment posted to SHOP-12.');

    expect($task->fresh()->status)->toBe(Task::STATUS_COMMENT_POSTED)
        ->and($comment->fresh()->posted_body)->toBe('VAT is a setting, under Tax.')
        ->and($task->jiraDeliveries()->sole()->status)->toBe(JiraDelivery::STATUS_SENT)
        ->and(array_column(app(TaskProgress::class)->steps($task->fresh()), 'label'))->toBe(['Planning', 'Plan rejected', 'Comment reviewed', 'Posted to Jira']);

    // Pressed twice, the ticket still gets one comment.
    $this->actingAs($owner)->post(route('projects.tasks.jira-comments.post', [$project, $task, $comment]), ['body' => 'Again'])->assertSessionHas('error');
    Http::assertSentCount(1);
});

test('the draft can be dropped, finishing the task without a comment', function () {
    [$owner, $project, $task, $plan] = rejectTeam();
    $comment = rejectForComment($owner, $project, $task, $plan);

    $this->actingAs($owner)->post(route('projects.tasks.plans.finish', [$project, $task, $plan]))->assertSessionHas('status', 'Task finished without a comment.');

    expect($task->fresh()->status)->toBe(Task::STATUS_NOT_NEEDED)
        ->and($comment->fresh()->status)->toBe(JiraComment::STATUS_SUPERSEDED)
        ->and(AuditEvent::where('action', 'task.finished_without_comment')->exists())->toBeTrue();

    $this->actingAs($owner)->post(route('projects.tasks.jira-comments.post', [$project, $task, $comment]), ['body' => 'Late'])->assertSessionHas('error');
    $this->actingAs($owner)->post(route('projects.tasks.plans.finish', [$project, $task, $plan]))->assertSessionHas('error');
});

test('a draft Jira may already have taken is not dropped', function () {
    [$owner, $project, $task, $plan] = rejectTeam();
    $comment = rejectForComment($owner, $project, $task, $plan);
    Http::fake(['api.atlassian.com/*' => Http::response([], 503)]);

    $this->actingAs($owner)->post(route('projects.tasks.jira-comments.post', [$project, $task, $comment]), ['body' => 'VAT is a setting.'])->assertSessionHas('error');
    $this->actingAs($owner)->post(route('projects.tasks.plans.finish', [$project, $task, $plan]))
        ->assertSessionHas('error', fn (string $error) => str_contains($error, 'hasn\'t confirmed'));

    expect($task->fresh()->status)->toBe(Task::STATUS_COMMENT_READY);
});

test('a finished task can still lead to a new plan, which replaces an unposted draft', function () {
    [$owner, $project, $task, $plan] = rejectTeam();
    $comment = rejectForComment($owner, $project, $task, $plan);

    rejectReply($task, '<plan>Change it after all.</plan>');

    expect($task->fresh()->status)->toBe(Task::STATUS_PLAN_READY)
        ->and($task->latestPlan()->version)->toBe(2)
        ->and($task->latestPlan()->status)->toBe(TaskPlan::STATUS_PROPOSED)
        ->and($plan->fresh()->status)->toBe(TaskPlan::STATUS_REJECTED)
        ->and($comment->fresh()->status)->toBe(JiraComment::STATUS_SUPERSEDED);
});

test('a comment is only drafted in place of a plan somebody rejected', function () {
    [, , $task] = rejectTeam();

    rejectReply($task, '<jira_comment>Nobody asked</jira_comment>');

    expect($task->jiraComments()->exists())->toBeFalse()->and($task->fresh()->status)->toBe(Task::STATUS_PLAN_READY);
});

test('rejecting a follow-up plan leaves the open pull request as it was', function () {
    [$owner, $project, $task, $plan] = rejectTeam(['branch' => 'pilot/task-1', 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7']);

    $this->actingAs($owner)->post(route('projects.tasks.plans.reject', [$project, $task, $plan]), ['comment' => '1'])
        ->assertSessionHas('error', fn (string $error) => str_contains($error, 'open pull request'));
    expect($plan->fresh()->status)->toBe(TaskPlan::STATUS_PROPOSED);

    $this->actingAs($owner)->post(route('projects.tasks.plans.reject', [$project, $task, $plan]))->assertSessionHas('status');
    expect($task->fresh()->status)->toBe(Task::STATUS_PR_OPEN)
        ->and($task->fresh()->hasOpenPullRequest())->toBeTrue()
        ->and(array_column(app(TaskProgress::class)->steps($task->fresh()), 'label'))->toContain('Plan rejected')->toContain('Pull request open');

    // A plan was waiting, so Fix and push was refused (A58); deciding it frees the task again.
    expect(app(TaskService::class)->canFixAndPush($task->fresh(), $owner))->toBeTrue();
});

test('after a person rejects a check fix, the next one waits for a person', function () {
    [$owner, , $task, $plan] = rejectTeam(['branch' => 'pilot/task-1', 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7']);
    app(PlanService::class)->reject($plan, $owner, 'Leave the test alone.');
    $task->messages()->create(['role' => TaskMessage::ROLE_USER, 'source' => TaskMessage::SOURCE_GITHUB, 'external_id' => 'checks:abc', 'body' => 'Checks failed']);

    rejectReply($task, '<plan>Try another fix.</plan>');

    expect($task->latestPlan()->status)->toBe(TaskPlan::STATUS_PROPOSED);
});

test('a task that is not from Jira can only be rejected without a comment', function () {
    [$owner, $project, $task, $plan] = rejectTeam(['source' => Task::SOURCE_MANUAL, 'external_id' => null, 'external_url' => null]);

    $this->actingAs($owner)->post(route('projects.tasks.plans.reject', [$project, $task, $plan]), ['comment' => '1'])->assertSessionHas('error', 'This task is not linked to a Jira ticket.');
    expect($plan->fresh()->status)->toBe(TaskPlan::STATUS_PROPOSED);
    $this->actingAs($owner)->post(route('projects.tasks.plans.reject', [$project, $task, $plan]))->assertSessionHas('status');
    expect($task->fresh()->status)->toBe(Task::STATUS_NOT_NEEDED);
});

test('a plan is not rejected while Pilot is still replying', function (string $status) {
    [$owner, $project, $task, $plan] = rejectTeam();
    $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => $status]);

    $this->actingAs($owner)->post(route('projects.tasks.plans.reject', [$project, $task, $plan]), ['comment' => '1'])
        ->assertSessionHas('error', 'Wait for the agent to finish replying first.');
    expect($plan->fresh()->status)->toBe(TaskPlan::STATUS_PROPOSED)->and($task->fresh()->status)->toBe(Task::STATUS_PLAN_READY);
})->with([TaskMessage::STATUS_PENDING, TaskMessage::STATUS_QUEUED]);

test('only people who can approve plans can reject one or finish its task, and only in their own team', function () {
    [$owner, $project, $task, $plan] = rejectTeam();
    $viewer = User::factory()->create();
    $project->organisation->members()->attach($viewer->id, ['role' => OrganisationRole::Viewer]);
    [$otherOwner, $otherProject, $otherTask] = rejectTeam();

    foreach (['reject', 'finish'] as $action) {
        $this->actingAs($viewer)->post(route("projects.tasks.plans.{$action}", [$project, $task, $plan]))->assertForbidden();
        $this->actingAs($otherOwner)->post(route("projects.tasks.plans.{$action}", [$project, $task, $plan]))->assertNotFound();
        $this->actingAs($otherOwner)->post(route("projects.tasks.plans.{$action}", [$otherProject, $otherTask, $plan]))->assertNotFound();
    }
    expect($plan->fresh()->status)->toBe(TaskPlan::STATUS_PROPOSED);
});

test('the plan card offers to reject the plan, with a comment where one can take its place', function () {
    Http::fake();
    [$owner, $project, $task, $plan] = rejectTeam();
    $page = fn () => $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))->assertOk();

    $page()->assertSee(route('projects.tasks.plans.reject', [$project, $task, $plan]))->assertSee('Comment on SHOP-12')->assertSee('Finish without a comment');

    $task->update(['branch' => 'pilot/task-1', 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7']);
    $page()->assertSee('Reject plan')->assertSee('the open pull request stays as it is')->assertDontSee('Comment on SHOP-12');

    $task->update(['branch' => null, 'pull_request_number' => null, 'pull_request_url' => null, 'source' => Task::SOURCE_MANUAL]);
    $page()->assertSee('Nothing is built, and the task is done.')->assertDontSee('Comment on SHOP-12');
});

test('people who cannot approve plans are not offered to reject one', function () {
    [, $project, $task] = rejectTeam();
    $viewer = User::factory()->create();
    $project->organisation->members()->attach($viewer->id, ['role' => OrganisationRole::Viewer]);

    $this->actingAs($viewer)->get(route('projects.tasks.show', [$project, $task]))->assertOk()->assertDontSee('data-reject-plan', false);
});

test('the page says who rejected the plan and why, and offers the draft to post or drop', function () {
    [$owner, $project, $task, $plan] = rejectTeam();
    rejectForComment($owner, $project, $task, $plan);
    $page = fn () => $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))->assertOk();

    $page()->assertSee('Rejected by Sam Picker: “It is a setting.”', false)->assertSee('Post to Jira')->assertSee('Finish without posting')
        ->assertDontSee('data-reject-plan', false)->assertDontSee('Replaced by v1');

    app(PlanService::class)->finishWithoutComment($plan, $owner);
    $page()->assertSee('Not posted')->assertSee('No change needed')->assertSee('Finished without a change.')->assertDontSee('Finish without posting');
});
