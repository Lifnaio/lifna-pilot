<?php

use App\Enums\OrganisationRole;
use App\Jobs\GenerateAgentReply;
use App\Jobs\ImplementApprovedPlan;
use App\Models\AiCredential;
use App\Models\AuditEvent;
use App\Models\GitLabConnection;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\TaskRepository;
use App\Models\User;
use App\Services\AI\AnthropicChat;
use App\Services\Repositories\RepositoryAccess;
use App\Services\Tasks\PlanSections;
use App\Services\Tasks\PlanService;
use App\Services\Tasks\TaskRepositories;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

const REMOVAL_ALONE = "## Summary\nReal thumbnails for videos.\n## acme/shop\nChange `src/shop.php`.\n## project/analytics\nNo change needed. It only reads the media table.";
const REMOVAL_UNSURE = "## Summary\nReal thumbnails for videos.\n## acme/shop\nChange `src/shop.php`.\n## project/analytics\nIt may need to know about thumbnails.";
const REMOVAL_CHANGES = "## Summary\nReal thumbnails for videos.\n## acme/shop\nChange `src/shop.php`.\n## project/analytics\nChange `src/Report.php`.";

/**
 * A task on acme/shop (GitHub) and project/analytics (GitLab, whose token only reads), with a plan. The GitLab repository
 * is the main one, as when a ticket was picked up on it by mistake, so it is also the first Pilot works on.
 *
 * @return array{0: User, 1: Project, 2: Task, 3: ProjectRepository, 4: ProjectRepository, 5: TaskPlan}
 */
function removalTask(string $body = REMOVAL_ALONE, string $status = TaskPlan::STATUS_APPROVED, array $scopes = ['read_api']): array
{
    $user = User::factory()->create(['name' => 'Sam']);
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => OrganisationRole::Developer, 'approves_plans' => true]);
    $organisation->aiCredentials()->create(['provider' => AiCredential::ANTHROPIC, 'api_key' => 'sk-ant-test-key', 'key_hint' => '-key']);
    $project = Project::factory()->for($organisation)->create();
    $shop = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop', 'github_repository_id' => 555]);
    $token = GitLabConnection::create(['organisation_id' => $organisation->id, 'user_id' => $user->id, 'host' => 'git.drupalcode.org', 'token' => 'glpat-x', 'token_hint' => '1',
        'gitlab_user_id' => 5, 'gitlab_username' => 'sam', 'scopes' => $scopes, 'verified_at' => now()]);
    $analytics = $project->repositories()->create(['provider' => ProjectRepository::PROVIDER_GITLAB, 'gitlab_connection_id' => $token->id, 'gitlab_host' => 'git.drupalcode.org',
        'gitlab_project_id' => 77, 'full_name' => 'project/analytics', 'default_branch' => '1.x', 'private' => false]);

    $task = Task::factory()->for($project)->create(['project_repository_id' => $analytics->id, 'created_by' => $user->id, 'title' => 'Video thumbnails',
        'status' => $status === TaskPlan::STATUS_APPROVED ? Task::STATUS_APPROVED : Task::STATUS_PLAN_READY]);
    app(TaskRepositories::class)->add($task, $shop, $user);
    $plan = $task->plans()->create(['version' => 1, 'body' => $body, 'status' => $status,
        ...($status === TaskPlan::STATUS_APPROVED ? ['decided_by' => $user->id, 'decided_at' => now()] : [])]);

    return [$user, $project, $task->fresh(), $shop, $analytics, $plan];
}

function removalFailed(Task $task): TaskMessage
{
    return $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_FAILED, 'error' => 'In project/analytics: The GitLab token can only read.']);
}

/** The agent's answers, in order. */
function removalClaude(array ...$contents): ArrayObject
{
    $sent = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler(array_map(fn (array $content) => new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'content' => [$content],
        'stop_reason' => $content['type'] === 'tool_use' ? 'tool_use' : 'end_turn', 'stop_sequence' => null,
        'usage' => ['input_tokens' => 100, 'output_tokens' => 50, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
    ])), $contents)));
    $stack->push(Middleware::history($sent));
    app()->instance(AnthropicChat::class, new AnthropicChat(new Client(['handler' => $stack])));

    return $sent;
}

