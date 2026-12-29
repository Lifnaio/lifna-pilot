<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\GitLabConnection;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskTestRun;
use App\Models\User;
use App\Notifications\PlanReviewRequestedNotification;
use App\Notifications\TaskAccessRequestedNotification;
use App\Notifications\TaskNeedsYouNotification;
use App\Notifications\TaskReviewRestrictedNotification;
use App\Notifications\TaskSharedNotification;
use App\Notifications\TestingRequestedNotification;
use App\Services\OrganisationService;
use App\Services\Reports\SpendReport;
use App\Services\Repositories\RepositoryAccess;
use App\Services\Tasks\AttentionEmails;
use App\Services\Tasks\TaskAttention;
use App\Services\Tasks\TaskCollaborators;
use App\Services\Tasks\TaskLifecycle;
use App\Services\Tasks\TaskService;
use App\Services\Tasks\TaskTesting;
use App\Services\Workflows\WorkflowService;
use App\Services\Workflows\WorkflowSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * A team on GitHub: Alex (owner) can read both repositories and administers payments; Sam can read
 * only the shop; Riley has no GitHub account linked. What GitHub says comes from config, so a test
 * can change it between requests.
 *
 * @return array{0: User, 1: User, 2: User, 3: Organisation, 4: Project, 5: ProjectRepository, 6: ProjectRepository}
 */
function accessTeam(bool $follow = true): array
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    config()->set('services.github', [
        'app_id' => '12345', 'app_slug' => 'pilot', 'client_id' => 'Iv1', 'client_secret' => 'x',
        'private_key' => base64_encode($pem), 'api_url' => 'https://api.github.com', 'web_url' => 'https://github.com',
    ]);

    // A second team in the same test gets people with other GitHub accounts and no access to acme's repositories.
    $first = ! User::where('github_user_id', 101)->exists();
    $alex = User::factory()->create(['name' => 'Alex Owner', 'github_username' => $first ? 'alex' : 'other-alex'])->forceFill(['github_user_id' => $first ? 101 : 201]);
    $alex->save();
    $sam = User::factory()->create(['name' => 'Sam Dev', 'github_username' => $first ? 'sam' : 'other-sam'])->forceFill(['github_user_id' => $first ? 102 : 202]);
    $sam->save();
    $riley = User::factory()->create(['name' => 'Riley Unlinked']);

    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($alex->id, ['role' => OrganisationRole::Owner, 'approves_plans' => true]);
    $organisation->members()->attach($sam->id, ['role' => OrganisationRole::Developer]);
    $organisation->members()->attach($riley->id, ['role' => OrganisationRole::Developer]);
    $project = Project::factory()->for($organisation)->create(['name' => 'Acme']);
    $owner = $first ? 'acme' : 'other';
    $shop = ProjectRepository::factory()->for($project)->create(['full_name' => "{$owner}/shop"]);
    $payments = ProjectRepository::factory()->for($project)->create(['full_name' => "{$owner}/payments", 'github_installation_id' => $shop->github_installation_id]);

    if ($first) {
        config()->set('testing.access', [
            'acme/shop' => ['alex' => [101, 'write'], 'sam' => [102, 'read']],
            'acme/payments' => ['alex' => [101, 'admin']],
            'other/shop' => ['other-alex' => [201, 'admin']],
            'other/payments' => ['other-alex' => [201, 'admin']],
        ]);
    }

    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test'], 201),
        'api.github.com/repos/*/collaborators/*/permission' => function ($request) {
            $repository = Str::between($request->url(), '/repos/', '/collaborators');
            $person = config('testing.access')[$repository][Str::between($request->url(), '/collaborators/', '/permission')] ?? null;

            return config('testing.github_down') ? Http::response('', 503)
                : ($person ? Http::response(['permission' => $person[1], 'user' => ['id' => $person[0]]]) : Http::response(['message' => 'Not Found'], 404));
        },
        'api.github.com/repos/*/collaborators?*' => function ($request) {
            $repository = Str::between($request->url(), '/repos/', '/collaborators');

            return config('testing.github_down') ? Http::response('', 503) : Http::response(collect(config('testing.access')[$repository] ?? [])->map(fn ($person, $login) => [
                'id' => $person[0], 'login' => $login,
                'permissions' => ['admin' => $person[1] === 'admin', 'push' => in_array($person[1], ['admin', 'write'], true), 'pull' => true],
            ])->values()->all());
        },
    ]);

    if ($follow) {
        app(RepositoryAccess::class)->setMode($organisation, $alex, RepositoryAccess::MODE_PROVIDER);
    }

    return [$alex, $sam, $riley, $organisation->fresh(), $project, $shop, $payments];
}

function accessTask(Project $project, ProjectRepository $main, User $creator, string $title, array $also = []): Task
{
    $task = Task::factory()->for($project)->create(['project_repository_id' => $main->id, 'created_by' => $creator->id, 'title' => $title, 'status' => Task::STATUS_PLAN_READY]);
    foreach ($also as $repository) {
        DB::table('task_repositories')->insert(['task_id' => $task->id, 'project_repository_id' => $repository->id, 'primary' => false, 'created_at' => now(), 'updated_at' => now()]);
    }

    return $task;
}

/** Makes what Pilot knows old enough that opening a task asks GitHub again. */
function accessAges(int $minutes = 10): void
{
    DB::table('repository_access')->update(['checked_at' => now()->subMinutes($minutes)]);
}

test('a team shares every repository until an owner chooses to follow GitHub, and the change is audited', function () {
    [$alex, $sam, , $organisation, $project, $shop, $payments] = accessTeam(follow: false);
    $task = accessTask($project, $payments, $alex, 'Rotate the card keys');

    $this->actingAs($sam)->get(route('projects.tasks.show', [$project, $task]))->assertOk()->assertSee('Rotate the card keys');
    $this->get(route('repositories.index'))->assertSee('acme/payments')->assertDontSee('name="repository_access"', false);
    $this->put(route('repositories.access'), ['repository_access' => 'provider'])->assertForbidden();

    $this->actingAs($alex)->get(route('repositories.index'))->assertSee('data-repository-access', false)->assertSee('Follow GitHub');
    $this->put(route('repositories.access'), ['repository_access' => 'provider'])->assertSessionHas('status');
    $this->get(route('repositories.index'))->assertSee('data-access-summary', false)->assertSee('Access follows GitHub and GitLab');

    expect($organisation->fresh()->repository_access)->toBe('provider')
        ->and(AuditEvent::where('action', 'organisation.repository_access_changed')->sole()->metadata)->toMatchArray(['from' => 'team', 'to' => 'provider'])
        ->and(app(RepositoryAccess::class)->can($sam, $shop->fresh()))->toBeTrue()
        ->and(app(RepositoryAccess::class)->can($sam, $payments->fresh()))->toBeFalse();

    $this->actingAs($sam)->get(route('projects.tasks.show', [$project, $task]))->assertNotFound();
});

