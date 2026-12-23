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
use App\Services\Tasks\TaskRepositories;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** A Jira task with an open pull request and an approved plan with test steps, on the default workflow, which only suggests ticket updates. */
function reviewTask(array $task = [], bool $testStepComments = true, ?string $steps = '1. Open the basket.'): array
{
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

/** Jira answering comments with $status, and GitHub and GitLab answering from config('testing.*'), which a test can change as it goes. */
function reviewFakeJira(int $status = 201): void
{
    config()->set('testing.jira_status', $status);
}

function reviewGitHubHead(string $sha, string $repository = 'shop'): void
{
    config()->set("testing.heads.{$repository}", $sha);
}

beforeEach(function () {
    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $pem);
    config()->set('services.github', [...config('services.github'), 'app_id' => '12345', 'app_slug' => 'pilot', 'client_id' => 'Iv1', 'client_secret' => 'x',
        'private_key' => base64_encode($pem), 'api_url' => 'https://api.github.com', 'web_url' => 'https://github.com']);
    config()->set('testing', ['jira_status' => 201, 'heads' => ['shop' => str_repeat('a', 40), 'api' => str_repeat('d', 40)], 'pr' => [], 'checks' => [], 'github_status' => 200, 'mr' => []]);

    Http::preventStrayRequests();
    Http::fake([
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/SHOP-12/comment*' => function (Request $request) {
            if ($request->method() === 'GET') {
                return Http::response(['comments' => $found = config('testing.jira_comments', []), 'total' => count($found)]);
            }
            value(config('testing.jira_meanwhile'));

            return Http::response(['id' => '901'], config('testing.jira_status'));
        },
        'api.atlassian.com/*' => Http::response([], 404),
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test'], 201),
        'api.github.com/repos/acme/*' => function (Request $request) {
            [$name, $rest] = explode('/', Str::after((string) parse_url($request->url(), PHP_URL_PATH), '/repos/acme/'), 2);

            return match (true) {
                (bool) preg_match('#^pulls/\d+$#', $rest) => value(function () use ($name) {
                    value(config('testing.meanwhile'));

                    return Http::response(['state' => 'open', 'merged' => false, 'mergeable' => true, 'head' => ['sha' => config("testing.heads.{$name}"), 'ref' => 'x'], 'base' => ['ref' => 'main'], ...config('testing.pr')], config('testing.github_status'));
                }),
                str_contains($rest, '/check-runs') => Http::response(['check_runs' => config('testing.checks')]),
                str_contains($rest, '/annotations'), str_contains($rest, '/comments'), str_contains($rest, '/reviews') => Http::response([]),
                default => Http::response(['object' => ['sha' => 'base']]),
            };
        },
        'gitlab.example/api/v4/projects/77/merge_requests/7' => fn () => Http::response(['state' => 'opened', 'draft' => false, 'sha' => str_repeat('a', 40), ...config('testing.mr')], config('testing.gitlab_status', 200)),
    ]);
});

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
        ->and(notesInChat($task))->toBe(["**Testing notes**\n\n1. Open the basket."])
        ->and(AuditEvent::where('action', 'task.reviewed')->sole()->metadata)->toMatchArray(['pull_request' => 7, 'commits' => ['acme/shop' => str_repeat('a', 40)]])
        ->and(AuditEvent::where('action', 'task.reviewed')->sole()->actor_id)->toBe($owner->id);
    $page()->assertDontSee('data-review-card', false)->assertSee('You reviewed the change at aaaaaaa.')->assertSee('The testing notes were posted to SHOP-12.');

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

    pressReviewed($owner, $project, $task)->assertSessionHas('status', fn (string $status) => str_contains($status, 'You can retry without reviewing again'));

    expect(notesInChat($task))->toBe(["**Testing notes**\n\n1. Open the basket."])
        ->and($task->messages()->where('body', 'like', "%couldn't update SHOP-12 in Jira for \"pull request reviewed\"%")->exists())->toBeTrue();
});