function removalChooses(array $write): array
{
    return ['type' => 'tool_use', 'id' => 'toolu_choose', 'name' => 'choose_files', 'input' => ['read' => [], 'write' => $write, 'note' => '']];
}

function removalWritesShop(): array
{
    return [removalChooses(['src/shop.php']), ['type' => 'text', 'text' => json_encode(['files' => [['path' => 'src/shop.php', 'content' => "changed\n"]],
        'commit_message' => 'Add thumbnails', 'pull_request_title' => 'Add thumbnails', 'pull_request_body' => 'Thumbnails.', 'note' => ''])]];
}

function removalHosts(): void
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    config()->set('services.github', [...config('services.github'), 'app_id' => '12345', 'app_slug' => 'pilot', 'client_id' => 'Iv1', 'client_secret' => 'x',
        'private_key' => base64_encode($pem), 'api_url' => 'https://api.github.com', 'web_url' => 'https://github.com']);

    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test'], 201),
        'api.github.com/repos/acme/shop/git/ref/heads/*' => Http::response(['object' => ['sha' => 'head']]),
        'api.github.com/repos/acme/shop/git/trees/*' => Http::response(['truncated' => false, 'tree' => [['path' => 'src/shop.php', 'type' => 'blob', 'mode' => '100644']]]),
        'api.github.com/repos/acme/shop/contents/src/shop.php*' => Http::response("<?php\n"),
        'api.github.com/repos/acme/shop/git/commits/*' => Http::response(['tree' => ['sha' => 'tree0']]),
        'api.github.com/repos/acme/shop/git/trees' => Http::response(['sha' => 'tree1'], 201),
        'api.github.com/repos/acme/shop/git/commits' => Http::response(['sha' => 'commit1'], 201),
        'api.github.com/repos/acme/shop/git/refs' => Http::response(['ref' => 'refs/heads/x'], 201),
        'api.github.com/repos/acme/shop/pulls' => Http::response(['number' => 7, 'html_url' => 'https://github.com/acme/shop/pull/7', 'draft' => true], 201),
        'git.drupalcode.org/api/v4/projects/77/repository/branches/*' => Http::response(['commit' => ['id' => 'gl-head']]),
        'git.drupalcode.org/api/v4/projects/77/repository/tree*' => Http::response([]),
        '*' => Http::response(['message' => 'Not Found'], 404),
    ]);
}

function removeFromTask(User $user, Project $project, Task $task, ProjectRepository $repository)
{
    return test()->actingAs($user)->delete(route('projects.tasks.repositories.destroy', [$project, $task, $repository]));
}

test('a plan leaves a repository alone only when it says so plainly', function (string $section, bool $alone) {
    expect(PlanSections::leavesAlone("## acme/shop\nChange `src/shop.php`.\n## `project/analytics`\n{$section}\n## Risks\nChange `docs/x.md`.", 'project/analytics'))->toBe($alone);
})->with([
    ['No change needed. It only reads the table.', true],
    ['**No changes.**', true],
    ['No code changes are needed here.', true],
    ['Nothing to change here', true],
    ['No change needed, but add a column.', false],
    ['No schema change. Update the report.', false],
    ['No change needed. See `src/Report.php`.', false],
    ["No change needed.\n### Files\n- src/Report.php", false],
    ['It may need a look.', false],
    ['', false],
]);

test('a repository the plan leaves alone needs no write access and holds nothing up', function () {
    [$user, $project, $task, $shop, $analytics, $plan] = removalTask(status: TaskPlan::STATUS_PROPOSED);
    removalHosts();
    $sent = removalClaude(...removalWritesShop());

    $this->actingAs($user)->post(route('projects.tasks.plans.approve', [$project, $task, $plan]))->assertRedirect();

    expect($task->fresh()->status)->toBe(Task::STATUS_PR_OPEN)
        ->and($task->legIn($shop->id)->pull_request_number)->toBe(7)
        ->and(TaskRepository::where('project_repository_id', $analytics->id)->value('status'))->toBe(TaskRepository::STATUS_UNCHANGED)
        ->and($sent)->toHaveCount(2)
        ->and($task->messages()->reorder('id', 'desc')->first()->body)->toContain("**project/analytics**\n\nNothing to change here");
    // Only one repository changes, so reviewers aren't told to merge the other.
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/repos/acme/shop/pulls') && ! str_contains($r['body'], 'project/analytics'));
    Http::assertNotSent(fn ($r) => str_contains($r->url(), 'git.drupalcode.org'));
});