test('following GitHub can\'t be turned on when Pilot has no GitHub App to ask', function () {
    [$alex, , , $organisation] = accessTeam(follow: false);
    config()->set('services.github.app_id', null);

    $this->actingAs($alex)->put(route('repositories.access'), ['repository_access' => 'provider'])->assertSessionHas('error');

    expect($organisation->fresh()->repository_access)->toBe('team');
});

test('a person sees only repositories GitHub lets them read, everywhere they are listed', function () {
    [$alex, $sam, $riley, , $project, $shop, $payments] = accessTeam();
    accessTask($project, $shop, $alex, 'Fix the basket total');
    accessTask($project, $payments, $alex, 'Rotate the card keys');

    foreach (['repositories.index', 'tasks.create', 'dashboard', 'settings.workflows'] as $page) {
        $this->actingAs($sam)->get(route($page))->assertOk()->assertDontSee('acme/payments')->assertDontSee('Rotate the card keys');
    }

    $this->get(route('tasks.index', ['scope' => 'all']))->assertSee('Fix the basket total')->assertDontSee('Rotate the card keys');
    $this->get(route('dashboard'))->assertOk()->assertDontSee('acme/payments')->assertDontSee('Rotate the card keys');
    $this->get(route('tasks.index', ['scope' => 'all', 'q' => 'Rotate']))->assertDontSee('Rotate the card keys');

    // Nobody to ask GitHub about: no linked account means no repositories, and a prompt to link one.
    $this->actingAs($riley)->get(route('repositories.index'))->assertDontSee('acme/shop')->assertSee('data-link-github', false);
    $this->get(route('tasks.index', ['scope' => 'all']))->assertDontSee('Fix the basket total');

    $this->actingAs($alex)->get(route('tasks.index', ['scope' => 'all']))->assertSee('Fix the basket total')->assertSee('Rotate the card keys');
});

test('a task on several repositories is hidden from anyone who can\'t read all of them', function () {
    [$alex, $sam, , , $project, $shop, $payments] = accessTeam();
    $task = accessTask($project, $shop, $alex, 'Show VAT at checkout', also: [$payments]);

    $this->actingAs($sam)->get(route('tasks.index', ['scope' => 'all']))->assertDontSee('Show VAT at checkout');
    $this->get(route('projects.tasks.show', [$project, $task]))->assertNotFound();
    $this->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Let me in'])->assertNotFound();
    $this->post(route('projects.tasks.plans.approve', [$project, $task, 1]))->assertNotFound();

    expect($task->messages()->count())->toBe(0);

    $this->actingAs($alex)->get(route('projects.tasks.show', [$project, $task]))->assertOk()->assertSee('Show VAT at checkout');
});

test('owners and admins get no way round GitHub', function () {
    [$alex, , , , $project, $shop] = accessTeam();
    $task = accessTask($project, $shop, $alex, 'Fix the basket total');

    // Alex loses the shop on GitHub; being the team's owner changes nothing.
    config()->set('testing.access.acme/shop', ['sam' => [102, 'read']]);
    accessAges();

    $this->actingAs($alex)->get(route('projects.tasks.show', [$project, $task]))->assertStatus(403)->assertSee('data-restricted-task', false);

    app(RepositoryAccess::class)->refresh($alex->organisations()->first());
    $this->get(route('repositories.index'))->assertDontSee('acme/shop');
});

test('someone invited to a task they can\'t open sees only who invited them, and can request access', function () {
    Notification::fake();
    [$alex, $sam, , , $project, $shop, $payments] = accessTeam();
    $task = accessTask($project, $shop, $alex, 'Show VAT at checkout', also: [$payments]);
    $task->update(['external_key' => 'PIL-431']);

    // The person adding them is told before they try, and the invitation email names nothing.
    $this->actingAs($alex)->get(route('projects.tasks.show', [$project, $task]))->assertSeeInOrder(['data-add-person', 'Sam Dev', 'No access to every repository'], false);
    $this->post(route('projects.tasks.collaborators.store', [$project, $task]), ['user_id' => $sam->id])
        ->assertSessionHas('status', fn (string $status) => str_contains($status, 'GitHub says they can\'t read every repository'));

    Notification::assertSentTo($sam, TaskReviewRestrictedNotification::class, function ($notification) use ($sam) {
        $mail = $notification->toMail($sam);
        $text = $mail->subject.' '.implode(' ', $mail->introLines).' '.implode(' ', $mail->outroLines);

        return str_contains($text, 'Alex Owner') && ! str_contains($text, 'Show VAT') && ! str_contains($text, 'acme/') && ! str_contains($text, 'PIL-431');
    });
    Notification::assertNotSentTo($sam, TaskSharedNotification::class);

    $page = $this->actingAs($sam)->get(route('projects.tasks.show', [$project, $task]))
        ->assertStatus(403)
        ->assertSee('data-restricted-task', false)
        ->assertSee('Review request from Alex Owner')
        ->assertSee('Request access');

    foreach (['Show VAT at checkout', 'acme/payments', 'acme/shop', 'PIL-431', $task->description] as $secret) {
        $page->assertDontSee($secret);
    }

    // Everything else about the task stays shut, whatever the address.
    $this->get(route('projects.tasks.messages', [$project, $task]))->assertStatus(403)->assertDontSee('Show VAT at checkout');
    $this->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Hello'])->assertStatus(403);

    $this->post(route('tasks.request-access', $task->id))->assertRedirect()->assertSessionHas('status');
    $this->get(route('projects.tasks.show', [$project, $task]))->assertStatus(403)->assertSee('data-access-requested', false)->assertDontSee('acme/payments');

    // Told once, to whoever administers the missing repository on GitHub. It names that repository only.
    Notification::assertSentToTimes($alex, TaskAccessRequestedNotification::class, 1);
    Notification::assertSentTo($alex, TaskAccessRequestedNotification::class, fn ($notification) => $notification->repository->full_name === 'acme/payments' && $notification->administers
        && ! str_contains(implode(' ', $notification->toMail($alex)->introLines), 'Show VAT'));
    $this->post(route('tasks.request-access', $task->id))->assertRedirect();
    Notification::assertSentToTimes($alex, TaskAccessRequestedNotification::class, 1);

    expect(AuditEvent::where('action', 'task.access_requested')->sole()->metadata['repository_ids'])->toBe([$payments->id]);

    // Access given on GitHub opens the task without anyone doing anything in Pilot.
    config()->set('testing.access.acme/payments.sam', [102, 'read']);
    accessAges();
    $this->get(route('projects.tasks.show', [$project, $task]))->assertOk()->assertSee('Show VAT at checkout');
});

