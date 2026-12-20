<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Notifications\TaskAccessRequestedNotification;
use App\Notifications\TaskNeedsYouNotification;
use App\Notifications\TaskReviewRestrictedNotification;
use App\Notifications\TaskSharedNotification;
use App\Services\Repositories\RepositoryAccess;
use App\Services\Tasks\AttentionEmails;
use App\Services\Tasks\TaskAttention;
use App\Services\Tasks\TaskCollaborators;
use App\Services\Workflows\WorkflowService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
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
    $this->get(route('projects.show', $project))->assertOk()->assertDontSee('acme/payments')->assertDontSee('Rotate the card keys');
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
    $this->actingAs($alex)->get(route('projects.tasks.show', [$project, $task]))->assertSee('Sam Dev (no access to every repository)');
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

test('another team\'s access setting can\'t be changed, and GitLab repositories stay shared with the team', function () {
    [, $sam, , $organisation, $project] = accessTeam();
    $gitlab = ProjectRepository::factory()->for($project)->create(['provider' => ProjectRepository::PROVIDER_GITLAB, 'full_name' => 'acme/legacy', 'github_installation_id' => null, 'github_repository_id' => null]);
    [$outsider, , , $theirs] = accessTeam(follow: false);

    // The setting changed is always the signed-in person's own team's.
    $this->actingAs($outsider)->put(route('repositories.access'), ['repository_access' => 'provider'])->assertSessionHas('status');
    $this->put(route('repositories.access'), ['repository_access' => 'team'])->assertSessionHas('status');
    expect($organisation->fresh()->repository_access)->toBe('provider')
        ->and($theirs->fresh()->repository_access)->toBe('team')
        ->and(app(RepositoryAccess::class)->can($sam, $gitlab->fresh()))->toBeTrue()
        ->and(app(RepositoryAccess::class)->can($outsider, $gitlab->fresh()))->toBeFalse();

    $this->actingAs($sam)->get(route('repositories.index'))->assertSee('acme/legacy');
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