test('when the plan doesn\'t say, the agent looks before the read-only token is held against it', function () {
    [, , $task, $shop, , $plan] = removalTask(REMOVAL_UNSURE);
    removalHosts();
    removalClaude(removalChooses([]), ...removalWritesShop());
    $task->update(['status' => Task::STATUS_IMPLEMENTING]);

    ImplementApprovedPlan::dispatchSync($plan, $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_PENDING]));

    expect($task->fresh()->status)->toBe(Task::STATUS_PR_OPEN)
        ->and($task->legIn($shop->id)->pull_request_number)->toBe(7);
});

test('a repository that does need a change still stops on a read-only token, before anything is written', function (string $body, array $answers) {
    [, , $task, , , $plan] = removalTask($body);
    removalHosts();
    $sent = removalClaude(...$answers);
    $task->update(['status' => Task::STATUS_IMPLEMENTING]);

    ImplementApprovedPlan::dispatchSync($plan, $progress = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_PENDING]));

    expect($progress->fresh()->error)->toContain('In project/analytics: The GitLab token')->toContain('can only read')
        ->and($task->fresh()->status)->toBe(Task::STATUS_APPROVED)
        ->and($sent)->toHaveCount(count($answers));
    Http::assertNotSent(fn ($r) => $r->method() !== 'GET' && ! str_contains($r->url(), 'access_tokens'));
})->with([
    'the plan names a file there' => [REMOVAL_CHANGES, []],
    'the agent finds one' => [REMOVAL_UNSURE, [removalChooses(['src/Report.php'])]],
]);

test('Pilot knows before approval which repositories it can\'t write to', function () {
    [, , $task, , , $plan] = removalTask(REMOVAL_CHANGES, TaskPlan::STATUS_PROPOSED);
    $repositories = app(TaskRepositories::class);

    expect($repositories->cannotWrite($task, $plan)->pluck('full_name')->all())->toBe(['project/analytics']);

    $plan->update(['body' => REMOVAL_ALONE]);
    expect($repositories->cannotWrite($task, $plan))->toBeEmpty();

    $plan->update(['body' => REMOVAL_CHANGES]);
    GitLabConnection::query()->update(['scopes' => json_encode(['api'])]);
    expect($repositories->cannotWrite($task, $plan))->toBeEmpty();
});

test('removing a repository the approved plan leaves alone keeps the approval and carries on', function () {
    [$user, $project, $task, $shop, $analytics, $plan] = removalTask();
    $failed = removalFailed($task);
    removalHosts();
    removalClaude(...removalWritesShop());

    removeFromTask($user, $project, $task, $analytics)->assertRedirect()->assertSessionHas('status', 'project/analytics removed.');

    $task->refresh();
    expect($task->status)->toBe(Task::STATUS_PR_OPEN)
        ->and($task->project_repository_id)->toBe($shop->id)
        ->and($task->pull_request_number)->toBe(7)
        ->and($task->repositories()->pluck('full_name')->all())->toBe(['acme/shop'])
        ->and(TaskRepository::where('task_id', $task->id)->sole()->primary)->toBeTrue()
        ->and($plan->fresh()->status)->toBe(TaskPlan::STATUS_APPROVED)
        ->and($failed->fresh())->toBeNull()
        ->and($task->messages()->reorder('id')->first()->body)->toContain('I removed project/analytics')->toContain('its approval still stands')
        ->and(AuditEvent::where('action', 'task.repository_removed')->sole()->metadata)->toMatchArray(['repository' => 'project/analytics', 'main_is_now' => 'acme/shop']);
});

