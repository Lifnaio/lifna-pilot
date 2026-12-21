<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\GitLabConnection;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const TICKET_JIRA_API = 'api.atlassian.com/ex/jira/cloud-1/rest/api/3';

/** A team whose developer wrote a task in Pilot for acme/shop. */
function ticketTeam(OrganisationRole $role = OrganisationRole::Developer, array $repository = []): array
{
    $user = User::factory()->create(['name' => 'Sam']);
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role]);
    $project = Project::factory()->for($organisation)->create(['name' => 'Shop']);
    $repo = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop', ...$repository]);
    $task = Task::factory()->for($project)->create([
        'project_repository_id' => $repo->id, 'created_by' => $user->id,
        'title' => 'Show a message for an empty basket', 'description' => 'Checkout should explain why it can\'t go on.',
    ]);

    return [$user, $organisation, $project, $task];
}

function withJira(Organisation $organisation, Project $project, ?User $linked): void
{
    config()->set('services.atlassian.client_id', 'client');
    config()->set('services.atlassian.client_secret', 'secret');
    $organisation->update(['jira_cloud_id' => 'cloud-1', 'jira_site_url' => 'https://acme.atlassian.net', 'jira_site_name' => 'Acme']);
    $project->jiraLinks()->create(['jira_project_key' => 'SHOP']);

    if ($linked) {
        $organisation->jiraConnections()->create(['user_id' => $linked->id, 'access_token' => 'at-live', 'refresh_token' => 'rt-1', 'expires_at' => now()->addHour()]);
    }
}

function withGitLab(Organisation $organisation, Project $project, User $user, array $scopes): ProjectRepository
{
    config()->set('pilot.gitlab.hosts', ['git.drupalcode.org']);
    $connection = $organisation->gitlabConnections()->create([
        'user_id' => $user->id, 'host' => 'git.drupalcode.org', 'token' => 'glpat-secret-token-9911', 'token_hint' => '9911',
        'gitlab_user_id' => 501, 'gitlab_username' => 'sam', 'scopes' => $scopes, 'verified_at' => now(),
    ]);

    return $project->repositories()->create([
        'provider' => ProjectRepository::PROVIDER_GITLAB, 'gitlab_connection_id' => $connection->id, 'gitlab_host' => $connection->host,
        'gitlab_project_id' => 77, 'full_name' => 'project/pathauto_extra', 'default_branch' => '2.x', 'private' => false,
    ]);
}

beforeEach(function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    config()->set('services.github', [
        'app_id' => '12345', 'app_slug' => 'pilot', 'client_id' => 'Iv1', 'client_secret' => 'x',
        'private_key' => base64_encode($pem), 'api_url' => 'https://api.github.com', 'web_url' => 'https://github.com',
    ]);
});

test('a task written in Pilot offers to create a GitHub issue, and then follows that issue', function () {
    [$user, $organisation, $project, $task] = ticketTeam();
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test'], 201),
        'api.github.com/repos/acme/shop/issues' => Http::response(['number' => 41, 'html_url' => 'https://github.com/acme/shop/issues/41'], 201),
    ]);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()
        ->assertSee('Create GitHub issue in acme/shop')
        ->assertSee('Tracks this task with the rest of your tickets');

    $this->post(route('projects.tasks.ticket', [$project, $task]), ['destination' => 'github'])
        ->assertRedirect(route('projects.tasks.show', [$project, $task]))
        ->assertSessionHas('status', 'Created GitHub issue acme/shop#41. Pilot now treats this task as picked up from it.');

    $sent = Http::recorded(fn (Request $request) => $request->method() === 'POST' && $request->url() === 'https://api.github.com/repos/acme/shop/issues')->first()[0];
    expect($sent['title'])->toBe('Show a message for an empty basket')
        ->and($sent['body'])->toContain('Checkout should explain why it can\'t go on.')
        ->and($sent['body'])->toContain(route('projects.tasks.show', [$project, $task]));

    $task->refresh();
    expect($task->source)->toBe(Task::SOURCE_GITHUB_ISSUE)
        ->and($task->external_id)->toBe('acme/shop#41')
        ->and($task->external_url)->toBe('https://github.com/acme/shop/issues/41')
        ->and(AuditEvent::where('action', 'task.ticket_created')->first()->metadata)->toEqual(['source' => 'github_issue', 'ticket' => 'acme/shop#41']);

    // Once it has a ticket, there's nothing left to create.
    $this->get(route('projects.tasks.show', [$project, $task]))->assertDontSee('Create GitHub issue');
    $this->post(route('projects.tasks.ticket', [$project, $task]), ['destination' => 'github'])->assertSessionHasErrors('ticket');
});

