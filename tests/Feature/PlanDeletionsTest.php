<?php

use App\Enums\OrganisationRole;
use App\Models\AiCredential;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\User;
use App\Services\AI\AnthropicChat;
use App\Services\Tasks\ConflictResolver;
use App\Services\Tasks\PlanLimits;
use App\Services\Tasks\PlanSections;
use App\Services\Tasks\PlanService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

const DELETION_PLAN = "Remove the thumbnail module.\n\n## Files to delete\n\n- `web/modules/custom/thumb/thumb.info.yml`: nothing uses it, see `web/README.md`\n- `web/modules/custom/thumb/src/Thumb.php`\n\n## Risks\n\n- `web/README.md` stays.";

/** A task on acme/shop, with the plan waiting for approval when one is given. */
function deletionTask(?string $plan = DELETION_PLAN, bool $gitlab = false): array
{
    $user = User::factory()->create(['name' => 'Sam']);
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => OrganisationRole::Developer, 'approves_plans' => true]);
    $organisation->aiCredentials()->create(['provider' => AiCredential::ANTHROPIC, 'api_key' => 'sk-ant-test-key', 'key_hint' => '-key']);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop', 'github_repository_id' => 555]);

    if ($gitlab) {
        $connection = $organisation->gitlabConnections()->create(['user_id' => $user->id, 'host' => 'git.drupalcode.org', 'token' => 'glpat-abcdefghijklmnop', 'token_hint' => 'mnop',
            'gitlab_user_id' => 1, 'gitlab_username' => 'sam', 'scopes' => ['api'], 'verified_at' => now()]);
        $repository->update(['provider' => 'gitlab', 'github_installation_id' => null, 'github_repository_id' => null, 'gitlab_connection_id' => $connection->id, 'gitlab_host' => 'git.drupalcode.org', 'gitlab_project_id' => 77]);
    }

    $task = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'created_by' => $user->id, 'title' => 'Remove thumbnails', 'description' => 'x',
        'status' => $plan === null ? Task::STATUS_PLANNING : Task::STATUS_PLAN_READY]);
    if ($plan !== null) {
        $task->plans()->create(['version' => 1, 'body' => $plan]);
    }

    return [$user, $project, $task->fresh()];
}

function deletionReply(array $content, string $stop = 'end_turn'): Response
{
    return new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'content' => $content, 'stop_reason' => $stop, 'stop_sequence' => null,
        'usage' => ['input_tokens' => 100, 'output_tokens' => 50, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
    ]));
}

function deletionText(string $text): Response
{
    return deletionReply([['type' => 'text', 'text' => $text]]);
}

function deletionChoice(array $delete, array $write = [], string $note = ''): Response
{
    return deletionReply([['type' => 'tool_use', 'id' => 'toolu_choose', 'name' => 'choose_files', 'input' => ['read' => [], 'write' => $write, 'delete' => $delete, 'note' => $note]]], 'tool_use');
}

function deletionFiles(array $files): Response
{
    return deletionText(json_encode(['files' => collect($files)->map(fn ($content, $path) => ['path' => $path, 'content' => $content])->values()->all(), 'edits' => [],
        'commit_message' => 'Move it', 'pull_request_title' => 'Move it', 'pull_request_body' => 'Moves it.', 'note' => '']));
}

/** The builder saying why it left alone the other file DELETION_PLAN names. */
function deletionLeaves(): Response
{
    return deletionText(json_encode(['paths' => [], 'leave' => [['path' => 'web/README.md', 'reason' => 'It stays.']]]));
}

function deletionClaude(Response ...$responses): ArrayObject
{
    $sent = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($sent));
    app()->instance(AnthropicChat::class, new AnthropicChat(new Client(['handler' => $stack])));

    return $sent;
}

function deletionSent(ArrayObject $sent, int $index): array
{
    return json_decode((string) $sent[$index]['request']->getBody(), true);
}

