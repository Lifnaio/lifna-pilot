<?php

use App\Enums\OrganisationRole;
use App\Jobs\GenerateAgentReply;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\User;
use App\Services\Jira\JiraClient;
use App\Services\Jira\JiraFollowThrough;
use App\Services\Tasks\PullRequestReview;
use App\Services\Tasks\PullRequestSync;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

/** A Jira task with an open pull request and an approved plan with test steps, on the default workflow, which only suggests ticket updates. */
function reviewTask(array $task = [], bool $testStepComments = true, ?string $steps = '1. Open the basket.'): array
{
    // Nothing here is about reading the pull request from GitHub.
    test()->mock(PullRequestSync::class)->shouldIgnoreMissing();
    $owner = User::factory()->create(['name' => 'Sam Picker']);
    $organisation = Organisation::factory()->create(['jira_cloud_id' => 'cloud-1', 'jira_site_url' => 'https://acme.atlassian.net', 'jira_site_name' => 'Acme']);
    $organisation->members()->attach($owner->id, ['role' => OrganisationRole::Owner]);
    $organisation->jiraConnections()->create(['user_id' => $owner->id, 'access_token' => 'at-live', 'refresh_token' => 'rt-1', 'expires_at' => now()->addHour()]);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop', 'github_repository_id' => 555]);
    $project->jiraLinks()->create(['jira_project_key' => 'SHOP', 'comment_test_steps' => $testStepComments]);
    $task = Task::factory()->for($project)->create([
        'project_repository_id' => $repository->id, 'created_by' => $owner->id, 'title' => 'Fix VAT',
        'source' => Task::SOURCE_JIRA, 'external_id' => 'SHOP-12', 'external_url' => 'https://acme.atlassian.net/browse/SHOP-12',
        'status' => Task::STATUS_PR_OPEN, 'branch' => 'pilot/task-vat', 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7',
        'checks_state' => Task::CHECKS_PASSING, 'checks_sha' => str_repeat('a', 40), ...$task,
    ]);
    reviewPlan($task, 1, $steps);

    return [$owner, $project, $task, $organisation];
}

function reviewPlan(Task $task, int $version, ?string $steps): TaskPlan
{
    $reply = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => 'Here is the plan.']);
    $task->plans()->where('status', TaskPlan::STATUS_APPROVED)->update(['status' => TaskPlan::STATUS_SUPERSEDED]);

    return $task->plans()->create(['task_message_id' => $reply->id, 'version' => $version, 'body' => 'Change the VAT rate.', 'test_steps' => $steps, 'status' => TaskPlan::STATUS_APPROVED, 'decided_by' => $task->created_by, 'decided_at' => now()]);
}

function reviewFakeJira(int $status = 201): void
{
    Http::fake([
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/SHOP-12/comment' => Http::response(['id' => '901'], $status),
        '*' => Http::response([], 404),
    ]);
}

/** @return list<string> */
function reviewCommentsSent(): array
{
    return Http::recorded(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/comment'))
        ->map(fn ($pair) => app(JiraClient::class)->adfToText($pair[0]->data()['body']))->values()->all();
}

function pressReviewed(User $user, Project $project, Task $task, bool $jira = true, ?string $commits = null)
{
    return test()->actingAs($user)->post(route('projects.tasks.review', [$project, $task]), [
        'commits' => $commits ?? app(PullRequestReview::class)->fingerprint($task->fresh()), ...($jira ? ['post_to_jira' => '1'] : []),
    ]);
}

function notesInChat(Task $task): array
{
    return $task->messages()->where('body', 'like', '**Testing notes**%')->pluck('body')->all();
}

test('an open pull request offers Reviewed and Make changes, and Reviewed posts the testing notes to the chat and the ticket', function () {
    [$owner, $project, $task] = reviewTask();
    reviewFakeJira();
    $page = fn () => $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))->assertOk();
    $page()->assertSee('data-review-card', false)->assertSee('Review pull request #7')->assertSee('Make changes')->assertSee('Post the testing notes to SHOP-12 in Jira');

    pressReviewed($owner, $project, $task)->assertRedirect()->assertSessionHas('status', 'Your review is recorded. The testing notes are in the conversation and on SHOP-12.');

    expect(reviewCommentsSent())->toHaveCount(1)
        ->and(reviewCommentsSent()[0])->toContain('Open the basket.')
        ->and(notesInChat($task))->toBe(["**Testing notes**\n\n1. Open the basket.\n\nPosted to SHOP-12 in Jira."])
        ->and(AuditEvent::where('action', 'task.reviewed')->sole()->metadata)->toMatchArray(['pull_request' => 7, 'commits' => ['acme/shop' => str_repeat('a', 40)]])
        ->and(AuditEvent::where('action', 'task.reviewed')->sole()->actor_id)->toBe($owner->id);
    $page()->assertDontSee('data-review-card', false)->assertSee('You reviewed the change at aaaaaaa.');

    // A second press records and posts nothing more, and Move to UAT doesn't repeat the steps.
    pressReviewed($owner, $project, $task)->assertSessionHas('error');
    app(JiraFollowThrough::class)->moveToUat($task->fresh(), $owner);
    expect(reviewCommentsSent())->toHaveCount(1)->and(notesInChat($task))->toHaveCount(1);
});

