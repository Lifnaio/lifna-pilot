<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Services\Tasks\FinishedTicketSweep;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

const SWEEP_JIRA = 'api.atlassian.com/ex/jira/cloud-1/rest/api/3';

/** A team with a Jira site and a GitHub repository, as $user. */
function sweepTeam(): array
{
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create(['jira_cloud_id' => 'cloud-1', 'jira_site_url' => 'https://acme.atlassian.net', 'jira_site_name' => 'Acme']);
    $organisation->members()->attach($user->id, ['role' => OrganisationRole::Owner]);
    $organisation->jiraConnections()->create(['user_id' => $user->id, 'access_token' => 'at-live', 'refresh_token' => 'rt-1', 'expires_at' => now()->addHour()]);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop', 'github_repository_id' => 555]);

    return [$user, $project, $repository];
}

function sweepJiraTask(Project $project, User $user, string $key = 'SHOP-12', array $extra = []): Task
{
    return Task::factory()->for($project)->create([
        'project_repository_id' => $project->repositories()->first()->id, 'created_by' => $user->id, 'title' => "Fix {$key}",
        'source' => Task::SOURCE_JIRA, 'external_id' => $key, 'external_url' => "https://acme.atlassian.net/browse/{$key}",
        'status' => Task::STATUS_PR_OPEN, 'branch' => 'pilot/fix', 'pull_request_number' => 7,
        ...$extra,
    ]);
}

function sweepJiraStatus(string $key, string $id, string $category): void
{
    Http::fake([SWEEP_JIRA."/issue/{$key}*" => Http::response(['key' => $key, 'fields' => ['status' => ['id' => $id, 'name' => 'Whatever', 'statusCategory' => ['key' => $category]]]])]);
}

function sweepGitHub(): void
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    config()->set('services.github', [
        'app_id' => '12345', 'app_slug' => 'pilot', 'client_id' => 'Iv1', 'client_secret' => 'x',
        'private_key' => base64_encode($pem), 'api_url' => 'https://api.github.com', 'web_url' => 'https://github.com',
    ]);
}

function sweepIssue(int $number, string $state): array
{
    return ['number' => $number, 'title' => "Issue {$number}", 'body' => '', 'state' => $state, 'html_url' => "https://github.com/acme/shop/issues/{$number}", 'user' => ['login' => 'octocat']];
}

test('a Jira ticket someone marked done archives its task, says the pull request is still open, and is audited', function () {
    [$user, $project] = sweepTeam();
    $task = sweepJiraTask($project, $user);
    sweepJiraStatus('SHOP-12', '10003', 'done');

    expect(app(FinishedTicketSweep::class)->run())->toBe(1);

    $task->refresh();
    expect($task->archived_at)->not->toBeNull()
        ->and($task->status)->toBe(Task::STATUS_PR_OPEN)
        ->and($task->messages()->latest('id')->first()->body)->toBe('SHOP-12 was marked done in Jira, so Pilot has archived this task. Pull request #7 is still open on GitHub; close or merge it there. You can restore it from this page.')
        ->and(AuditEvent::where('action', 'task.archived')->where('subject_id', $task->id)->whereNull('actor_id')->value('metadata'))
        ->toMatchArray(['automatic' => true, 'reason' => 'ticket_finished', 'ticket' => 'SHOP-12']);

    // Nothing is sent to Jira or GitHub beyond reading the ticket.
    Http::assertSentCount(1);
});

test('tickets still in progress, tasks already archived and tasks mid-change are left alone', function () {
    [$user, $project] = sweepTeam();
    $inProgress = sweepJiraTask($project, $user, 'SHOP-1');
    $writing = sweepJiraTask($project, $user, 'SHOP-2', ['status' => Task::STATUS_IMPLEMENTING]);
    $archived = sweepJiraTask($project, $user, 'SHOP-3', ['archived_at' => now()->subDay()]);
    Http::fake([
        SWEEP_JIRA.'/issue/SHOP-1*' => Http::response(['fields' => ['status' => ['id' => '10002', 'statusCategory' => ['key' => 'indeterminate']]]]),
        SWEEP_JIRA.'/issue/*' => Http::response(['fields' => ['status' => ['id' => '10003', 'statusCategory' => ['key' => 'done']]]]),
    ]);

    expect(app(FinishedTicketSweep::class)->run())->toBe(0)
        ->and($inProgress->fresh()->archived_at)->toBeNull()
        ->and($writing->fresh()->archived_at)->toBeNull()
        ->and($archived->fresh()->archived_at->equalTo($archived->archived_at))->toBeTrue();
    // The task mid-change is still read, to keep its ticket status current, but not archived.
    Http::assertSentCount(2);
});