function approveDeletion(User $user, Project $project, Task $task): TaskMessage
{
    test()->actingAs($user)->post(route('projects.tasks.plans.approve', [$project, $task, $task->latestPlan()]))->assertRedirect();

    return $task->messages()->reorder('id', 'desc')->first();
}

beforeEach(function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    config()->set('services.github', [...config('services.github'), 'app_id' => '12345', 'app_slug' => 'pilot', 'client_id' => 'Iv1', 'client_secret' => 'x',
        'private_key' => base64_encode($pem), 'api_url' => 'https://api.github.com', 'web_url' => 'https://github.com']);

    $entry = fn (string $name, string $type = 'file') => ['name' => $name, 'type' => $type, 'size' => 10];
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test'], 201),
        'api.github.com/repos/acme/shop/git/ref/heads/*' => Http::response(['object' => ['sha' => 'base123']]),
        'api.github.com/repos/acme/shop/contents/web/modules/custom/thumb?*' => fn () => Http::response(config('testing.folder', [$entry('thumb.info.yml'), $entry('src', 'dir')])),
        'api.github.com/repos/acme/shop/contents/web/modules/custom/thumb/src?*' => fn () => config('testing.folder') === null ? Http::response([$entry('Thumb.php')]) : Http::response('', 404),
        'api.github.com/repos/acme/shop/contents/*' => Http::response('', 404),
        'api.github.com/repos/acme/shop/git/commits/*' => Http::response(['tree' => ['sha' => 'tree000']]),
        'api.github.com/repos/acme/shop/git/trees' => Http::response(['sha' => 'tree111'], 201),
        'api.github.com/repos/acme/shop/git/commits' => Http::response(['sha' => 'commit222'], 201),
        'api.github.com/repos/acme/shop/git/refs' => Http::response(['ref' => 'x'], 201),
        'api.github.com/repos/acme/shop/git/refs/heads/*' => Http::response(['ref' => 'x']),
        'api.github.com/repos/acme/shop/pulls' => Http::response(['number' => 7, 'html_url' => 'https://github.com/acme/shop/pull/7'], 201),
        'api.github.com/repos/acme/shop/issues/7/comments' => Http::response(['id' => 1], 201),
        'git.drupalcode.org/api/v4/projects/77/repository/branches/*' => Http::response(['commit' => ['id' => 'base123']]),
        'git.drupalcode.org/api/v4/projects/77/repository/tree*' => fn ($r) => Http::response(match (true) {
            str_contains(urldecode($r->url()), 'path=web/modules/custom/thumb/src') => [['name' => 'Thumb.php', 'type' => 'blob']],
            str_contains(urldecode($r->url()), 'path=web/modules/custom/thumb&') => [['name' => 'thumb.info.yml', 'type' => 'blob'], ['name' => 'src', 'type' => 'tree']],
            default => [],
        }),
        'git.drupalcode.org/api/v4/projects/77/repository/commits' => Http::response(['id' => 'commit222abcdef'], 201),
        'git.drupalcode.org/api/v4/projects/77/merge_requests' => Http::response(['iid' => 5, 'web_url' => 'https://git.drupalcode.org/project/shop/-/merge_requests/5'], 201),
        '*' => Http::response('', 404),
    ]);
});

test('only the path each bullet under "Files to delete" starts with is a deletion', function () {
    expect(PlanSections::deletions(DELETION_PLAN))->toBe(['web/modules/custom/thumb/thumb.info.yml', 'web/modules/custom/thumb/src/Thumb.php'])
        ->and(PlanSections::deletions("Delete `a/b.php`.\n\n## Files\n- `c/d.php`"))->toBe([])
        ->and(PlanSections::deletions("## Files to delete\n- None"))->toBe([])
        ->and(PlanSections::deletions("## Files to delete\n- `./.eslintrc.js`"))->toBe(['.eslintrc.js'])
        ->and(PlanSections::deletions("```\n## Files to delete\n- `a.php`\n```"))->toBe([]);

    $across = "## acme/shop\nx\n### Files to delete\n- `a/a.php`\n## acme/api\n### Files to delete\n- `b/b.php`";
    expect(PlanSections::deletions($across, 'acme/api'))->toBe(['b/b.php'])
        ->and(PlanSections::expectsChange($across, 'acme/api'))->toBeTrue()
        ->and(PlanSections::leavesAlone("## acme/api\nNo change needed.\n### Files to delete\n- `Makefile`", 'acme/api'))->toBeFalse();
});