test('a new commit asks for a review again, and a review of the older commit is refused', function () {
    [$owner, $project, $task] = reviewTask();
    reviewFakeJira();
    $review = app(PullRequestReview::class);
    $old = $review->fingerprint($task->fresh());
    pressReviewed($owner, $project, $task);
    expect($review->isDue($task->fresh(), $owner))->toBeFalse();

    $task->update(['checks_sha' => str_repeat('b', 40)]);
    reviewGitHubHead(str_repeat('b', 40));
    expect($review->isDue($task->fresh(), $owner))->toBeTrue();
    pressReviewed($owner, $project, $task, commits: $old)->assertSessionHas('error', fn (string $error) => str_contains($error, 'code has changed'));
    expect(AuditEvent::where('action', 'task.reviewed')->count())->toBe(1);

    // Same notes: the review is recorded, but they aren't repeated anywhere.
    pressReviewed($owner, $project, $task);
    expect(AuditEvent::where('action', 'task.reviewed')->count())->toBe(2)->and(reviewCommentsSent())->toHaveCount(1)->and(notesInChat($task))->toHaveCount(1);

    // A follow-up plan changed them, so the new ones go out and say they replace the earlier ones.
    reviewPlan($task, 2, '1. Open the checkout.');
    $task->update(['checks_sha' => str_repeat('c', 40)]);
    reviewGitHubHead(str_repeat('c', 40));
    pressReviewed($owner, $project, $task);
    expect(reviewCommentsSent())->toHaveCount(2)
        ->and(reviewCommentsSent()[1])->toContain('instead of the earlier ones')->toContain('Open the checkout.')
        ->and(notesInChat($task))->toHaveCount(2);
});

test('the card waits while another commit is on its way', function (array $state) {
    [$owner, $project, $task] = reviewTask($state);
    if (($state['checks_state'] ?? null) === Task::CHECKS_FAILING) {
        Bus::fake();
        config()->set('testing.checks', [['id' => 1, 'name' => 'pest', 'status' => 'completed', 'conclusion' => 'failure']]);
    }

    $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))->assertOk()->assertDontSee('data-review-card', false);
    pressReviewed($owner, $project, $task)->assertSessionHas('error');
    expect(AuditEvent::where('action', 'task.reviewed')->exists())->toBeFalse();
})->with([
    'failing checks' => [['checks_state' => Task::CHECKS_FAILING]],
    'changes requested on GitHub' => [['pull_request_reviews' => ['ana' => ['state' => Task::REVIEW_CHANGES_REQUESTED, 'at' => '2026-12-23T09:00:00Z']]]],
    'a follow-up plan to approve' => [['status' => Task::STATUS_PLAN_READY]],
    'merged' => [['status' => Task::STATUS_MERGED]],
    'archived' => [['archived_at' => '2026-12-23 09:00:00']],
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

test('the commit GitHub has now is what counts, not the one Pilot last heard about', function () {
    [$owner, $project, $task] = reviewTask();
    // Someone pushed and no webhook arrived: the page and the task still say commit a.
    reviewGitHubHead(str_repeat('e', 40));

    pressReviewed($owner, $project, $task)->assertSessionHas('error', fn (string $error) => str_contains($error, 'code has changed'));
    expect(AuditEvent::where('action', 'task.reviewed')->exists())->toBeFalse()->and(reviewCommentsSent())->toBe([])
        ->and($task->fresh()->checks_sha)->toBe(str_repeat('e', 40));

    // The reloaded page names the new commit, so the same press now works.
    pressReviewed($owner, $project, $task)->assertSessionHas('status');
    expect(AuditEvent::where('action', 'task.reviewed')->sole()->metadata['commits'])->toBe(['acme/shop' => str_repeat('e', 40)]);
});

test('nothing is recorded when GitHub can\'t confirm the commit', function (array $world) {
    [$owner, $project, $task] = reviewTask();
    config()->set($world);

    pressReviewed($owner, $project, $task)->assertSessionHas('error', fn (string $error) => str_contains($error, 'nothing was recorded'));
    expect(AuditEvent::where('action', 'task.reviewed')->exists())->toBeFalse()->and(notesInChat($task))->toBe([])->and(reviewCommentsSent())->toBe([]);
})->with([
    'GitHub is down' => [['testing.github_status' => 503]],
    'the pull request is gone' => [['testing.github_status' => 404]],
    'no commit in the answer' => [['testing.heads.shop' => null]],
    'the GitHub App is not set up' => [['services.github.app_id' => null]],
]);

test('what GitHub says now can rule a review out', function (array $world, string $reason) {
    [$owner, $project, $task] = reviewTask();
    Bus::fake();
    config()->set($world);

    pressReviewed($owner, $project, $task)->assertSessionHas('error', fn (string $error) => str_contains($error, $reason));
    expect(AuditEvent::where('action', 'task.reviewed')->exists())->toBeFalse();
})->with([
    'conflicts' => [['testing.pr' => ['mergeable' => false]], 'merge conflicts'],
    'merged a moment ago' => [['testing.pr' => ['state' => 'closed', 'merged' => true, 'merged_at' => '2026-12-23T10:00:00Z']], 'merged or closed'],
    'a check that has just failed' => [['testing.checks' => [['id' => 1, 'name' => 'pest', 'status' => 'completed', 'conclusion' => 'failure']]], 'checks are failing'],
]);

test('people and states that can\'t review are refused on the server too', function (Closure $arrange, string $reason) {
    [$owner, $project, $task] = reviewTask();
    $arrange($task, $owner);

    $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))->assertOk()->assertDontSee('data-review-card', false);
    pressReviewed($owner, $project, $task)->assertSessionHas('error', fn (string $error) => str_contains($error, $reason));
    expect(AuditEvent::where('action', 'task.reviewed')->exists())->toBeFalse()->and(reviewCommentsSent())->toBe([]);
})->with([
    'the person testing it' => [fn (Task $task, User $owner) => $task->update(['tester_id' => $owner->id]), 'asked to test'],
    'a plan waiting while the pull request is open' => [fn (Task $task) => reviewPlan($task, 2, null)->update(['status' => TaskPlan::STATUS_PROPOSED]), 'Plan v2 is waiting'],
    'Pilot still writing a reply' => [fn (Task $task) => $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_PENDING]), 'still working'],
]);