test('only someone invited to a task can ask for access to it', function () {
    Notification::fake();
    [$alex, $sam, , , $project, , $payments] = accessTeam();
    $task = accessTask($project, $payments, $alex, 'Rotate the card keys');
    [$outsider] = accessTeam();

    $this->actingAs($sam)->post(route('tasks.request-access', $task->id))->assertNotFound();
    $this->actingAs($outsider)->post(route('tasks.request-access', $task->id))->assertNotFound();
    $this->actingAs($sam)->post(route('tasks.request-access', 999999))->assertNotFound();

    Notification::assertNothingSent();
    expect(DB::table('task_access_requests')->count())->toBe(0);
});

test('access taken away on GitHub closes an open task within minutes, and a renamed account inherits nothing', function () {
    [$alex, $sam, , , $project, $shop] = accessTeam();
    $task = accessTask($project, $shop, $sam, 'Fix the basket total');

    $this->actingAs($sam)->get(route('projects.tasks.show', [$project, $task]))->assertOk();

    config()->set('testing.access.acme/shop', ['alex' => [101, 'write']]);
    $this->get(route('projects.tasks.show', [$project, $task]))->assertOk();

    accessAges();
    $this->get(route('projects.tasks.show', [$project, $task]))->assertStatus(403)->assertDontSee('Fix the basket total');

    // Someone else now holds the login "sam" on GitHub: the account id doesn't match Sam's.
    config()->set('testing.access.acme/shop', ['alex' => [101, 'write'], 'sam' => [999, 'admin']]);
    accessAges();
    $this->get(route('projects.tasks.show', [$project, $task]))->assertStatus(403);
});

test('a GitHub outage neither grants access nor takes it away at once, and old answers stop counting', function () {
    [$alex, $sam, , , $project, $shop, $payments] = accessTeam();
    $mine = accessTask($project, $shop, $sam, 'Fix the basket total');
    $theirs = accessTask($project, $payments, $alex, 'Rotate the card keys');

    config()->set('testing.github_down', true);
    accessAges();

    $this->actingAs($sam)->get(route('projects.tasks.show', [$project, $mine]))->assertOk();
    $this->get(route('projects.tasks.show', [$project, $theirs]))->assertNotFound();

    accessAges(60 * RepositoryAccess::MAX_AGE_HOURS + 5);
    $this->get(route('projects.tasks.show', [$project, $mine]))->assertStatus(403);
    $this->get(route('tasks.index', ['scope' => 'all']))->assertDontSee('Fix the basket total');
});

test('unlinking a GitHub account drops every grant it had', function () {
    [, $sam, , , , $shop] = accessTeam();
    expect(app(RepositoryAccess::class)->can($sam, $shop->fresh()))->toBeTrue();

    $sam->forceFill(['github_user_id' => null])->save();

    expect(app(RepositoryAccess::class)->can($sam->fresh(), $shop->fresh()))->toBeFalse()
        ->and(app(RepositoryAccess::class)->verify($sam->fresh(), $shop->fresh()))->toBeFalse();
});

test('emails that name a task go only to people who can still see it', function () {
    Notification::fake();
    [$alex, $sam, , , $project, $shop] = accessTeam();
    $task = accessTask($project, $shop, $sam, 'Fix the basket total');
    $task->collaborators()->attach($alex->id, ['added_by' => $sam->id]);
    $task->forceFill(['attention_key' => 'plan:1', 'attention_since' => now()->subHour()])->saveQuietly();
    $key = app(TaskAttention::class)->of($task->fresh())['key'];
    $task->forceFill(['attention_key' => $key])->saveQuietly();

    // Sam started the task, then lost the repository on GitHub.
    config()->set('testing.access.acme/shop', ['alex' => [101, 'write']]);
    app(RepositoryAccess::class)->refresh($project->organisation);

    app(AttentionEmails::class)->run();

    Notification::assertNotSentTo($sam, TaskNeedsYouNotification::class);
    app(TaskCollaborators::class)->email($task, $alex, $sam, 'Can you look?', added: false);
    Notification::assertNotSentTo($sam, TaskSharedNotification::class);
    Notification::assertSentTo($sam, TaskReviewRestrictedNotification::class);
});

test('a workflow still followed by a repository someone can\'t see can\'t be removed by them', function () {
    [$alex, $sam, , $organisation, , , $payments] = accessTeam();
    $organisation->members()->updateExistingPivot($sam->id, ['role' => OrganisationRole::Admin]);
    $workflow = app(WorkflowService::class)->create($organisation, $alex, 'Payments');
    $payments->update(['workflow_id' => $workflow->id]);

    $this->actingAs($sam)->delete(route('settings.workflows.destroy', $workflow))->assertSessionHas('error', 'Move its repositories to another workflow first.');
    $this->get(route('settings.workflows'))->assertDontSee('acme/payments');

    expect($workflow->fresh())->not->toBeNull();
});

test('another team\'s access setting can\'t be changed', function () {
    [, , , $organisation] = accessTeam();
    [$outsider, , , $theirs] = accessTeam(follow: false);

    // The setting changed is always the signed-in person's own team's.
    $this->actingAs($outsider)->put(route('repositories.access'), ['repository_access' => 'provider'])->assertSessionHas('status');
    $this->put(route('repositories.access'), ['repository_access' => 'team'])->assertSessionHas('status');

    expect($organisation->fresh()->repository_access)->toBe('provider')
        ->and($theirs->fresh()->repository_access)->toBe('team');
});

test('a new team follows GitHub and GitLab from the start, and an older team keeps its setting until an owner reviews it', function () {
    $founder = User::factory()->create();
    $new = app(OrganisationService::class)->create($founder, 'Fresh Start');

    expect($new->fresh()->repository_access)->toBe('provider')
        ->and($new->fresh()->repository_access_reviewed_at)->not->toBeNull();

    // A team from before the change: still shared with everyone, and nothing moves by itself.
    [$alex, $sam, , $organisation] = accessTeam(follow: false);
    expect($organisation->repository_access)->toBe('team')->and($organisation->repository_access_reviewed_at)->toBeNull();

    $this->actingAs($sam)->get(route('repositories.index'))->assertOk()->assertSee('acme/payments')->assertDontSee('data-access-review', false);
    $this->actingAs($alex)->get(route('repositories.index'))->assertSee('data-access-review', false);

    // Confirming what the team already has is a review too, and is audited.
    $this->put(route('repositories.access'), ['repository_access' => 'team'])->assertSessionHas('status');
    expect($organisation->fresh()->repository_access)->toBe('team')
        ->and($organisation->fresh()->repository_access_reviewed_at)->not->toBeNull()
        ->and(AuditEvent::where('action', 'organisation.repository_access_changed')->where('organisation_id', $organisation->id)->latest('id')->first()->metadata)->toMatchArray(['from' => 'team', 'to' => 'team']);

    $this->get(route('repositories.index'))->assertDontSee('data-access-review', false);
});