test('an approved deletion is one commit that deletes exactly the listed files, and the pull request names them', function () {
    [$user, $project, $task] = deletionTask();
    $sent = deletionClaude(deletionChoice(['web/modules/custom/thumb/thumb.info.yml', 'web/modules/custom/thumb/src/Thumb.php']), deletionLeaves());

    $message = approveDeletion($user, $project, $task);

    expect($message->error)->toBeNull()
        ->and($message->body)->toContain('`web/modules/custom/thumb/src/Thumb.php` (deleted)')
        ->and($task->fresh()->status)->toBe(Task::STATUS_PR_OPEN)
        ->and($sent)->toHaveCount(2)
        ->and(deletionSent($sent, 0)['system'][0]['text'])->toContain('only those the approved plan lists for this repository under "Files to delete": web/modules/custom/thumb/thumb.info.yml');

    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/git/trees') && $r['base_tree'] === 'tree000' && $r['tree'] === [
        ['path' => 'web/modules/custom/thumb/thumb.info.yml', 'mode' => '100644', 'type' => 'blob', 'sha' => null],
        ['path' => 'web/modules/custom/thumb/src/Thumb.php', 'mode' => '100644', 'type' => 'blob', 'sha' => null],
    ]);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/git/commits') && $r['message'] === 'Delete 2 files');
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/pulls') && str_contains($r['body'], "**Files deleted, as listed in the approved plan:**\n- `web/modules/custom/thumb/thumb.info.yml`"));
});

test('a follow-up deletes files on the open pull request\'s branch and says so there', function () {
    [$user, $project, $task] = deletionTask();
    $task->update(['branch' => 'pilot/task-1', 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7']);
    deletionClaude(deletionChoice(['web/modules/custom/thumb/thumb.info.yml', 'web/modules/custom/thumb/src/Thumb.php']), deletionLeaves());

    expect(approveDeletion($user, $project, $task)->error)->toBeNull();

    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/git/trees') && array_column($r['tree'], 'sha') === [null, null] && count($r['tree']) === 2);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/issues/7/comments') && str_contains($r['body'], 'Files deleted, as listed in the approved plan'));
});

test('GitLab deletes files in the same commit too', function (bool $followUp) {
    [$user, $project, $task] = deletionTask(gitlab: true);
    $followUp && $task->update(['branch' => 'pilot/task-1', 'pull_request_number' => 5, 'pull_request_url' => 'https://git.drupalcode.org/project/shop/-/merge_requests/5']);
    deletionClaude(deletionChoice(['web/modules/custom/thumb/thumb.info.yml', 'web/modules/custom/thumb/src/Thumb.php']), deletionLeaves());

    expect(approveDeletion($user, $project, $task)->error)->toBeNull();

    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/repository/commits') && $r['actions'] === [
        ['action' => 'delete', 'file_path' => 'web/modules/custom/thumb/thumb.info.yml'],
        ['action' => 'delete', 'file_path' => 'web/modules/custom/thumb/src/Thumb.php'],
    ] && str_contains($r['commit_message'], 'Deleted, as listed in the plan') === $followUp);
    $followUp || Http::assertSent(fn ($r) => str_ends_with($r->url(), '/merge_requests') && str_contains($r['description'], 'Files deleted, as listed in the approved plan'));
})->with(['a new merge request' => [false], 'a follow-up' => [true]]);