test('two people pressing Reviewed at once record one review and post the notes once', function () {
    [$owner, $project, $task, $organisation] = reviewTask();
    $other = User::factory()->create();
    $organisation->members()->attach($other->id, ['role' => OrganisationRole::Admin]);
    $review = app(PullRequestReview::class);
    $page = $review->fingerprint($task->fresh());
    $nested = false;
    // The second person's whole request happens while the first is still asking GitHub.
    config()->set('testing.meanwhile', function () use ($review, $task, $other, $page, &$nested) {
        if (! $nested) {
            $nested = true;
            $review->record($task->fresh(), $other, $page, true);
        }
    });

    expect(fn () => $review->record($task->fresh(), $owner, $page, true))->toThrow(InvalidArgumentException::class, 'already been reviewed');
    expect($nested)->toBeTrue()
        ->and(AuditEvent::where('action', 'task.reviewed')->sole()->actor_id)->toBe($other->id)
        ->and(notesInChat($task))->toHaveCount(1)->and(reviewCommentsSent())->toHaveCount(1);
});

test('notes Jira refused can be retried without another review, and are never sent twice', function () {
    [$owner, $project, $task, $organisation] = reviewTask();
    reviewFakeJira(400);
    pressReviewed($owner, $project, $task);
    reviewFakeJira();
    $page = fn () => $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))->assertOk();
    $page()->assertSee('Retry posting to Jira')->assertDontSee('data-review-card', false);

    $developer = User::factory()->create();
    $organisation->members()->attach($developer->id, ['role' => OrganisationRole::Developer]);
    $this->actingAs($developer)->post(route('projects.tasks.review.jira', [$project, $task]))->assertForbidden();
    expect($task->plans()->sole()->test_steps_posted_at)->toBeNull();

    $this->actingAs($owner)->post(route('projects.tasks.review.jira', [$project, $task]))->assertSessionHas('status', 'The testing notes are now on SHOP-12.');
    $this->post(route('projects.tasks.review.jira', [$project, $task]))->assertSessionHas('status', 'There are no testing notes waiting to go to Jira.');

    expect(AuditEvent::where('action', 'task.reviewed')->count())->toBe(1)
        ->and(AuditEvent::where('action', 'jira.test_steps_commented')->sole()->metadata)->toMatchArray(['key' => 'SHOP-12', 'version' => 1])
        ->and($task->plans()->sole()->test_steps_posted_at)->not->toBeNull();
    $page()->assertDontSee('Retry posting to Jira');
});