test('a Jira ticket is created as the person, using the project\'s Task type', function () {
    [$user, $organisation, $project, $task] = ticketTeam(repository: ['show_issues' => false]);
    withJira($organisation, $project, $user);
    Http::fake([
        TICKET_JIRA_API.'/issue/createmeta/SHOP/issuetypes*' => Http::response(['issueTypes' => [
            ['id' => '10003', 'name' => 'Sub-task', 'subtask' => true],
            ['id' => '10001', 'name' => 'Bug', 'subtask' => false],
            ['id' => '10002', 'name' => 'Task', 'subtask' => false],
        ]]),
        TICKET_JIRA_API.'/issue' => Http::response(['id' => '9001', 'key' => 'SHOP-88'], 201),
        TICKET_JIRA_API.'/*' => Http::response([]),
    ]);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('Create Jira ticket in SHOP')
        ->assertDontSee('Create GitHub issue');

    $this->post(route('projects.tasks.ticket', [$project, $task]), ['destination' => 'jira:SHOP'])
        ->assertSessionHas('status', 'Created Jira SHOP-88. Pilot now treats this task as picked up from it.');

    $created = Http::recorded(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/rest/api/3/issue'))->first()[0];
    expect($created->hasHeader('Authorization', 'Bearer at-live'))->toBeTrue()
        ->and($created['fields']['project'])->toBe(['key' => 'SHOP'])
        ->and($created['fields']['issuetype'])->toBe(['id' => '10002'])
        ->and($created['fields']['summary'])->toBe('Show a message for an empty basket')
        ->and($task->fresh()->only('source', 'external_id', 'external_url'))->toBe([
            'source' => Task::SOURCE_JIRA, 'external_id' => 'SHOP-88', 'external_url' => 'https://acme.atlassian.net/browse/SHOP-88',
        ]);
});

test('without a linked Atlassian account, the task asks the person to link it instead of offering Jira', function () {
    [$user, $organisation, $project, $task] = ticketTeam(repository: ['show_issues' => false]);
    withJira($organisation, $project, null);
    Http::fake();

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('Link your Atlassian account')
        ->assertDontSee('Create Jira ticket');

    $this->post(route('projects.tasks.ticket', [$project, $task]), ['destination' => 'jira:SHOP'])->assertSessionHasErrors('ticket');
    Http::assertNothingSent();
    expect($task->fresh()->source)->toBe(Task::SOURCE_MANUAL);
});

test('GitLab issues are offered only with a token that can write, and are created with it', function () {
    [$user, $organisation, $project, $task] = ticketTeam();
    $repository = withGitLab($organisation, $project, $user, ['read_api']);
    $task->update(['project_repository_id' => $repository->id]);
    Http::fake([
        'https://git.drupalcode.org/api/v4/projects/77/issues' => Http::response(['iid' => 12, 'web_url' => 'https://git.drupalcode.org/project/pathauto_extra/-/issues/12'], 201),
    ]);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertDontSee('Create GitLab issue');
    $this->post(route('projects.tasks.ticket', [$project, $task]), ['destination' => 'gitlab'])->assertSessionHasErrors('ticket');

    GitLabConnection::query()->update(['scopes' => json_encode(['api'])]);

    $this->get(route('projects.tasks.show', [$project, $task]))->assertSee('Create GitLab issue in project/pathauto_extra');
    $this->post(route('projects.tasks.ticket', [$project, $task]), ['destination' => 'gitlab'])->assertSessionHasNoErrors();

    Http::assertSent(fn (Request $request) => $request->url() === 'https://git.drupalcode.org/api/v4/projects/77/issues' && $request->hasHeader('PRIVATE-TOKEN', 'glpat-secret-token-9911'));
    expect($task->fresh()->external_id)->toBe('project/pathauto_extra#12');
});

test('when GitHub refuses, the task says why and stays as it was', function () {
    [$user, , $project, $task] = ticketTeam();
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test'], 201),
        'api.github.com/repos/acme/shop/issues' => Http::response(['message' => 'Resource not accessible by integration'], 403),
    ]);

    $this->actingAs($user)->post(route('projects.tasks.ticket', [$project, $task]), ['destination' => 'github'])
        ->assertSessionHasErrors(['ticket' => 'GitHub wouldn\'t let Pilot create the issue. A GitHub organisation owner may need to accept Pilot\'s request to write issues.']);

    expect($task->fresh()->source)->toBe(Task::SOURCE_MANUAL)
        ->and(AuditEvent::where('action', 'task.ticket_created')->exists())->toBeFalse();
});

test('nothing is offered for tickets the team hides, and viewers and other teams cannot create one', function () {
    [$user, $organisation, $project, $task] = ticketTeam(repository: ['show_issues' => false]);
    Http::fake();

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertDontSee('data-create-ticket', false);
    $this->post(route('projects.tasks.ticket', [$project, $task]), ['destination' => 'github'])->assertSessionHasErrors('ticket');

    $task->repository->update(['show_issues' => true]);
    $viewer = User::factory()->create();
    $organisation->members()->attach($viewer->id, ['role' => OrganisationRole::Viewer]);
    $this->actingAs($viewer)->post(route('projects.tasks.ticket', [$project, $task]), ['destination' => 'github'])->assertForbidden();

    [$outsider] = ticketTeam(OrganisationRole::Owner);
    $this->actingAs($outsider)->post(route('projects.tasks.ticket', [$project, $task]), ['destination' => 'github'])->assertNotFound();

    Http::assertNothingSent();
    expect($task->fresh()->source)->toBe(Task::SOURCE_MANUAL);
});