test('nothing goes to Jira unless the box is ticked, and it starts unticked when test step comments are off', function () {
    [$owner, $project, $task] = reviewTask(testStepComments: false);
    reviewFakeJira();
    $html = $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))->assertSee('test step comments are off')->getContent();
    preg_match('/<input[^>]*id="review-jira"[^>]*>/s', $html, $box);
    expect($box[0])->not->toContain('checked');

    pressReviewed($owner, $project, $task, jira: false)->assertSessionHas('status', 'Your review is recorded. The testing notes are in the conversation.');

    expect(reviewCommentsSent())->toBe([])->and(notesInChat($task))->toBe(["**Testing notes**\n\n1. Open the basket."]);
});

test('when Jira refuses the notes the review still stands and the chat says why', function () {
    [$owner, $project, $task] = reviewTask();
    reviewFakeJira(403);

    pressReviewed($owner, $project, $task)->assertSessionHas('status', fn (string $status) => str_contains($status, "Jira didn't take them"));

    expect(notesInChat($task))->toBe(["**Testing notes**\n\n1. Open the basket."])
        ->and($task->messages()->where('body', 'like', "%couldn't update SHOP-12 in Jira for \"pull request reviewed\"%")->exists())->toBeTrue();
});

test('a new commit asks for a review again, and a review of the older commit is refused', function () {
    [$owner, $project, $task] = reviewTask();
    reviewFakeJira();
    $review = app(PullRequestReview::class);
    $old = $review->fingerprint($task->fresh());
    pressReviewed($owner, $project, $task);
    expect($review->isDue($task->fresh()))->toBeFalse();

    $task->update(['checks_sha' => str_repeat('b', 40)]);
    expect($review->isDue($task->fresh()))->toBeTrue();
    pressReviewed($owner, $project, $task, commits: $old)->assertSessionHas('error', fn (string $error) => str_contains($error, 'newer commit'));
    expect(AuditEvent::where('action', 'task.reviewed')->count())->toBe(1);

    // Same notes: the review is recorded, but they aren't repeated anywhere.
    pressReviewed($owner, $project, $task);
    expect(AuditEvent::where('action', 'task.reviewed')->count())->toBe(2)->and(reviewCommentsSent())->toHaveCount(1)->and(notesInChat($task))->toHaveCount(1);

    // A follow-up plan changed them, so the new ones go out and say they replace the earlier ones.
    reviewPlan($task, 2, '1. Open the checkout.');
    $task->update(['checks_sha' => str_repeat('c', 40)]);
    pressReviewed($owner, $project, $task);
    expect(reviewCommentsSent())->toHaveCount(2)
        ->and(reviewCommentsSent()[1])->toContain('instead of the earlier ones')->toContain('Open the checkout.')
        ->and(notesInChat($task))->toHaveCount(2);
});

test('the card waits while another commit is on its way', function (array $state) {
    [$owner, $project, $task] = reviewTask($state);
    reviewFakeJira();

    $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))->assertOk()->assertDontSee('data-review-card', false);
    pressReviewed($owner, $project, $task)->assertSessionHas('error');
    expect(AuditEvent::where('action', 'task.reviewed')->exists())->toBeFalse();
})->with([
    'failing checks' => [['checks_state' => Task::CHECKS_FAILING]],
    'changes requested on GitHub' => [['pull_request_reviews' => ['ana' => ['state' => Task::REVIEW_CHANGES_REQUESTED, 'at' => '2026-12-23T09:00:00Z']]]],
    'a follow-up plan to approve' => [['status' => Task::STATUS_PLAN_READY]],
    'merged' => [['status' => Task::STATUS_MERGED]],
]);

test('a plan without testing notes is reviewed with nothing to post', function () {
    [$owner, $project, $task] = reviewTask(steps: null);
    reviewFakeJira();
    $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))->assertSee('has no testing notes')->assertDontSee('id="review-jira"', false);

    pressReviewed($owner, $project, $task)->assertSessionHas('status', fn (string $status) => str_contains($status, 'nothing to post'));

    expect(reviewCommentsSent())->toBe([])->and(notesInChat($task))->toBe([]);
});

test('only plan approvers of the team can record a review', function () {
    [, $project, $task, $organisation] = reviewTask();
    reviewFakeJira();
    $developer = User::factory()->create();
    $organisation->members()->attach($developer->id, ['role' => OrganisationRole::Developer]);
    $this->actingAs($developer)->get(route('projects.tasks.show', [$project, $task]))->assertOk()->assertDontSee('data-review-card', false);
    pressReviewed($developer, $project, $task)->assertForbidden();

    $outsider = User::factory()->create();
    Organisation::factory()->create()->members()->attach($outsider->id, ['role' => OrganisationRole::Owner]);
    expect(pressReviewed($outsider, $project, $task)->status())->toBeIn([403, 404])
        ->and(AuditEvent::where('action', 'task.reviewed')->exists())->toBeFalse()->and(reviewCommentsSent())->toBe([]);
});

test('Make changes sends what to change to the agent', function () {
    [$owner, $project, $task] = reviewTask();
    reviewFakeJira();
    Bus::fake([GenerateAgentReply::class]);

    $this->actingAs($owner)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Round the VAT up.'])->assertRedirect();

    $message = $task->messages()->where('role', TaskMessage::ROLE_USER)->latest('id')->first();
    expect($message->body)->toBe('Round the VAT up.')->and($message->fix_and_push)->toBeFalse();
    $this->get(route('projects.tasks.show', [$project, $task]))->assertDontSee('data-review-card', false);
});