/**
 * A GitLab repository beside the team's GitHub ones, and what gitlab.com shows each person's own
 * token. $levels maps a token to the access level GitLab reports for it; a token left out gets a 404.
 */
function accessGitLab(Organisation $organisation, Project $project, array $people, array $levels, string $visibility = 'private'): ProjectRepository
{
    config()->set('pilot.gitlab.hosts', ['gitlab.com']);
    config()->set('testing.gitlab', $levels);
    config()->set('testing.gitlab_visibility', $visibility);
    $linker = null;

    foreach ($people as $index => $person) {
        $connection = GitLabConnection::create(['organisation_id' => $organisation->id, 'user_id' => $person->id, 'host' => 'gitlab.com', 'token' => "glpat-{$person->id}", 'token_hint' => 'x', 'gitlab_user_id' => 900 + $index, 'gitlab_username' => "gl-{$person->id}", 'verified_at' => now()]);
        $linker ??= $connection;
    }

    Http::fake(['gitlab.com/api/v4/projects/77' => function ($request) {
        $level = config('testing.gitlab')[Str::after($request->header('PRIVATE-TOKEN')[0] ?? $request->header('Authorization')[0] ?? '', 'Bearer ')] ?? null;

        return config('testing.gitlab_down') ? Http::response('', 503)
            : ($level === null ? Http::response(['message' => '404 Project Not Found'], 404)
                : Http::response(['id' => 77, 'path_with_namespace' => 'acme/legacy', 'default_branch' => 'main', 'visibility' => config('testing.gitlab_visibility'), 'permissions' => ['project_access' => $level ? ['access_level' => $level] : null, 'group_access' => null]]));
    }]);

    return ProjectRepository::factory()->for($project)->create([
        'provider' => ProjectRepository::PROVIDER_GITLAB, 'full_name' => 'acme/legacy', 'github_installation_id' => null, 'github_repository_id' => null,
        'gitlab_connection_id' => $linker?->id, 'gitlab_host' => 'gitlab.com', 'gitlab_project_id' => 77,
    ]);
}

test('a GitLab repository is shown only to people whose own GitLab account can read it', function () {
    [$alex, $sam, $riley, $organisation, $project] = accessTeam();
    // Alex maintains it, Sam is only a guest of the private project, and Riley has connected no token.
    $legacy = accessGitLab($organisation, $project, [$alex, $sam], ["glpat-{$alex->id}" => 40, "glpat-{$sam->id}" => 10]);
    $access = app(RepositoryAccess::class);
    $access->refresh($organisation);
    $task = accessTask($project, $legacy->fresh(), $alex, 'Retire the legacy importer');

    expect($access->can($alex, $legacy->fresh()))->toBeTrue()
        ->and($access->can($sam, $legacy->fresh()))->toBeFalse()
        ->and($access->can($riley, $legacy->fresh()))->toBeFalse()
        ->and(DB::table('repository_access')->where('project_repository_id', $legacy->id)->where('user_id', $alex->id)->value('permission'))->toBe('admin');

    $this->actingAs($alex)->get(route('repositories.index'))->assertSee('acme/legacy');
    $this->get(route('projects.tasks.show', [$project, $task]))->assertOk();
    $this->actingAs($sam)->get(route('repositories.index'))->assertDontSee('acme/legacy');
    $this->get(route('tasks.index'))->assertDontSee('Retire the legacy importer');
    $this->get(route('projects.tasks.show', [$project, $task]))->assertNotFound();
    $this->actingAs($riley)->get(route('projects.tasks.show', [$project, $task]))->assertNotFound();

    // GitLab makes Sam a reporter: Pilot follows at the next refresh, with no setting to change in Pilot.
    config()->set('testing.gitlab', ["glpat-{$alex->id}" => 40, "glpat-{$sam->id}" => 20]);
    $access->refresh($organisation);
    $this->actingAs($sam)->get(route('projects.tasks.show', [$project, $task]))->assertOk();
});

test('a team that shares everything still shares its GitLab repositories, and an internal GitLab project is read by anyone GitLab shows it to', function () {
    [$alex, $sam, , $organisation, $project] = accessTeam(follow: false);
    $legacy = accessGitLab($organisation, $project, [$alex, $sam], ["glpat-{$alex->id}" => 40, "glpat-{$sam->id}" => 0], 'internal');
    $access = app(RepositoryAccess::class);

    expect($access->can($sam, $legacy->fresh()))->toBeTrue();

    $access->setMode($organisation, $alex, RepositoryAccess::MODE_PROVIDER);

    // No membership, but GitLab shows an internal project's code to every signed-in account.
    expect($access->can($sam, $legacy->fresh()))->toBeTrue()
        ->and(DB::table('repository_access')->where('project_repository_id', $legacy->id)->where('user_id', $sam->id)->value('permission'))->toBe('read');
});

test('GitLab access is asked again when a task is opened, survives an outage only for a day, and goes with the token', function () {
    [$alex, $sam, , $organisation, $project] = accessTeam();
    $legacy = accessGitLab($organisation, $project, [$alex, $sam], ["glpat-{$alex->id}" => 40, "glpat-{$sam->id}" => 30]);
    $access = app(RepositoryAccess::class);
    $access->refresh($organisation);
    $task = accessTask($project, $legacy->fresh(), $alex, 'Retire the legacy importer');
    $this->actingAs($sam)->get(route('projects.tasks.show', [$project, $task]))->assertOk();

    // Removed from the project on GitLab: the open task closes once the answer is a few minutes old.
    config()->set('testing.gitlab', ["glpat-{$alex->id}" => 40]);
    accessAges();
    $this->get(route('projects.tasks.show', [$project, $task]))->assertNotFound();

    // An outage is not a refusal and not a grant.
    config()->set('testing.gitlab', ["glpat-{$alex->id}" => 40, "glpat-{$sam->id}" => 30]);
    $access->refresh($organisation);
    config()->set('testing.gitlab_down', true);
    accessAges();
    expect($access->refresh($organisation))->toBe(2);
    $this->get(route('projects.tasks.show', [$project, $task]))->assertOk();
    accessAges(60 * 25);
    $this->get(route('projects.tasks.show', [$project, $task]))->assertNotFound();

    // Sam's token is removed: nothing is left to say who Sam is on GitLab.
    config()->set('testing.gitlab_down', false);
    $access->refresh($organisation);
    expect($access->can($sam, $legacy->fresh()))->toBeTrue();
    GitLabConnection::where('user_id', $sam->id)->first()->delete();
    expect($access->can($sam, $legacy->fresh()))->toBeFalse()
        ->and($access->verify($sam, $legacy->fresh()))->toBeFalse();
});