test('a ticket Pilot moved to Done itself doesn\'t archive the task', function () {
    [$user, $project] = sweepTeam();
    $task = sweepJiraTask($project, $user);
    AuditEvent::create(['organisation_id' => $project->organisation_id, 'action' => 'jira.status_moved', 'subject_type' => $task->getMorphClass(), 'subject_id' => $task->id, 'metadata' => ['key' => 'SHOP-12', 'stage' => 'pr_opened', 'from' => '10001', 'to' => '10003']]);
    sweepJiraStatus('SHOP-12', '10003', 'done');

    expect(app(FinishedTicketSweep::class)->run())->toBe(0)->and($task->fresh()->archived_at)->toBeNull();
});

test('a task restored after its ticket was finished stays restored', function () {
    [$user, $project] = sweepTeam();
    $task = sweepJiraTask($project, $user);
    sweepJiraStatus('SHOP-12', '10003', 'done');
    app(FinishedTicketSweep::class)->run();

    $this->actingAs($user)->delete(route('projects.tasks.restore', [$project, $task]));

    expect(app(FinishedTicketSweep::class)->run())->toBe(0)->and($task->fresh()->archived_at)->toBeNull();
});

test('a closed GitHub issue archives its task, and an open one doesn\'t', function () {
    sweepGitHub();
    [$user, $project, $repository] = sweepTeam();
    $closed = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'created_by' => $user->id, 'source' => Task::SOURCE_GITHUB_ISSUE, 'external_id' => 'acme/shop#12', 'status' => Task::STATUS_PR_CLOSED]);
    $open = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'created_by' => $user->id, 'source' => Task::SOURCE_GITHUB_ISSUE, 'external_id' => 'acme/shop#13']);
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test'], 201),
        'api.github.com/repos/acme/shop/issues/12' => Http::response(sweepIssue(12, 'closed')),
        'api.github.com/repos/acme/shop/issues/13' => Http::response(sweepIssue(13, 'open')),
    ]);

    Artisan::call('pilot:archive-finished-tickets');

    expect($closed->fresh()->archived_at)->not->toBeNull()
        ->and($closed->messages()->latest('id')->first()->body)->toBe('acme/shop#12 was closed on GitHub, so Pilot has archived this task. You can restore it from this page.')
        ->and($open->fresh()->archived_at)->toBeNull();
});

test('a closed GitLab issue archives its task', function () {
    [$user, $project] = sweepTeam();
    $connection = $project->organisation->gitlabConnections()->create([
        'user_id' => $user->id, 'host' => 'git.drupalcode.org', 'token' => 'glpat-abcdefghijklmnop-9911', 'token_hint' => '9911',
        'gitlab_user_id' => 501, 'gitlab_username' => 'chris', 'scopes' => ['api'], 'verified_at' => now(),
    ]);
    $repository = $project->repositories()->create([
        'provider' => ProjectRepository::PROVIDER_GITLAB, 'gitlab_connection_id' => $connection->id, 'gitlab_host' => 'git.drupalcode.org',
        'gitlab_project_id' => 77, 'full_name' => 'project/pathauto_extra', 'default_branch' => '2.x', 'private' => false,
    ]);
    $task = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'created_by' => $user->id, 'source' => Task::SOURCE_GITLAB_ISSUE, 'external_id' => 'project/pathauto_extra#5']);
    Http::fake(['https://git.drupalcode.org/api/v4/projects/77/issues/5' => Http::response(['iid' => 5, 'title' => 'Tokens', 'web_url' => 'https://git.drupalcode.org/x', 'state' => 'closed', 'author' => ['username' => 'sam']])]);

    expect(app(FinishedTicketSweep::class)->run())->toBe(1)->and($task->fresh()->archived_at)->not->toBeNull();
});

test('another team\'s finished ticket never archives my task with the same key', function () {
    [$user, $project] = sweepTeam();
    $mine = sweepJiraTask($project, $user, 'SHOP-12');
    $other = Organisation::factory()->create();
    $otherProject = Project::factory()->for($other)->create();
    ProjectRepository::factory()->for($otherProject)->create(['full_name' => 'them/shop']);
    $theirs = sweepJiraTask($otherProject, User::factory()->create(), 'SHOP-12');
    // Only my team has a Jira site, and it says the ticket is still open.
    sweepJiraStatus('SHOP-12', '10002', 'indeterminate');

    app(FinishedTicketSweep::class)->run();

    expect($mine->fresh()->archived_at)->toBeNull()->and($theirs->fresh()->archived_at)->toBeNull();
    Http::assertSentCount(1);
});