test('removing a repository the plan changes, or may change, needs a new plan and a fresh approval', function (string $body, string $status) {
    Bus::fake([GenerateAgentReply::class, ImplementApprovedPlan::class]);
    [$user, $project, $task, , $analytics, $plan] = removalTask($body, $status);
    $plan->approvers()->attach($user->id, ['created_at' => now()]);

    removeFromTask($user, $project, $task, $analytics)->assertRedirect()->assertSessionHas('status', fn ($text) => str_contains($text, 'needs approving again'));

    expect($plan->fresh()->status)->toBe(TaskPlan::STATUS_CHANGES_REQUESTED)
        ->and($plan->approvers()->count())->toBe(0)
        ->and($task->fresh()->status)->toBe(Task::STATUS_PLANNING)
        ->and($task->messages()->where('role', TaskMessage::ROLE_USER)->sole()->body)->toContain('Update the plan without it')
        ->and(AuditEvent::where('action', 'task.plan_approval_invalidated')->sole()->metadata)->toMatchArray(['reason' => 'repository_removed']);
    Bus::assertDispatchedAfterResponse(GenerateAgentReply::class);
    Bus::assertNotDispatchedAfterResponse(ImplementApprovedPlan::class);
})->with([
    'approved, names a file' => [REMOVAL_CHANGES, TaskPlan::STATUS_APPROVED],
    'approved, unclear' => [REMOVAL_UNSURE, TaskPlan::STATUS_APPROVED],
    'waiting, names a file' => [REMOVAL_CHANGES, TaskPlan::STATUS_PROPOSED],
]);

test('a waiting plan that leaves the repository alone still waits for approval, and nothing is built', function () {
    Bus::fake([GenerateAgentReply::class, ImplementApprovedPlan::class]);
    [$user, $project, $task, , $analytics, $plan] = removalTask(REMOVAL_ALONE, TaskPlan::STATUS_PROPOSED);

    removeFromTask($user, $project, $task, $analytics)->assertRedirect();

    expect($plan->fresh()->status)->toBe(TaskPlan::STATUS_PROPOSED)->and($task->fresh()->status)->toBe(Task::STATUS_PLAN_READY);
    Bus::assertNotDispatchedAfterResponse(GenerateAgentReply::class);
    Bus::assertNotDispatchedAfterResponse(ImplementApprovedPlan::class);
});

test('when the other repository is already written, removing the one that failed moves the task to review without writing again', function () {
    Bus::fake([GenerateAgentReply::class, ImplementApprovedPlan::class]);
    [$user, $project, $task, $shop, $analytics, $plan] = removalTask(REMOVAL_CHANGES);
    TaskRepository::where('project_repository_id', $shop->id)->update(['status' => Task::STATUS_PR_OPEN, 'branch' => 'pilot/x', 'pull_request_number' => 7,
        'pull_request_url' => 'https://github.com/acme/shop/pull/7', 'implemented_plan_id' => $plan->id]);
    $task->update(['open_pull_requests' => 1]);
    removalFailed($task);

    removeFromTask($user, $project, $task, $analytics)->assertRedirect();

    $task->refresh();
    expect($task->status)->toBe(Task::STATUS_PR_OPEN)
        ->and($task->pull_request_number)->toBe(7)
        ->and($task->branch)->toBe('pilot/x')
        ->and($task->hasOpenPullRequest())->toBeTrue()
        ->and($plan->fresh()->status)->toBe(TaskPlan::STATUS_APPROVED);
    Bus::assertNotDispatchedAfterResponse(ImplementApprovedPlan::class);
    Bus::assertNotDispatchedAfterResponse(GenerateAgentReply::class);
});