test('any member connects their own GitLab token on their account page, and sees what GitLab lets that account read', function () {
    [$alex, , $riley, $organisation, $project] = accessTeam();
    $legacy = accessGitLab($organisation, $project, [$alex], ["glpat-{$alex->id}" => 40, 'glpat-rileys-own-token-0001' => 30]);
    Http::fake([
        'gitlab.com/api/v4/user' => Http::response(['id' => 955, 'username' => 'riley-gl']),
        'gitlab.com/api/v4/personal_access_tokens/self' => Http::response(['scopes' => ['read_api'], 'expires_at' => now()->addMonth()->toDateString()]),
    ]);
    app(RepositoryAccess::class)->refresh($organisation);

    // Riley is a developer, not an admin: no group settings page is needed to prove who they are on GitLab.
    $this->actingAs($riley)->get(route('repositories.index'))->assertDontSee('acme/legacy');
    $this->get(route('settings.account'))->assertOk()->assertSee('GitLab accounts')->assertSee('gitlab.com');

    $this->put(route('settings.account.gitlab'), ['host' => 'gitlab.com', 'token' => 'glpat-rileys-own-token-0001'])->assertSessionHas('status');

    expect(GitLabConnection::where('user_id', $riley->id)->value('gitlab_username'))->toBe('riley-gl')
        ->and(AuditEvent::where('action', 'gitlab.connection.saved')->where('actor_id', $riley->id)->exists())->toBeTrue();
    $this->get(route('repositories.index'))->assertSee('acme/legacy');
    $this->get(route('settings.account'))->assertSee('Connected as riley-gl')->assertDontSee('glpat-rileys-own-token-0001');

    $this->delete(route('settings.account.gitlab.destroy'), ['host' => 'gitlab.com'])->assertSessionHas('status');
    $this->get(route('repositories.index'))->assertDontSee('acme/legacy');

    // A host this Pilot isn't set up for is refused before anything is sent to it.
    $this->put(route('settings.account.gitlab'), ['host' => 'gitlab.example.test', 'token' => 'glpat-rileys-own-token-0001'])->assertSessionHasErrors('host');
});

test('everything under a hidden task is refused on the server: messages, plans, images, ticket files, people and search', function () {
    [$alex, $sam, , , $project, $shop, $payments] = accessTeam();
    $task = accessTask($project, $shop, $alex, 'Rotate the card keys', [$payments]);
    $message = $task->messages()->create(['role' => 'assistant', 'status' => 'complete', 'body' => 'Here is the secret plan.']);
    $plan = $task->plans()->create(['version' => 1, 'body' => 'Rotate everything.', 'status' => 'proposed', 'task_message_id' => $message->id]);
    $this->actingAs($sam);

    // Every route under a task, present and future, rather than a list someone has to keep up.
    $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => in_array('task', $route->parameterNames(), true));
    expect($routes->count())->toBeGreaterThan(20);

    foreach ($routes as $route) {
        $method = strtolower(collect($route->methods())->reject(fn ($verb) => $verb === 'HEAD')->first());
        $url = route($route->getName(), collect($route->parameterNames())->mapWithKeys(fn ($name) => [$name => match ($name) {
            'project' => $project->id, 'task' => $task->id, 'plan' => $plan->id, 'message' => $message->id, default => 1,
        }])->all());

        expect($this->{$method}($url, ['body' => 'Let me in', 'note' => 'x', 'user_id' => $sam->id])->status())->toBe(404, "{$method} {$url}");
    }

    expect($plan->fresh()->status)->toBe('proposed')
        ->and($task->messages()->count())->toBe(1);

    $this->get(route('tasks.index', ['q' => 'card keys']))->assertOk()->assertDontSee('Rotate the card keys');
    $this->get(route('tasks.index', ['scope' => 'all']))->assertDontSee('Rotate the card keys');
    $this->get(route('dashboard'))->assertDontSee('Rotate the card keys')->assertDontSee('acme/payments');
});

test('every signed-in route that names a task goes through the repository access check', function () {
    $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => in_array('task', $route->parameterNames(), true) || in_array('restricted', $route->parameterNames(), true));

    expect($routes)->not->toBeEmpty();

    foreach ($routes as $route) {
        // The check is part of the web group, so a task route outside it would skip it.
        expect($route->gatherMiddleware())->toContain('web', 'auth');
    }
});

test('the spend report names only the tasks its reader can see, while totals still count them all', function () {
    [$alex, $sam, , $organisation, $project, $shop, $payments] = accessTeam();
    $organisation->members()->updateExistingPivot($sam->id, ['role' => OrganisationRole::Admin]);
    $hidden = accessTask($project, $payments, $alex, 'Rotate the card keys');
    $seen = accessTask($project, $shop, $alex, 'Tidy the basket');

    foreach ([$hidden, $seen] as $task) {
        $task->messages()->create(['role' => 'assistant', 'status' => 'complete', 'body' => 'Done', 'model' => 'claude-sonnet-5-5', 'input_tokens' => 1000, 'output_tokens' => 1000]);
    }

    RepositoryAccess::actAs($sam);
    $report = app(SpendReport::class)->for($organisation, now()->subDay(), now()->addDay());
    RepositoryAccess::actAs(null);

    expect($report['tasks']->pluck('label')->all())->toBe(['Tidy the basket'])
        ->and($report['total']['replies'])->toBe(2);
});

test('background work sees every task, and the viewer never carries over from a request', function () {
    [$alex, $sam, , , $project, , $payments] = accessTeam();
    accessTask($project, $payments, $alex, 'Rotate the card keys');

    $this->actingAs($sam)->get(route('tasks.index', ['scope' => 'all']))->assertDontSee('Rotate the card keys');

    expect(RepositoryAccess::viewer())->toBeNull()
        ->and(Task::count())->toBe(1);

    RepositoryAccess::actAs($sam);
    expect(Task::count())->toBe(0)
        ->and(ProjectRepository::pluck('full_name')->all())->toBe(['acme/shop'])
        ->and(RepositoryAccess::unrestricted(fn () => Task::count()))->toBe(1);
    RepositoryAccess::actAs(null);
});