test('a file is moved by writing the new one and deleting the old one together', function () {
    [$user, $project, $task] = deletionTask("Move it to `web/modules/custom/media/src/Thumb.php`.\n\n## Files to delete\n- `web/modules/custom/thumb/src/Thumb.php`");
    $sent = deletionClaude(deletionChoice(['web/modules/custom/thumb/src/Thumb.php'], ['web/modules/custom/media/src/Thumb.php']), deletionFiles(['web/modules/custom/media/src/Thumb.php' => '<?php']));

    expect(approveDeletion($user, $project, $task)->error)->toBeNull()
        ->and(collect(deletionSent($sent, 1)['messages'])->last()['content'])->toContain("Pilot deletes these files in the same commit, so don't write them");

    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/git/trees') && collect($r['tree'])->pluck('path')->all() === ['web/modules/custom/media/src/Thumb.php', 'web/modules/custom/thumb/src/Thumb.php']
        && $r['tree'][0]['content'] === '<?php' && $r['tree'][1]['sha'] === null);
});

test('nothing is pushed when the agent wants a file deleted that the approved plan doesn\'t list', function (string $plan, array $delete) {
    [$user, $project, $task] = deletionTask($plan);
    deletionClaude(deletionChoice($delete));

    $message = approveDeletion($user, $project, $task);

    expect($message->status)->toBe(TaskMessage::STATUS_FAILED)
        ->and($message->error)->toContain('the approved plan doesn\'t list under "Files to delete": `web/README.md`')->toContain('Ask Pilot in the chat for a new plan')
        ->and($task->fresh()->status)->toBe(Task::STATUS_APPROVED);
    Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/git/trees'));
})->with([
    'beside listed ones' => [DELETION_PLAN, ['web/modules/custom/thumb/src/Thumb.php', 'web/README.md']],
    'a plan that only mentions it' => ['Remove `web/README.md`.', ['web/README.md']],
]);

test('a file the agent finds still in use is kept, and the team and the pull request are told', function () {
    [$user, $project, $task] = deletionTask();
    deletionClaude(deletionChoice(['web/modules/custom/thumb/src/Thumb.php'], [], 'The info file is still named in core.extension.yml.'), deletionLeaves());

    expect(approveDeletion($user, $project, $task)->body)->toContain('Not deleted, though the plan lists it')->toContain('still named in core.extension.yml');
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/git/trees') && array_column($r['tree'], 'path') === ['web/modules/custom/thumb/src/Thumb.php']);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/pulls') && str_contains($r['body'], 'still named in core.extension.yml'));
});

test('files somebody already deleted are left out, and a plan with nothing else left says so', function () {
    config()->set('testing.folder', [['name' => 'other.php', 'type' => 'file', 'size' => 1]]);
    [$user, $project, $task] = deletionTask();
    deletionClaude(deletionChoice(['web/modules/custom/thumb/thumb.info.yml', 'web/modules/custom/thumb/src/Thumb.php']));

    expect(approveDeletion($user, $project, $task)->error)->toContain('already gone from main');
    Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/git/trees'));
});

test('deletions alone are never pushed when the files to write weren\'t written', function () {
    [$user, $project, $task] = deletionTask();
    deletionClaude(deletionChoice(['web/modules/custom/thumb/src/Thumb.php'], ['web/README.md']), deletionFiles([]));

    expect(approveDeletion($user, $project, $task)->status)->toBe(TaskMessage::STATUS_FAILED);
    Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/git/trees'));
});

test('folders, workflow files and secrets are never deleted, whatever an approved plan says', function (string $path, string $error) {
    [$user, $project, $task] = deletionTask("x\n\n## Files to delete\n- `{$path}`");
    deletionClaude(deletionChoice([$path]));

    expect(approveDeletion($user, $project, $task)->error)->toContain($error)
        ->and(PlanLimits::problems($task, "## Files to delete\n- `{$path}`"))->toHaveCount($path === 'web/modules/custom/thumb/src' ? 0 : 1);
    Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/git/trees'));
})->with([
    'a folder' => ['web/modules/custom/thumb/', 'without listing its files'],
    'a folder that looks like a file' => ['web/modules/custom/thumb/src', 'which is a folder'],
    'a workflow' => ['.github/workflows/ci.yml', 'which Pilot never does'],
    'a secret' => ['.env', 'which Pilot never does'],
    'outside the repository' => ['../x.php', 'which Pilot never does'],
]);