test('a repository can\'t be removed when that would lose work or leave the task without one', function (Closure $arrange, string $message) {
    Bus::fake([GenerateAgentReply::class, ImplementApprovedPlan::class]);
    [$user, $project, $task, $shop, $analytics] = removalTask();
    $arrange($task, $shop, $analytics);

    removeFromTask($user, $project, $task, $analytics)->assertSessionHas('error', fn ($error) => str_contains($error, $message));

    expect(TaskRepository::where('task_id', $task->id)->where('project_repository_id', $analytics->id)->exists())->toBeTrue();
})->with([
    'the only one' => [fn ($task, $shop) => TaskRepository::where('project_repository_id', $shop->id)->delete(), 'Add the right one first'],
    'its pull request is open' => [fn ($task, $shop, $analytics) => TaskRepository::where('project_repository_id', $analytics->id)->update(['status' => Task::STATUS_PR_OPEN, 'pull_request_number' => 3]), 'open pull request'],
    'part has merged' => [fn ($task, $shop) => TaskRepository::where('project_repository_id', $shop->id)->update(['status' => Task::STATUS_MERGED, 'pull_request_number' => 3]), 'already merged'],
    'Pilot is writing' => [fn ($task) => $task->update(['status' => Task::STATUS_IMPLEMENTING]), 'Stop it first'],
    'the agent is replying' => [fn ($task) => $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_PENDING]), 'finish replying'],
    'the task is done' => [fn ($task) => $task->update(['status' => Task::STATUS_MERGED]), 'finished'],
]);

test('viewers, other teams and repositories that aren\'t on the task get nowhere', function () {
    [, $project, $task, , $analytics] = removalTask();
    $viewer = User::factory()->create();
    $project->organisation->members()->attach($viewer->id, ['role' => OrganisationRole::Viewer]);
    [$outsider] = removalTask();
    $elsewhere = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/payroll']);

    removeFromTask($viewer, $project, $task, $analytics)->assertForbidden();
    removeFromTask($outsider, $project, $task, $analytics)->assertNotFound();
    removeFromTask($task->creator, $project, $task, $elsewhere)->assertNotFound();

    expect($task->repositories()->count())->toBe(2)->and(DB::table('task_removed_repositories')->count())->toBe(0);
});

test('people who couldn\'t open the task because of the repository still can\'t once it is removed', function () {
    Bus::fake([GenerateAgentReply::class, ImplementApprovedPlan::class]);
    [$user, $project, $task, $shop, $analytics] = removalTask();
    $project->organisation->forceFill(['repository_access' => RepositoryAccess::MODE_PROVIDER])->save();
    $colleague = User::factory()->create();
    $project->organisation->members()->attach($colleague->id, ['role' => OrganisationRole::Developer]);
    $grant = fn (User $person, ProjectRepository $repository) => DB::table('repository_access')->insert(['project_repository_id' => $repository->id, 'user_id' => $person->id, 'permission' => 'read', 'allowed' => true, 'checked_at' => now()]);
    $grant($user, $shop);
    $grant($user, $analytics);
    $grant($colleague, $shop);

    removeFromTask($user, $project, $task, $analytics)->assertRedirect()->assertSessionHas('status');

    expect(app(RepositoryAccess::class)->canSeeTask($colleague, $task->fresh()))->toBeFalse()
        ->and(app(RepositoryAccess::class)->canSeeTask($user, $task->fresh()))->toBeTrue();
    RepositoryAccess::actAs($colleague);
    expect(Task::query()->whereKey($task->id)->exists())->toBeFalse();
    RepositoryAccess::actAs($user);
    expect(Task::query()->whereKey($task->id)->exists())->toBeTrue();
    RepositoryAccess::actAs(null);
});

test('adding a repository after an approved plan failed sets that approval aside too', function () {
    Bus::fake([GenerateAgentReply::class, ImplementApprovedPlan::class]);
    [$user, $project, $task, , , $plan] = removalTask();
    $other = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/api']);

    app(PlanService::class)->addRepository($task, $other, $user);

    expect($plan->fresh()->status)->toBe(TaskPlan::STATUS_CHANGES_REQUESTED)->and($task->fresh()->status)->toBe(Task::STATUS_PLANNING);
});

/** Builds the approved plan now, with the repository that changes first in the merge order, as a person would put it. */
function removalBuild(Task $task, TaskPlan $plan, ProjectRepository $shop): TaskMessage
{
    TaskRepository::where('task_id', $task->id)->update(['merge_order' => 2]);
    TaskRepository::where('task_id', $task->id)->where('project_repository_id', $shop->id)->update(['merge_order' => 1]);
    $task->update(['status' => Task::STATUS_IMPLEMENTING]);
    $progress = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_PENDING]);
    ImplementApprovedPlan::dispatchSync($plan, $progress);

    return $progress->fresh();
}