test('a ticket that is already a task on a repository someone can\'t read is refused, not duplicated, and names nothing', function () {
    [$alex, $sam, , , $project, $shop, $payments] = accessTeam();
    $task = accessTask($project, $payments, $alex, 'Rotate the card keys');
    $task->update(['source' => Task::SOURCE_JIRA, 'external_id' => 'PAY-7', 'external_url' => 'https://acme.atlassian.net/browse/PAY-7']);
    // Sam's view is checked first, so access is known before the import.
    $this->actingAs($sam)->get(route('tasks.index', ['scope' => 'all']))->assertDontSee('Rotate the card keys');

    RepositoryAccess::actAs($sam);
    try {
        expect(fn () => app(TaskService::class)->import($project, $sam, $shop, Task::SOURCE_JIRA, 'PAY-7', 'https://acme.atlassian.net/browse/PAY-7', 'Card keys', 'From Jira'))
            ->toThrow(InvalidArgumentException::class, TaskService::HIDDEN_TICKET_TASK);
    } finally {
        RepositoryAccess::actAs(null);
    }

    expect(Task::where('external_id', 'PAY-7')->count())->toBe(1)
        ->and(TaskService::HIDDEN_TICKET_TASK)->not->toContain('Rotate')->not->toContain('payments');
});

test('a plan can be sent for review only to an approver who can read every repository, who is then asked and emailed', function () {
    [$alex, $sam, , $organisation, $project, $shop, $payments] = accessTeam();
    $organisation->members()->updateExistingPivot($sam->id, ['approves_plans' => true]);
    Notification::fake();
    $both = accessTask($project, $shop, $alex, 'Split the invoice', [$payments]);
    $plan = $both->plans()->create(['version' => 1, 'body' => "Summary.\n\n## Steps\n1. One", 'status' => 'proposed', 'task_message_id' => $both->messages()->create(['role' => 'assistant', 'status' => 'complete', 'body' => 'Here is a plan.'])->id]);

    // Sam can't read payments: offered, but greyed with the reason, and refused on the server.
    $this->actingAs($alex)->get(route('projects.tasks.show', [$project, $both]))
        ->assertSee('Who should review plan v1?')->assertSee('No access to acme/payments');
    $this->post(route('projects.tasks.plans.reviewer', [$project, $both, $plan]), ['reviewer_id' => $sam->id])->assertSessionHas('error');
    expect($both->fresh()->plan_reviewer_id)->toBeNull();

    $shopOnly = accessTask($project, $shop, $alex, 'Fix the basket');
    $plan = $shopOnly->plans()->create(['version' => 1, 'body' => 'Summary.', 'status' => 'proposed', 'task_message_id' => $shopOnly->messages()->create(['role' => 'assistant', 'status' => 'complete', 'body' => 'Here is a plan.'])->id]);
    $this->post(route('projects.tasks.plans.reviewer', [$project, $shopOnly, $plan]), ['reviewer_id' => $sam->id])->assertSessionHas('status');

    expect($shopOnly->fresh()->plan_reviewer_id)->toBe($sam->id)
        ->and($shopOnly->collaborators()->whereKey($sam->id)->exists())->toBeTrue()
        ->and(AuditEvent::where('action', 'task.plan_review_requested')->sole()->metadata)->toMatchArray(['reviewer_id' => $sam->id, 'version' => 1]);
    Notification::assertSentTo($sam, PlanReviewRequestedNotification::class);

    // It needs Sam now; for Alex it is with Sam, though Alex may still approve it.
    $samView = app(TaskAttention::class)->forUser($sam, collect([$shopOnly->fresh()->load('planReviewer')]))->first();
    $alexView = app(TaskAttention::class)->forUser($alex, collect([$shopOnly->fresh()->load('planReviewer')]))->first();
    expect($samView['mine'])->toBeTrue()->and($samView['state']['label'])->toBe('Plan to review')
        ->and($alexView['mine'])->toBeFalse()->and($alexView['state']['label'])->toBe('With Sam Dev · reviewing the plan');
    $this->actingAs($alex)->get(route('projects.tasks.show', [$project, $shopOnly]))
        ->assertSee('With Sam Dev')->assertSee('reviewing the plan')->assertSee('Sam Dev can approve this version or ask for changes.');

    $this->actingAs($sam)->get(route('projects.tasks.show', [$project, $shopOnly]))->assertSee('Alex Owner asked you to review plan v1.');

    // Deciding the plan ends the request.
    $this->actingAs($sam)->post(route('projects.tasks.plans.approve', [$project, $shopOnly, $plan]));
    expect($shopOnly->fresh()->plan_reviewer_id)->toBeNull();
});

test('a plan reviewer from another team is refused like a stranger', function () {
    [$alex, , , , $project, $shop] = accessTeam();
    [$otherAlex] = accessTeam();
    $task = accessTask($project, $shop, $alex, 'Fix the basket');
    $plan = $task->plans()->create(['version' => 1, 'body' => 'Summary.', 'status' => 'proposed']);

    $this->actingAs($alex)->post(route('projects.tasks.plans.reviewer', [$project, $task, $plan]), ['reviewer_id' => $otherAlex->id])
        ->assertSessionHas('error', 'That person can\'t approve plans on this team.');
    expect($task->fresh()->plan_reviewer_id)->toBeNull();
});

// Testing inside Pilot (UAT): testers are checked against every repository before they are asked.

/** A team with an open, green pull request: Alex owns it, Sam is an approver who can read acme/shop. */
function testingTeam(): array
{
    [$alex, $sam, $riley, $organisation, $project, $shop, $payments] = accessTeam();
    DB::table('organisation_user')->where('organisation_id', $organisation->id)->where('user_id', $sam->id)->update(['approves_plans' => true]);
    $task = accessTask($project, $shop, $alex, 'Show VAT at checkout');
    $task->update(['status' => Task::STATUS_PR_OPEN, 'pull_request_number' => 7, 'branch' => 'pilot/vat', 'checks_state' => Task::CHECKS_PASSING, 'checks_sha' => str_repeat('a', 40)]);

    return [$alex, $sam, $riley, $project, $task->fresh(), $shop, $payments];
}

test('a reviewer or tester who turned those emails off is asked in Pilot without an email', function () {
    [$alex, $sam, , $organisation, $project, $shop] = accessTeam();
    $organisation->members()->updateExistingPivot($sam->id, ['approves_plans' => true]);
    $sam->update(['email_review_requests' => false]);
    Notification::fake();
    $task = accessTask($project, $shop, $alex, 'Fix the basket');
    $plan = $task->plans()->create(['version' => 1, 'body' => 'Summary.', 'status' => 'proposed', 'task_message_id' => $task->messages()->create(['role' => 'assistant', 'status' => 'complete', 'body' => 'Here is a plan.'])->id]);

    $this->actingAs($alex)->post(route('projects.tasks.plans.reviewer', [$project, $task, $plan]), ['reviewer_id' => $sam->id])
        ->assertSessionHas('status', 'Sam Dev has been asked to review plan v1. They\'ll see it under Needs you.');

    expect($task->fresh()->plan_reviewer_id)->toBe($sam->id);
    Notification::assertNothingSent();
});