test('the agent is told what a build can do, and a plan Pilot can\'t build is sent back before anyone sees it', function () {
    [$user, $project, $task] = deletionTask(null);
    $sent = deletionClaude(deletionText("<plan>\nx\n\n## Files to delete\n- `web/modules/custom/thumb/`\n</plan>"), deletionText('<plan>'.DELETION_PLAN.'</plan>'));

    $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Remove it'])->assertRedirect();

    expect(json_encode(deletionSent($sent, 0)['system']))->toContain('Only plan what Pilot can build')->toContain('deletes at most 100')
        ->and(json_encode(collect(deletionSent($sent, 1)['messages'])->last()))->toContain('is a folder')
        ->and($task->plans()->sole()->body)->toBe(DELETION_PLAN);

    // The files are in view beside Approve plan, not folded away.
    $page = $this->get(route('projects.tasks.show', [$project, $task]))->assertSee('2 deleted)')->getContent();
    expect($page)->toMatch('/data-plan-deletes\s+open/');
});

test('a plan Pilot still can\'t build is shown as a reply, without Approve plan', function () {
    [$user, $project, $task] = deletionTask(null);
    $bad = fn () => deletionText("<plan>\nRemove CI.\n\n## Files to delete\n- `.github/workflows/ci.yml`\n- the old scripts\n</plan>\n<builds_on>#12</builds_on>");
    deletionClaude($bad(), $bad());

    $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Remove CI'])->assertRedirect();

    $reply = $task->messages()->reorder('id', 'desc')->first();
    expect($task->plans()->count())->toBe(0)
        ->and($reply->body)->toContain('Remove CI.')->toContain("isn't offered for approval")->toContain('Pilot never deletes `.github/workflows/ci.yml`')->toContain('"the old scripts"')
        ->and($reply->body)->not->toContain('builds_on')
        ->not->toContain('<plan>');
});

test('a fix for failed checks or a Fix and push waits for approval when it deletes files', function (array $asked) {
    [$user, $project, $task] = deletionTask(null);
    $task->update(['status' => Task::STATUS_PR_OPEN, 'branch' => 'pilot/task-1', 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7']);
    $task->messages()->create(['role' => TaskMessage::ROLE_USER, 'body' => 'Fix it', 'user_id' => isset($asked['source']) ? null : $user->id, ...$asked]);
    $reply = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => '<plan>'.DELETION_PLAN.'</plan>']);

    app(PlanService::class)->recordFromReply($task->fresh(), $reply);

    expect($task->plans()->sole()->status)->toBe('proposed')->and($task->fresh()->status)->toBe(Task::STATUS_PLAN_READY);
})->with([
    'failed checks' => [['source' => TaskMessage::SOURCE_GITHUB, 'external_id' => 'checks:head456']],
    'Fix and push' => [['fix_and_push' => true]],
]);