function removalGivesUp(string $note): array
{
    return ['type' => 'tool_use', 'id' => 'toolu_choose', 'name' => 'choose_files', 'input' => ['read' => [], 'write' => [], 'note' => $note]];
}

test('a plan expects a change where it names files, unless it says nothing changes', function (string $section, bool $expected) {
    expect(PlanSections::expectsChange("## acme/shop\n{$section}\n## Risks\nSee `docs/x.md`.", 'acme/shop'))->toBe($expected);
})->with([
    ['Change `src/shop.php`.', true],
    ['No change needed, but update `src/shop.php`.', true],
    ['No change needed. `src/shop.php` already does this.', false],
    ['It may need a look.', false],
]);

test('when the agent writes nothing where the plan names files, the build says where and why, and trying again asks it again', function () {
    [, , $task, $shop, $analytics, $plan] = removalTask();
    removalHosts();
    $sent = removalClaude(removalGivesUp('I could not find the thumbnail field.'), ...removalWritesShop());

    $failed = removalBuild($task, $plan, $shop);

    expect($failed->error)->toContain('In acme/shop: ')->toContain('names 1 file')
        ->and($failed->body)->toBe('I could not find the thumbnail field.')
        ->and($task->fresh()->status)->toBe(Task::STATUS_APPROVED)
        ->and($task->legIn($shop->id)->leg->implemented_plan_id)->toBeNull()
        ->and((string) $sent[0]['request']->getBody())->toContain('The plan names files to change in acme/shop, so choose them')->not->toContain('If the plan needs no change in');

    $retried = removalBuild($task->fresh(), $plan, $shop);

    expect($retried->status)->toBe(TaskMessage::STATUS_COMPLETE)
        ->and($task->fresh()->status)->toBe(Task::STATUS_PR_OPEN)
        ->and($task->legIn($shop->id)->pull_request_number)->toBe(7);
});

test('a repository wrongly recorded as needing nothing is built when the plan names files in it', function () {
    [, , $task, $shop, , $plan] = removalTask();
    removalHosts();
    $sent = removalClaude(...removalWritesShop());
    // What an earlier attempt left behind when the agent stopped here and another repository then failed.
    TaskRepository::where('task_id', $task->id)->where('project_repository_id', $shop->id)
        ->update(['implemented_plan_id' => $plan->id, 'status' => TaskRepository::STATUS_UNCHANGED]);

    expect(removalBuild($task, $plan, $shop)->status)->toBe(TaskMessage::STATUS_COMPLETE)
        ->and($sent)->toHaveCount(2)
        ->and($task->legIn($shop->id)->pull_request_number)->toBe(7);
});

test('when no repository is changed, each one\'s own reason is shown', function () {
    $body = "## Summary\nReal thumbnails.\n## acme/shop\nFix the grid.\n## project/analytics\nCheck the report.";
    [, , $task, $shop, , $plan] = removalTask($body);
    removalHosts();
    removalClaude(removalGivesUp('The grid already works.'), removalGivesUp('The report is fine.'));

    $failed = removalBuild($task, $plan, $shop);

    expect($failed->error)->toContain('no file changes in any')
        ->and($failed->body)->toBe("**acme/shop**\n\nThe grid already works.\n\n**project/analytics**\n\nThe report is fine.");
});

test('a file named only to say it stays as it is doesn\'t stop the others', function () {
    [, , $task, $shop, $analytics, $plan] = removalTask("## Summary\nThumbnails.\n## acme/shop\nChange `src/shop.php`.\n## project/analytics\nNo change needed. `src/Report.php` only reads the table.");
    removalHosts();
    removalClaude(...[...removalWritesShop(), removalGivesUp('It only reads the table.')]);

    $built = removalBuild($task, $plan, $shop);

    expect($built->status)->toBe(TaskMessage::STATUS_COMPLETE)
        ->and($built->body)->toContain("**project/analytics**\n\nNothing to change here for this plan. It only reads the table.")
        ->and($task->legIn($analytics->id)->leg->status)->toBe(TaskRepository::STATUS_UNCHANGED);
});