function attentionFor(User $user, Task $task): array
{
    return app(TaskAttention::class)->forUser($user, collect([$task->fresh()]))->first();
}

test('a green pull request is offered for testing, and handing it to an approver emails them, audits it and makes it theirs', function () {
    Notification::fake();
    [$alex, $sam, $riley, $project, $task] = testingTeam();

    $this->actingAs($alex)->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()
        ->assertSee('data-testing-ready="before_merge"', false)
        ->assertSee('Test this change')->assertSee('This repository has no preview site linked.')->assertDontSee('Test it on the preview')
        ->assertSeeInOrder(['Riley Unlinked', 'Can\'t sign off testing yet', 'Sam Dev'], false);

    $this->post(route('projects.tasks.testing.store', [$project, $task]), ['tester_id' => $sam->id])
        ->assertSessionHas('status', 'Sam Dev has been asked to test it. They\'ve been emailed.');

    $run = TaskTestRun::sole();
    expect($task->fresh()->tester_id)->toBe($sam->id)
        ->and($run->commits)->toBe(['acme/shop' => str_repeat('a', 40)])
        ->and(AuditEvent::where('action', 'task.testing_requested')->where('subject_id', $task->id)->exists())->toBeTrue()
        ->and($task->fresh()->collaborators()->whereKey($sam->id)->exists())->toBeTrue()
        ->and(attentionFor($sam, $task)['state']['label'])->toBe('Testing to do')
        ->and(attentionFor($sam, $task)['mine'])->toBeTrue()
        ->and(attentionFor($alex, $task)['state']['label'])->toBe('With Sam Dev · testing');
    Notification::assertSentTo($sam, TestingRequestedNotification::class);

    $this->actingAs($sam)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('data-open-test="'.$run->id.'"', false)
        ->assertSee('The result is recorded against aaaaaaa.');
    // Nobody else is offered the same test twice.
    $this->actingAs($alex)->get(route('projects.tasks.show', [$project, $task]))->assertDontSee('data-testing-ready', false);
});

test('a fail needs a note, goes back to Pilot as the tester\'s message, and a pass is recorded against the commit', function () {
    [$alex, $sam, , $project, $task] = testingTeam();
    $run = app(TaskTesting::class)->request($task, $alex, $sam);
    Notification::fake();

    $this->actingAs($sam)->post(route('projects.tasks.testing.record', [$project, $task, $run]), ['result' => 'failed', 'note' => ' '])
        ->assertSessionHas('error', 'Say what went wrong, so Pilot knows what to fix.');
    expect($run->fresh()->status)->toBe(TaskTestRun::STATUS_REQUESTED);

    $this->post(route('projects.tasks.testing.record', [$project, $task, $run]), ['result' => 'failed', 'note' => 'VAT shows twice on the receipt.'])
        ->assertSessionHas('status');
    expect($run->fresh()->status)->toBe(TaskTestRun::STATUS_FAILED)
        ->and($task->fresh()->tester_id)->toBeNull()
        ->and($task->messages()->where('user_id', $sam->id)->value('body'))->toBe("Testing failed on aaaaaaa.\n\nVAT shows twice on the receipt.")
        ->and(AuditEvent::where('action', 'task.testing_failed')->exists())->toBeTrue();
    // Alex owns the task, so the fail is emailed to them as a failure.
    Notification::assertSentTo($alex, TaskNeedsYouNotification::class, fn ($n) => $n->reason === 'Testing failed');

    // The fixed commit is tested again and passes.
    $task->update(['checks_sha' => str_repeat('b', 40)]);
    $again = app(TaskTesting::class)->request($task->fresh(), $alex, $sam);
    $this->post(route('projects.tasks.testing.record', [$project, $task, $again]), ['result' => 'passed'])->assertSessionHas('status');

    expect($task->fresh()->testing_passed_at)->not->toBeNull()
        ->and(app(TaskTesting::class)->readiness($task->fresh()))->toBeNull()
        ->and(AuditEvent::where('action', 'task.testing_passed')->exists())->toBeTrue();
    $this->get(route('projects.tasks.show', [$project, $task]))->assertSee('Passed by Sam Dev on bbbbbbb');
});

test('the conversation says who was asked to test and what they recorded, in each person\'s own words', function () {
    [$alex, $sam, , $project, $task] = testingTeam();
    $run = app(TaskTesting::class)->request($task, $alex, $sam);
    $this->actingAs($sam)->post(route('projects.tasks.testing.record', [$project, $task, $run]), ['result' => 'passed']);

    $this->actingAs($alex)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSeeInOrder(['You asked Sam Dev to test.', 'Sam Dev recorded a pass on aaaaaaa.']);
    $this->actingAs($sam)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSeeInOrder(['Alex Owner asked you to test.', 'You recorded a pass on aaaaaaa.']);
});

test('a result for an older commit is refused, and only the person asked can record one', function () {
    [$alex, $sam, , $project, $task] = testingTeam();
    $run = app(TaskTesting::class)->request($task, $alex, $sam);

    $this->actingAs($alex)->post(route('projects.tasks.testing.record', [$project, $task, $run]), ['result' => 'passed'])
        ->assertSessionHas('error', 'Only the person asked to test can record the result.');

    $task->update(['checks_sha' => str_repeat('c', 40)]);
    $this->actingAs($sam)->post(route('projects.tasks.testing.record', [$project, $task, $run]), ['result' => 'passed'])
        ->assertSessionHas('error', fn (string $error) => str_contains($error, 'newer commit'));
    expect($run->fresh()->status)->toBe(TaskTestRun::STATUS_OUTDATED)
        ->and($task->fresh()->tester_id)->toBeNull()
        ->and($task->fresh()->testing_passed_at)->toBeNull();
});

