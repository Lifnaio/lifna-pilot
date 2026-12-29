<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

function mergeSetup(): array
{
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => OrganisationRole::Developer]);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop', 'github_repository_id' => 555]);
    $task = Task::factory()->for($project)->create([
        'project_repository_id' => $repository->id, 'created_by' => $user->id, 'title' => 'Docs',
        'status' => Task::STATUS_PR_OPEN, 'branch' => 'pilot/task-1-docs', 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7',
    ]);

    return [$user, $project, $task];
}

function signedWebhook(array $payload, string $event = 'pull_request', string $secret = 'whsec'): array
{
    $body = json_encode($payload);

    return [$body, ['X-GitHub-Event' => $event, 'X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, $secret), 'Content-Type' => 'application/json']];
}

beforeEach(function () {
    config()->set('services.github.webhook_secret', 'whsec');
});

test('a merged pull request marks its task done and takes it off the sidebar', function () {
    [$user, $project, $task] = mergeSetup();
    [$body, $headers] = signedWebhook([
        'action' => 'closed', 'repository' => ['id' => 555],
        'pull_request' => ['number' => 7, 'merged' => true, 'merged_at' => '2026-12-13T17:00:00Z', 'merged_by' => ['login' => 'chris']],
    ]);

    $this->call('POST', route('github.webhook'), [], [], [], $this->transformHeadersToServerVars($headers), $body)->assertNoContent();

    $task->refresh();
    expect($task->status)->toBe(Task::STATUS_MERGED)
        ->and($task->merged_at->toIso8601ZuluString())->toBe('2026-12-13T17:00:00Z')
        ->and($task->messages()->sole()->body)->toContain('was merged by @chris')
        ->and(AuditEvent::where('action', 'task.merged')->value('metadata'))->toMatchArray(['pull_request' => 7, 'by' => 'chris']);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('Merged')
        ->assertSee('Done');

    // Merged tasks archive themselves: off the project's task list, listed under Archived.
    expect($task->archived_at)->not->toBeNull();
    $this->get(route('tasks.index', ['scope' => 'archived']))->assertSee('Docs')->assertSee('data-task-tab="archived"', false);

    $open = Task::factory()->for($project)->create(['title' => 'Still going', 'created_by' => $user->id]);
    $page = $this->get(route('projects.tasks.show', [$project, $open]))->assertSee('Still going')->getContent();
    // The search still offers it as recently viewed, so only the sidebar is looked at.
    expect(Str::between($page, 'data-sidebar-tasks', '</aside>'))->toContain('Still going')->not->toContain(route('projects.tasks.show', [$project, $task]).'"');
});

test('a pull request closed without merging is shown as closed, not done', function () {
    [, , $task] = mergeSetup();
    [$body, $headers] = signedWebhook(['action' => 'closed', 'repository' => ['id' => 555], 'pull_request' => ['number' => 7, 'merged' => false], 'sender' => ['login' => 'sam']]);

    $this->call('POST', route('github.webhook'), [], [], [], $this->transformHeadersToServerVars($headers), $body)->assertNoContent();

    expect($task->fresh()->status)->toBe(Task::STATUS_PR_CLOSED)
        ->and($task->messages()->sole()->body)->toContain('closed without merging by @sam');
});

test('webhooks with a bad or missing signature are refused and change nothing', function (?string $signature) {
    [, , $task] = mergeSetup();
    $body = json_encode(['action' => 'closed', 'repository' => ['id' => 555], 'pull_request' => ['number' => 7, 'merged' => true]]);
    $headers = array_filter(['X-GitHub-Event' => 'pull_request', 'X-Hub-Signature-256' => $signature, 'Content-Type' => 'application/json']);

    $this->call('POST', route('github.webhook'), [], [], [], $this->transformHeadersToServerVars($headers), $body)->assertUnauthorized();

    expect($task->fresh()->status)->toBe(Task::STATUS_PR_OPEN);
})->with(['wrong secret' => ['sha256='.hash_hmac('sha256', 'x', 'other')], 'missing' => [null]]);

test('a webhook for a pull request in another repository leaves tasks alone', function () {
    [, , $task] = mergeSetup();
    [$body, $headers] = signedWebhook(['action' => 'closed', 'repository' => ['id' => 999], 'pull_request' => ['number' => 7, 'merged' => true]]);

    $this->call('POST', route('github.webhook'), [], [], [], $this->transformHeadersToServerVars($headers), $body)->assertNoContent();

    expect($task->fresh()->status)->toBe(Task::STATUS_PR_OPEN);
});

test('marking a pull request ready for review, or back to draft, is remembered on its task only', function () {
    [, $project, $task] = mergeSetup();
    $task->update(['pull_request_draft' => true]);
    $other = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/blog', 'github_repository_id' => 999]);
    $elsewhere = Task::factory()->for($project)->create(['project_repository_id' => $other->id, 'status' => Task::STATUS_PR_OPEN, 'pull_request_number' => 7, 'pull_request_draft' => true]);

    [$body, $headers] = signedWebhook(['action' => 'ready_for_review', 'repository' => ['id' => 555], 'pull_request' => ['number' => 7, 'draft' => false]]);
    $this->call('POST', route('github.webhook'), [], [], [], $this->transformHeadersToServerVars($headers), $body)->assertNoContent();

    expect($task->fresh()->pull_request_draft)->toBeFalse()
        ->and($elsewhere->fresh()->pull_request_draft)->toBeTrue();

    [$body, $headers] = signedWebhook(['action' => 'converted_to_draft', 'repository' => ['id' => 555], 'pull_request' => ['number' => 7, 'draft' => true]]);
    $this->call('POST', route('github.webhook'), [], [], [], $this->transformHeadersToServerVars($headers), $body)->assertNoContent();

    expect($task->fresh()->pull_request_draft)->toBeTrue();
});

test('opening a task notices a pull request marked ready for review even if the webhook was missed', function () {
    [$user, $project, $task] = mergeSetup();
    $task->update(['pull_request_draft' => true]);
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    config()->set('services.github', [...config('services.github'), 'app_id' => '1', 'app_slug' => 'pilot', 'client_id' => 'Iv1', 'client_secret' => 'x', 'private_key' => base64_encode($pem), 'api_url' => 'https://api.github.com']);
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs'], 201),
        'api.github.com/repos/acme/shop/pulls/7' => Http::response(['state' => 'open', 'merged' => false, 'draft' => false, 'head' => [], 'base' => ['ref' => 'main']]),
    ]);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertOk();

    expect($task->fresh()->pull_request_draft)->toBeFalse()
        ->and($task->fresh()->status)->toBe(Task::STATUS_PR_OPEN);
});

test('opening a task notices a merge even if the webhook was missed', function () {
    [$user, $project, $task] = mergeSetup();
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    config()->set('services.github', [...config('services.github'), 'app_id' => '1', 'app_slug' => 'pilot', 'client_id' => 'Iv1', 'client_secret' => 'x', 'private_key' => base64_encode($pem), 'api_url' => 'https://api.github.com']);
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs'], 201),
        'api.github.com/repos/acme/shop/pulls/7' => Http::response(['state' => 'closed', 'merged' => true, 'merged_at' => '2026-12-13T16:00:00Z', 'merged_by' => ['login' => 'chris']]),
    ]);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertOk();

    expect($task->fresh()->status)->toBe(Task::STATUS_MERGED);

    // Checked at most every couple of minutes, so busy pages don't hammer GitHub.
    $task->update(['status' => Task::STATUS_PR_OPEN]);
    $this->get(route('projects.tasks.show', [$project, $task]));
    Http::assertSentCount(2);
});