function removalPage(User $user, Project $project, Task $task)
{
    // The page shows a plan under the message that proposed it.
    $task->plans()->whereNull('task_message_id')->get()->each(fn (TaskPlan $plan) => $plan->update(['task_message_id' => $task->messages()->create([
        'role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => 'Here is the plan.'])->id]));

    return test()->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertOk();
}

test('the task page offers to remove a repository the plan leaves alone, and says what happens', function () {
    [$user, $project, $task, $shop, $analytics] = removalTask(status: TaskPlan::STATUS_PROPOSED);

    removalPage($user, $project, $task)
        ->assertSee('data-left-alone', false)->assertSee('Nothing changes in project/analytics')->assertDontSee('Nothing changes in acme/shop')
        ->assertSee('No changes')->assertDontSee('data-cannot-write', false)
        ->assertSee('id="remove-repository-'.$analytics->id.'"', false)->assertSee('id="remove-repository-'.$shop->id.'"', false)
        ->assertSee(route('projects.tasks.repositories.destroy', [$project, $task, $analytics]), false)
        ->assertSee('Plan v1 changes nothing there, so the plan stays as it is.')
        ->assertSee('Nothing is written until the plan is approved.');

    removeFromTask($user, $project, $task, $analytics)->assertRedirect();
    removalPage($user, $project, $task->fresh())->assertDontSee('data-left-alone', false)->assertDontSee('id="remove-repository-', false);
});

test('a plan that needs a repository Pilot can only read warns before approval', function () {
    [$user, $project, $task] = removalTask(REMOVAL_CHANGES, TaskPlan::STATUS_PROPOSED);

    removalPage($user, $project, $task)->assertSee('data-cannot-write', false)->assertSee('open a merge request in project/analytics')
        ->assertDontSee('data-left-alone', false);

    GitLabConnection::query()->first()->update(['scopes' => ['api']]);
    removalPage($user, $project, $task)->assertDontSee('data-cannot-write', false);
});

test('a build that stopped in a repository offers to remove that one beside Try again', function () {
    [$user, $project, $task] = removalTask(REMOVAL_CHANGES);
    removalPage($user, $project, $task);
    removalFailed($task);

    removalPage($user, $project, $task)->assertSee('Try again')->assertSee('Remove project/analytics')->assertDontSee('Remove acme/shop</', false)
        ->assertSee('Plan v1 may change something there, so Pilot writes a new plan without it.');
});

test('nobody is offered a removal that would be refused', function (Closure $arrange) {
    [$user, $project, $task] = removalTask();
    $arrange($task, $user);

    removalPage($user, $project, $task->fresh())->assertDontSee('data-lifna-open="remove-repository-', false)->assertDontSee('id="remove-repository-', false);
})->with([
    'viewer' => [fn (Task $task, User $user) => $task->project->organisation->members()->updateExistingPivot($user->id, ['role' => OrganisationRole::Viewer])],
    'building' => [function (Task $task) {
        $task->update(['status' => Task::STATUS_IMPLEMENTING]);
        $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_PENDING]);
    }],
    'finished' => [fn (Task $task) => $task->update(['status' => Task::STATUS_MERGED])],
]);

test('removing a repository the plan names files in needs approval again, even if an earlier build recorded it as unchanged', function () {
    [$user, $project, $task, , $analytics, $plan] = removalTask(REMOVAL_CHANGES);
    TaskRepository::where('project_repository_id', $analytics->id)->update(['implemented_plan_id' => $plan->id, 'status' => TaskRepository::STATUS_UNCHANGED]);
    Bus::fake();

    removeFromTask($user, $project, $task, $analytics)->assertRedirect();

    expect($plan->fresh()->status)->not->toBe(TaskPlan::STATUS_APPROVED);
    Bus::assertNotDispatchedAfterResponse(ImplementApprovedPlan::class);
});