test('a file deleted on both branches is no conflict and isn\'t deleted twice', function () {
    [, , $task] = deletionTask(null);
    $task->update(['branch' => 'pilot/task-1', 'pull_request_number' => 7]);
    $files = fn (string $other) => ['merge_base_commit' => ['sha' => 'old'], 'status' => 'diverged', 'files' => [['filename' => 'gone.php', 'status' => 'removed'], ['filename' => $other, 'status' => 'modified']]];
    Http::swap(new Factory);
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test'], 201),
        'api.github.com/repos/acme/shop/pulls/7' => Http::response(['state' => 'open', 'merged' => false, 'mergeable' => false, 'head' => ['sha' => 'head456', 'ref' => 'pilot/task-1'], 'base' => ['ref' => 'main']]),
        'api.github.com/repos/acme/shop/git/ref/heads/main' => Http::response(['object' => ['sha' => 'main999']]),
        'api.github.com/repos/acme/shop/compare/*' => Http::response($files('both.php')),
    ]);

    $survey = app(ConflictResolver::class)->survey($task->fresh());

    expect($survey['blocker'])->toBeNull()->and($survey['both'])->toBe(['both.php'])->and(array_column($survey['base_changes'], 'path'))->toBe(['both.php']);
});

test('confirming a push to a pull request somebody else opened says how many files it deletes', function () {
    [$user, $project, $task] = deletionTask();
    $reply = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => 'Here is the plan.']);
    $task->latestPlan()->update(['task_message_id' => $reply->id, 'target' => ['repository_id' => $task->project_repository_id, 'number' => 2775, 'title' => 'Video thumbnails', 'url' => 'https://github.com/acme/shop/pull/2775',
        'author' => 'alex', 'branch' => 'feature/thumbs', 'base' => 'develop', 'blocked' => null, 'temporary' => false]]);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertOk()
        ->assertSee('Approve and push to #2775')->assertSee('2, listed in the plan');
});

test('a build that only deletes still says which files the plan needed written', function () {
    [$user, $project, $task] = deletionTask("Update `web/modules/custom/media/media.module`.\n\n## Files to delete\n- `web/modules/custom/thumb/src/Thumb.php`");
    $sent = deletionClaude(deletionChoice(['web/modules/custom/thumb/src/Thumb.php']), deletionText(json_encode(['paths' => [], 'leave' => []])));

    $message = approveDeletion($user, $project, $task);

    // The deleted file is neither asked about nor counted as unbuilt.
    expect($message->body)->toContain('Not built yet, though the plan needs it')->toContain('Thumb.php` (deleted)')
        ->and(collect(deletionSent($sent, 1)['messages'][0]['content'])->last()['text'])->toContain('have not changed them: web/modules/custom/media/media.module.')
        ->and($task->fresh()->unbuiltFiles($task->latestPlan()))->toBe(['acme/shop' => ['web/modules/custom/media/media.module']])
        ->and($task->latestPlan()->builtFiles(1))->toBe([0, 1]);
});

test('a plan built in parts deletes its files with the last part, and deletions never add a part', function () {
    $files = fn (string $folder) => array_map(fn ($i) => "docs/{$folder}/{$i}.md", range(1, 12));
    $list = fn (array $paths) => collect($paths)->map(fn ($path) => "- `{$path}`")->implode("\n");
    $old = 'web/modules/custom/thumb/src/Thumb.php';
    [$user, $project, $task] = deletionTask("## One\n{$list($files('one'))}\n\n## Two\n{$list($files('two'))}\n\n## Files to delete\n- `{$old}`");
    $write = fn (array $paths) => deletionFiles(array_fill_keys($paths, '#'));
    // Naming the deletion early is put off, not refused.
    $sent = deletionClaude(deletionChoice([$old], $files('one')), $write($files('one')), deletionChoice([$old], $files('two')), $write($files('two')));

    expect(approveDeletion($user, $project, $task)->error)->toBeNull()
        ->and(Http::recorded(fn ($r) => str_ends_with($r->url(), '/git/trees'))->map(fn ($pair) => array_column($pair[0]['tree'], 'path'))->values()->all())->toBe([$files('one'), [...$files('two'), $old]])
        ->and(deletionSent($sent, 0)['messages'][0]['content'])->toContain('name nothing in delete')
        ->and($task->fresh()->partBuiltPlan())->toBeNull()
        ->and(PlanSections::parts("## One\n{$list($files('one'))}\n\n## Files to delete\n{$list($files('gone'))}"))->toBe([]);
});