test('retry is not offered to someone who left the Jira box unticked', function () {
    [$owner, $project, $task] = reviewTask();
    pressReviewed($owner, $project, $task, jira: false);

    $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))->assertDontSee('Retry posting to Jira');
    $this->post(route('projects.tasks.review.jira', [$project, $task]))->assertSessionHas('status', 'There are no testing notes waiting to go to Jira.');
    expect(reviewCommentsSent())->toBe([]);
});

test('the notes come from the plan that has them, and a later Move to UAT sends a newer plan\'s', function () {
    [$owner, $project, $task] = reviewTask();
    // The follow-up changed nothing a tester would check, so version 1's notes still describe the change.
    reviewPlan($task, 2, null);
    pressReviewed($owner, $project, $task);
    expect(AuditEvent::where('action', 'task.reviewed')->sole()->metadata['notes_version'])->toBe(1);

    reviewPlan($task, 3, '1. Open the checkout.');
    app(JiraFollowThrough::class)->moveToUat($task->fresh(), $owner);
    app(JiraFollowThrough::class)->moveToUat($task->fresh(), $owner);
    expect(reviewCommentsSent())->toHaveCount(2)->and(reviewCommentsSent()[1])->toContain('Open the checkout.');
});

test('a task in several repositories is reviewed only when every one is as the reviewer saw it', function () {
    [$owner, $project, $task] = reviewTask();
    $api = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/api', 'github_repository_id' => 556]);
    app(TaskRepositories::class)->add($task->fresh(), $api, $owner);
    $task->fresh()->legs()->each(fn (Task $leg) => $leg->update(['status' => Task::STATUS_PR_OPEN, 'branch' => 'pilot/task-vat',
        'pull_request_number' => $leg->repository->is($api) ? 12 : 7, 'pull_request_url' => 'https://github.com/x', 'checks_state' => Task::CHECKS_PASSING,
        'checks_sha' => $leg->repository->is($api) ? str_repeat('d', 40) : str_repeat('a', 40)]));
    $task->plans()->update(['status' => TaskPlan::STATUS_APPROVED]);
    $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))->assertSee('Review the 2 pull requests');

    reviewGitHubHead(str_repeat('f', 40), 'api');
    pressReviewed($owner, $project, $task)->assertSessionHas('error', fn (string $error) => str_contains($error, 'code has changed'));
    expect(AuditEvent::where('action', 'task.reviewed')->exists())->toBeFalse();

    pressReviewed($owner, $project, $task)->assertSessionHas('status');
    expect(AuditEvent::where('action', 'task.reviewed')->sole()->metadata['commits'])->toEqual(['acme/api' => str_repeat('f', 40), 'acme/shop' => str_repeat('a', 40)])
        ->and(app(PullRequestReview::class)->isDue($task->fresh(), $owner))->toBeFalse();
});

/** The same task on a GitLab repository, whose merge request GitLab describes from config('testing.mr'). */
function reviewOnGitLab(User $owner, Project $project, Task $task): void
{
    config()->set('pilot.gitlab.hosts', ['gitlab.example']);
    $connection = $project->organisation->gitlabConnections()->create(['user_id' => $owner->id, 'host' => 'gitlab.example', 'token' => 'glpat-abcdefghijklmnop-9911', 'token_hint' => '9911',
        'gitlab_user_id' => 501, 'gitlab_username' => 'sam', 'scopes' => ['api'], 'verified_at' => now()]);
    $repository = $project->repositories()->create(['provider' => ProjectRepository::PROVIDER_GITLAB, 'gitlab_connection_id' => $connection->id, 'gitlab_host' => 'gitlab.example',
        'gitlab_project_id' => 77, 'full_name' => 'acme/site', 'default_branch' => 'main', 'private' => false]);
    $task->repositories()->detach();
    $task->update(['project_repository_id' => $repository->id, 'checks_state' => null, 'checks_sha' => null]);
}