test('someone who can\'t read every repository on the task, or isn\'t on the team, can\'t be asked to test it', function () {
    [$alex, $sam, , $project, $task, , $payments] = testingTeam();
    DB::table('task_repositories')->insert(['task_id' => $task->id, 'project_repository_id' => $payments->id, 'primary' => false, 'created_at' => now(), 'updated_at' => now()]);

    $this->actingAs($alex)->get(route('projects.tasks.show', [$project, $task]))->assertSee('No access to acme/payments');
    $this->post(route('projects.tasks.testing.store', [$project, $task]), ['tester_id' => $sam->id])
        ->assertSessionHas('error', fn (string $error) => str_contains($error, 'No access to acme/payments'));

    $stranger = User::factory()->create();
    Organisation::factory()->create()->members()->attach($stranger->id, ['role' => OrganisationRole::Owner]);
    $this->post(route('projects.tasks.testing.store', [$project, $task]), ['tester_id' => $stranger->id])
        ->assertSessionHas('error', 'That person can\'t sign off testing on this team.');
    // Nor can someone from another team hand it out.
    $this->actingAs($stranger)->post(route('projects.tasks.testing.store', [$project, $task]), ['tester_id' => $stranger->id])->assertNotFound();

    expect(TaskTestRun::count())->toBe(0);
});

test('a workflow that tests after merging keeps the merged task open until testing passes', function () {
    [$alex, $sam, , $project, $task] = testingTeam();
    $workflow = app(WorkflowService::class)->createFromTemplate($project->organisation, $alex, 'Test after merge', 'uat-after');
    $task->update(['workflow_version_id' => $workflow->latestVersion()->first()->id, 'status' => Task::STATUS_MERGED, 'merged_at' => now()]);
    $task = $task->fresh();

    expect(app(TaskLifecycle::class)->stateOf($task))->toBe(TaskLifecycle::FEEDBACK)
        ->and(attentionFor($alex, $task)['state']['label'])->toBe('Merged, ready for testing');
    $this->actingAs($alex)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('data-testing-ready="after_merge"', false)
        ->assertSee('Test the merged change');

    $this->post(route('projects.tasks.testing.store', [$project, $task]), ['tester_id' => $alex->id])->assertSessionHas('status');
    $this->post(route('projects.tasks.testing.record', [$project, $task, TaskTestRun::sole()]), ['result' => 'passed']);

    expect(app(TaskLifecycle::class)->stateOf($task->fresh()))->toBe(TaskLifecycle::DONE)
        ->and(attentionFor($alex, $task)['state']['label'])->toBe('Merged');
});

test('a failing check shows in the conversation as a decision, with Fix with Pilot and the logs', function () {
    [$alex, , , $project, $task] = testingTeam();
    $task->update(['checks_state' => Task::CHECKS_FAILING, 'checks_failing' => 'tests', 'pull_request_url' => 'https://github.com/acme/shop/pull/7']);

    $this->actingAs($alex)->get(route('projects.tasks.show', [$project, $task]))
        ->assertSee('data-check-failing', false)
        ->assertSee('tests is failing')
        ->assertSee(route('projects.tasks.check-logs', [$project, $task, $task->project_repository_id]), false)
        // Nothing to test while a check fails.
        ->assertDontSee('data-testing-ready', false);
});

test('an error page never lists tasks the person can\'t see', function (string $address) {
    [$alex, $sam, , , $project, $shop, $payments] = accessTeam(follow: true);
    $open = accessTask($project, $shop, $alex, 'Open to Sam');
    $hidden = accessTask($project, $payments, $alex, 'Rotate the payment keys');

    // Everyone's tasks in the sidebar, which is where a missing viewer would show.
    $this->actingAs($sam)->get(route('projects.tasks.show', [$project, $open, 'scope' => 'all']))->assertOk()->assertSee('Open to Sam')->assertDontSee('Rotate the payment keys');
    $this->get(str_replace('{hidden}', "/projects/{$project->id}/tasks/{$hidden->id}", $address))->assertNotFound()
        ->assertSee('Open to Sam')
        ->assertDontSee('Rotate the payment keys');
})->with(['the admin area' => '/admin', 'a hidden task' => '{hidden}', 'an unknown address' => '/no-such-page']);

test('a failing check or requested change is a person\'s to act on only when the workflow leaves it to people', function (string $setting, array $task, string $waiting, string $yours) {
    [$alex, , , $project, $subject] = testingTeam();
    $subject->update($task);
    expect(attentionFor($alex, $subject))->toMatchArray(['mine' => false])
        ->and(attentionFor($alex, $subject)['state']['label'])->toBe($waiting);

    $workflow = app(WorkflowService::class)->create($project->organisation, $alex, 'By hand');
    $settings = $workflow->latestVersion()->first()->settings()->toArray();
    app(WorkflowService::class)->update($workflow, $alex, 'By hand', WorkflowSettings::fromArray([...$settings, 'code_review' => [...$settings['code_review'], $setting => false]]));
    $subject->update(['workflow_version_id' => $workflow->versions()->orderByDesc('version')->first()->id]);

    $now = attentionFor($alex, $subject->fresh());
    expect($now['mine'])->toBeTrue()->and($now['state']['label'])->toBe($yours);
})->with([
    'checks' => ['fix_failed_checks', ['checks_state' => Task::CHECKS_FAILING, 'checks_failing' => 'tests', 'checks_sha' => 'abc'], 'Checks failing', 'Checks failing, fix needed'],
    'reviews' => ['answer_reviews', ['pull_request_reviews' => ['sam' => ['login' => 'sam', 'state' => Task::REVIEW_CHANGES_REQUESTED, 'at' => '2026-12-20T10:00:00Z']]], 'Changes requested on GitHub', 'Changes requested, reply needed'],
]);

test('the end of a failed check\'s log shows in the terminal viewer inside the conversation', function () {
    [$alex, , , $project, $task] = testingTeam();
    $task->messages()->create(['role' => TaskMessage::ROLE_USER, 'source' => TaskMessage::SOURCE_GITHUB, 'status' => TaskMessage::STATUS_COMPLETE,
        'body' => "**Checks failed**\n\nEnd of the log:\n```\nRunning tests\nFAILED <b>one</b>\n```\n\nAsk in the chat."]);

    $page = $this->actingAs($alex)->get(route('projects.tasks.show', [$project, $task]))->assertOk()
        ->assertSee('data-lifna-log', false)->assertSee('End of the log')->assertSee('FAILED &lt;b&gt;one&lt;/b&gt;', false)->assertSee('Ask in the chat.');
    expect($page->getContent())->not->toContain('<p>End of the log:');
});

test('testing isn\'t offered while a conflict or a requested change means another commit is coming', function () {
    [$alex, , , , $task] = testingTeam();
    expect(app(TaskTesting::class)->readiness($task))->toBe('before_merge');

    $task->update(['pull_request_reviews' => ['sam' => ['login' => 'sam', 'state' => Task::REVIEW_CHANGES_REQUESTED, 'at' => '2026-12-20T10:00:00Z']]]);
    expect(app(TaskTesting::class)->readiness($task->fresh()))->toBeNull();
});