test('a GitLab merge request is reviewed against the commit GitLab has', function () {
    [$owner, $project, $task] = reviewTask();
    reviewOnGitLab($owner, $project, $task);
    // Opening the page reads the commit, which Pilot didn't keep for GitLab before.
    $this->actingAs($owner)->get(route('projects.tasks.show', [$project, $task]))->assertSee('Review merge request !7');

    config()->set('testing.mr', ['sha' => str_repeat('b', 40)]);
    pressReviewed($owner, $project, $task)->assertSessionHas('error', fn (string $error) => str_contains($error, 'code has changed'));
    pressReviewed($owner, $project, $task)->assertSessionHas('status');
    expect(AuditEvent::where('action', 'task.reviewed')->sole()->metadata['commits'])->toBe(['acme/site' => str_repeat('b', 40)])->and(reviewCommentsSent())->toHaveCount(1);
});

test('GitLab can rule a review out, and nothing is recorded when it can\'t be read', function (array $world, string $reason) {
    [$owner, $project, $task] = reviewTask();
    reviewOnGitLab($owner, $project, $task);
    config()->set($world);

    pressReviewed($owner, $project, $task)->assertSessionHas('error', fn (string $error) => str_contains($error, $reason));
    expect(AuditEvent::where('action', 'task.reviewed')->exists())->toBeFalse()->and(reviewCommentsSent())->toBe([]);
})->with([
    'conflicts' => [['testing.mr' => ['has_conflicts' => true]], 'merge conflicts'],
    'a failed pipeline' => [['testing.mr' => ['head_pipeline' => ['status' => 'failed', 'sha' => str_repeat('a', 40)]]], 'failing pipeline'],
    'merged' => [['testing.mr' => ['state' => 'merged', 'merged_at' => '2026-12-23T10:00:00Z']], 'merged or closed'],
    'GitLab is down' => [['testing.gitlab_status' => 502], 'nothing was recorded'],
]);

test('when Jira doesn\'t answer, a retry looks on the ticket before posting again', function () {
    [$owner, $project, $task] = reviewTask();
    reviewFakeJira(503);
    pressReviewed($owner, $project, $task);
    reviewFakeJira();

    // Jira may still be saving the first one, so nothing is sent yet.
    $retry = fn () => $this->actingAs($owner)->post(route('projects.tasks.review.jira', [$project, $task]));
    $retry()->assertSessionHas('status', fn (string $status) => str_contains($status, 'Try again in two minutes'));
    expect(reviewCommentsSent())->toHaveCount(1);

    // It had saved it: the comment carries this delivery's token, so it is recorded and not posted again.
    $this->travel(2)->minutes();
    config()->set('testing.jira_comments', [['id' => '777', 'properties' => [['key' => JiraClient::PILOT_COMMENT_PROPERTY, 'value' => ['posted' => true, 'delivery' => $task->jiraDeliveries()->sole()->token]]]]]);
    $retry()->assertSessionHas('status', 'The testing notes are now on SHOP-12.');
    expect(reviewCommentsSent())->toHaveCount(1)->and($task->jiraDeliveries()->sole()->jira_comment_id)->toBe('777');
});

test('Reviewed, Move to UAT and Send to Jira together post the notes once', function () {
    [$owner, $project, $task] = reviewTask();
    $once = false;
    config()->set('testing.jira_meanwhile', function () use ($task, $owner, &$once) {
        if (! $once) {
            $once = true;
            app(JiraFollowThrough::class)->moveToUat($task->fresh(), $owner);
            app(JiraFollowThrough::class)->catchUp($task->fresh(), $owner);
        }
    });

    pressReviewed($owner, $project, $task)->assertSessionHas('status', 'Your review is recorded. The testing notes are in the conversation and on SHOP-12.');
    expect($once)->toBeTrue()->and(reviewCommentsSent())->toHaveCount(1)->and($task->fresh()->messages()->where('body', 'like', '%couldn\'t update%')->exists())->toBeFalse();
});
