<?php

use App\Actions\Fortify\CreateNewUser;
use App\Models\JiraProjectLink;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\TaskTestRun;
use App\Models\User;
use App\Providers\DemoServiceProvider;
use App\Services\AI\AnthropicChat;
use App\Services\AI\AnthropicKeyVerifier;
use App\Services\Demo\DemoMode;
use App\Services\Demo\DemoSeeder;
use App\Services\Demo\DemoStore;
use App\Services\Demo\DemoWorld;
use App\Services\Demo\Simulated\DemoAnthropicChat;
use App\Services\Demo\Simulated\DemoAnthropicKeyVerifier;
use App\Services\Demo\Simulated\DemoFigmaClient;
use App\Services\Demo\Simulated\DemoGitHubApp;
use App\Services\Demo\Simulated\DemoGitLabClient;
use App\Services\Demo\Simulated\DemoJiraClient;
use App\Services\Demo\Simulated\DemoOutboxTransport;
use App\Services\Demo\Simulated\DemoPlanImplementer;
use App\Services\Demo\Simulated\SimulatedIntegrationRefused;
use App\Services\Figma\FigmaClient;
use App\Services\GitHub\GitHubApp;
use App\Services\GitLab\GitLabClient;
use App\Services\Jira\JiraClient;
use App\Services\Repositories\RepositoryAccess;
use App\Services\Tasks\AgentReplier;
use App\Services\Tasks\MergeReadiness;
use App\Services\Tasks\PlanImplementer;
use App\Services\Tasks\PlanService;
use App\Services\Tasks\TaskService;
use App\Services\Tasks\TaskTesting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Features;

/** Turns demo mode on for this test, as PILOT_DEMO=true on a preview would at boot. */
function enableDemo(array $config = []): void
{
    config(['pilot.demo.enabled' => true, 'pilot.demo.step_seconds' => 0, 'pilot.demo.password' => 'demo-password-for-tests', 'app.url' => 'https://pilot-pr-1.example.test', ...$config]);
    app()->register(DemoServiceProvider::class, force: true);
}

function seedDemo(): void
{
    enableDemo();
    test()->artisan('lifna:demo:seed', ['--if-enabled' => true])->assertSuccessful();
}

function demoUser(string $person): User
{
    return User::query()->where('email', DemoWorld::email($person))->firstOrFail();
}

/** A seeded scenario's task, found the way the guide lists them. */
function demoTask(string $scenario): Task
{
    $id = collect(app(DemoStore::class)->get('scenarios'))->firstWhere('key', $scenario)['task_id'];

    return RepositoryAccess::unrestricted(fn () => Task::query()->findOrFail($id));
}

function pullRequestPath(Task $task, string $action = ''): string
{
    return '/demo/github/'.$task->repository->full_name.'/pull/'.$task->pull_request_number.($action !== '' ? '/'.$action : '');
}

it('does nothing, successfully, when demo mode is off', function () {
    $this->artisan('lifna:demo:seed', ['--if-enabled' => true])->assertSuccessful()->expectsOutputToContain('nothing to seed');

    expect(User::query()->count())->toBe(0)
        ->and(DemoMode::active())->toBeFalse();
});

it('refuses to seed when asked outright with demo mode off', function () {
    $this->artisan('lifna:demo:seed')->assertFailed();

    expect(User::query()->count())->toBe(0);
});

it('never switches on in production, even when asked to', function () {
    app()->detectEnvironment(fn () => 'production');
    config(['pilot.demo.enabled' => true]);

    expect(DemoMode::active())->toBeFalse()
        ->and(DemoMode::requestedButRefused())->toBeTrue();

    $this->artisan('lifna:demo:seed', ['--if-enabled' => true])->assertFailed();
    $this->artisan('lifna:demo:reset', ['--force' => true])->assertFailed();
    expect(User::query()->count())->toBe(0);
});

it('never switches on for a forbidden host', function () {
    config(['pilot.demo.enabled' => true, 'app.url' => 'https://pilot.lifna.io', 'pilot.demo.forbidden_hosts' => ['pilot.lifna.io']]);

    expect(DemoMode::active())->toBeFalse();
    $this->artisan('lifna:demo:seed', ['--if-enabled' => true])->assertFailed();
});

it('revises a plan when changes are requested, investigation-only workflows included, and the latest version can be approved', function () {
    seedDemo();
    $chris = demoUser('chris');

    foreach (['investigation', 'journey'] as $scenario) {
        $task = demoTask($scenario);
        $plan = $task->latestPlan();
        $versions = $task->plans()->count();

        app(PlanService::class)->requestChanges($plan, $chris, 'Please also cover the empty state.');
        // The reply runs after the response in a real request; run it here if it hasn't run yet.
        $task->messages()->where('status', TaskMessage::STATUS_PENDING)->get()->each(fn ($reply) => app(AgentReplier::class)->reply($reply));

        $latest = $task->fresh()->latestPlan();
        expect($task->plans()->count())->toBe($versions + 1, $scenario)
            ->and($plan->fresh()->status)->toBe(TaskPlan::STATUS_CHANGES_REQUESTED)
            ->and($latest->status)->toBe(TaskPlan::STATUS_PROPOSED)
            ->and($latest->body)->toContain('Please also cover the empty state')
            ->and($task->fresh()->status)->toBe(Task::STATUS_PLAN_READY);

        $this->actingAs($chris)->get('/projects/'.$task->project_id.'/tasks/'.$task->id)->assertOk()
            ->assertSee('plans/'.$latest->id.'/approve', false);
    }
});

it('answers a follow-up question about a plan, and treats Fix and push as a small fix rather than a material change', function () {
    seedDemo();
    $chris = demoUser('chris');
    $run = fn (Task $task) => $task->messages()->where('status', TaskMessage::STATUS_PENDING)->get()->each(fn ($reply) => app(AgentReplier::class)->reply($reply));

    $journey = demoTask('journey');
    $version = $journey->plans()->max('version');
    app(TaskService::class)->sendMessage($journey, $chris, 'Will this cover the empty state as well?');
    $run($journey);
    expect($journey->messages()->reorder('id', 'desc')->first()->body)->toContain("Not as plan v{$version} stands")
        ->and($journey->plans()->max('version'))->toBe($version);

    $ci = demoTask('ci');
    $before = $ci->plans()->max('version');
    // Its next plan is waiting for approval, so Fix and push can't replace that with one that approves itself.
    expect(fn () => app(TaskService::class)->sendMessage($ci, $chris, '', fixAndPush: true))->toThrow(InvalidArgumentException::class, "Plan v{$before} is waiting for approval")
        ->and($ci->plans()->max('version'))->toBe($before);

    $small = demoTask('changes');
    $before = $small->plans()->max('version');
    app(TaskService::class)->sendMessage($small, $chris, 'Add a text label to the button.', fixAndPush: true);
    $run($small);
    $plan = $small->fresh()->latestPlan();
    expect($plan->version)->toBe($before + 1)
        ->and($small->messages()->where('role', TaskMessage::ROLE_ASSISTANT)->reorder('id', 'desc')->get()->pluck('body')->implode("\n"))
        ->not->toContain('needs more than the approved plan covers');
});

it('offers only tickets that can really be picked up: mine or unassigned, not in review, not already a task, never twice', function () {
    seedDemo();
    $chris = demoUser('chris');

    // Tickets to pick up: Chris's own, still in development, and not already tasks.
    $this->actingAs($chris)->get('/dashboard/tickets')->assertOk()
        ->assertSee('PIL-447')->assertSee('PIL-455')
        ->assertDontSee('PIL-458')  // Sam's
        ->assertDontSee('PIL-452')  // unassigned: on the Tickets page, not "assigned to you"
        ->assertDontSee('FERN-88'); // already in review in Jira

    // The full list explains instead of offering a pick-up that would be wrong.
    $project = demoTask('journey')->project;
    $page = $this->get('/projects/'.$project->id.'/tickets?scope=all')->assertOk();
    $page->assertSee('Sam Okafor&#039;s ticket', false)->assertSee('Already in review');
    expect(substr_count($page->getContent(), 'data-ticket="PIL-452"'))->toBe(1);

    // Picking the same ticket up twice ends on the one task.
    $first = $this->post('/projects/'.$project->id.'/jira', ['repository_id' => demoTask('journey')->project_repository_id, 'key' => 'PIL-447']);
    $again = $this->post('/projects/'.$project->id.'/jira', ['repository_id' => demoTask('journey')->project_repository_id, 'key' => 'PIL-447']);
    expect($first->headers->get('Location'))->toBe($again->headers->get('Location'))
        ->and(Task::query()->where('external_id', 'PIL-447')->count())->toBe(1);
});

it('refuses, saying how to fix it, when the preview has no database attached', function () {
    enableDemo();
    config(['pilot.demo.database_configured' => false]);

    $this->artisan('lifna:demo:seed', ['--if-enabled' => true])->assertFailed()->expectsOutputToContain('No database is configured');
    $this->artisan('lifna:demo:reset', ['--force' => true])->assertFailed()->expectsOutputToContain('Attach a database');

    // A SQLite file that isn't there is refused before migrating, so no throwaway file is created.
    $missing = sys_get_temp_dir().'/pilot-demo-missing-'.uniqid().'.sqlite';
    $default = config('database.default');
    config(['pilot.demo.database_configured' => true, 'database.connections.missing' => ['driver' => 'sqlite', 'database' => $missing, 'prefix' => ''], 'database.default' => 'missing']);
    try {
        $this->artisan('lifna:demo:seed', ['--if-enabled' => true])->assertFailed()->expectsOutputToContain('does not exist');
        $this->artisan('lifna:demo:reset', ['--force' => true])->assertFailed()->expectsOutputToContain('does not exist');
        expect(is_file($missing))->toBeFalse();
    } finally {
        config(['database.default' => $default]);
    }
});

it('refuses to seed or reset a database with a real account in it', function () {
    $real = User::factory()->create(['email' => 'someone@example.com']);
    enableDemo();

    $this->artisan('lifna:demo:seed', ['--if-enabled' => true])->assertFailed()->expectsOutputToContain('not a demonstration database');
    $this->artisan('lifna:demo:reset', ['--force' => true])->assertFailed();

    expect(User::query()->pluck('id')->all())->toBe([$real->id]);
});

it('seeds every scenario on the first deployment and keeps the data on the next', function () {
    seedDemo();

    $scenarios = collect(app(DemoStore::class)->get('scenarios'));
    expect($scenarios)->toHaveCount(22)
        ->and(User::query()->count())->toBe(count(DemoWorld::people()))
        ->and(User::query()->get()->every(fn (User $user) => DemoMode::isDemoEmail($user->email)))->toBeTrue();

    expect(demoTask('done')->status)->toBe(Task::STATUS_MERGED)
        ->and(demoTask('journey')->status)->toBe(Task::STATUS_PLAN_READY)
        ->and(demoTask('journey')->legs())->toHaveCount(2)
        ->and(demoTask('ci')->checks_state)->toBe(Task::CHECKS_FAILING)
        // One failure waits on a plan, the other is there for Fix with Pilot.
        ->and(demoTask('ci')->status)->toBe(Task::STATUS_PLAN_READY)
        ->and(demoTask('checks_by_hand')->checks_state)->toBe(Task::CHECKS_FAILING)
        ->and(demoTask('checks_by_hand')->status)->toBe(Task::STATUS_PR_OPEN)
        ->and(demoTask('testing')->tester_id)->toBe(demoUser('priya')->id)
        ->and(demoTask('review_request')->plan_reviewer_id)->toBe(demoUser('chris')->id)
        ->and(demoTask('side_panel')->status)->toBe(Task::STATUS_PR_OPEN)
        // Every workflow template and the remaining states and failures.
        ->and(demoTask('investigation')->status)->toBe(Task::STATUS_PLAN_READY)
        ->and(demoTask('archived')->status)->toBe(Task::STATUS_INVESTIGATED)
        ->and(demoTask('archived')->archived_at)->not->toBeNull()
        ->and(demoTask('closed')->status)->toBe(Task::STATUS_PR_CLOSED)
        ->and(demoTask('build_failed')->status)->toBe(Task::STATUS_APPROVED)
        ->and(demoTask('dependencies')->status)->toBe(Task::STATUS_MERGED)
        ->and(demoTask('dependencies')->awaitsTestingAfterMerge())->toBeTrue()
        ->and(demoTask('uat_failed')->testRuns()->first()->status)->toBe(TaskTestRun::STATUS_FAILED)
        ->and(demoTask('retest')->testing_passed_at)->not->toBeNull()
        ->and(app(TaskTesting::class)->readiness(demoTask('retest')))->toBe('before_merge')
        ->and(app(MergeReadiness::class)->of(demoTask('side_panel')))->toBe(MergeReadiness::READY)
        ->and(app(MergeReadiness::class)->of(demoTask('conflict')))->toBe(MergeReadiness::CONFLICTS)
        ->and(app(MergeReadiness::class)->of(demoTask('changes')))->toBe(MergeReadiness::CHANGES)
        ->and(demoTask('done')->archived_at)->not->toBeNull();

    // Simulated replies report tokens, so usage and spend have something to show, and the page says they are simulated.
    expect((int) TaskMessage::query()->sum('input_tokens'))->toBeGreaterThan(100_000)
        ->and(TaskMessage::query()->where('stage', TaskMessage::STAGE_BUILD)->where('output_tokens', '>', 0)->exists())->toBeTrue();
    $this->actingAs(demoUser('chris'))->get(route('reports.spend', ['period' => '30d']))->assertOk()->assertSee('Simulated usage')->assertDontSee('data-spend-empty', false);

    $tasks = RepositoryAccess::unrestricted(fn () => Task::query()->count());
    $this->artisan('lifna:demo:seed', ['--if-enabled' => true])->assertSuccessful()->expectsOutputToContain('Nothing was missing');

    expect(RepositoryAccess::unrestricted(fn () => Task::query()->count()))->toBe($tasks);
});

it('upgrades a preview seeded by an older version: adds missing accounts, teams and scenarios, keeps what testers changed', function () {
    seedDemo();
    $store = app(DemoStore::class);

    // What an older preview looks like: no Blake or Jamie, two scenarios never built, no ledger, and things testers changed.
    $blakeTeam = Organisation::query()->where('name', 'Northfield Agency')->sole();
    $jamieTeam = Organisation::query()->where('name', 'Fernhill Digital')->sole();
    RepositoryAccess::unrestricted(function () {
        Task::query()->whereKey(demoTask('conflict')->id)->delete();
        Task::query()->whereKey(demoTask('changes')->id)->delete();
    });
    $blakeTeam->delete();
    $jamieTeam->delete();
    demoUser('blake')->delete();
    demoUser('jamie')->delete();
    $store->forget(DemoSeeder::LEDGER);
    $store->forget(DemoSeeder::DATASET_VERSION);
    $renamed = demoTask('questions');
    $renamed->update(['description' => 'Changed by a tester']);
    demoUser('sam')->forceFill(['name' => 'Sam (renamed while testing)'])->save();
    $tasks = RepositoryAccess::unrestricted(fn () => Task::query()->count());

    $this->artisan('lifna:demo:seed', ['--if-enabled' => true])->assertSuccessful()
        ->expectsOutputToContain('version 1 to '.DemoSeeder::VERSION)
        ->expectsOutputToContain('Added person: blake, jamie')
        ->expectsOutputToContain('Added scenario: conflict, changes');

    expect(RepositoryAccess::unrestricted(fn () => Task::query()->count()))->toBe($tasks + 2)
        ->and(demoUser('sam')->name)->toBe('Sam (renamed while testing)')
        ->and($renamed->fresh()->description)->toBe('Changed by a tester')
        ->and(Organisation::query()->where('name', 'Northfield Agency')->count())->toBe(1)
        ->and(User::query()->where('email', DemoWorld::email('blake'))->count())->toBe(1)
        ->and(collect($store->get('scenarios'))->pluck('key'))->toContain('conflict', 'changes')
        ->and($store->get(DemoSeeder::DATASET_VERSION))->toBe(DemoSeeder::VERSION);

    // The new accounts really sign in, with the configured password.
    $this->post('/login', ['email' => DemoWorld::email('blake'), 'password' => 'demo-password-for-tests'])->assertRedirect();
    $this->assertAuthenticatedAs(demoUser('blake'));

    // And running it again adds nothing.
    $this->artisan('lifna:demo:seed', ['--if-enabled' => true])->assertSuccessful()->expectsOutputToContain('Nothing was missing');
    expect(RepositoryAccess::unrestricted(fn () => Task::query()->count()))->toBe($tasks + 2);
});

it('lists only accounts and scenarios that exist in this database in the guide', function () {
    seedDemo();
    RepositoryAccess::unrestricted(fn () => Task::query()->whereKey(demoTask('closed')->id)->delete());
    demoUser('blake')->delete();

    $this->actingAs(demoUser('chris'))->get(route('demo.guide'))->assertOk()
        ->assertDontSee(DemoWorld::email('blake'))
        ->assertSee(DemoWorld::email('jamie'))
        ->assertDontSee('Closed without merging');
});

/** The demo's CORE Jira project, with the repository its tickets go to. */
function demoCore(): JiraProjectLink
{
    return RepositoryAccess::unrestricted(fn () => JiraProjectLink::query()->with('defaultRepository')->where('jira_project_key', 'CORE')->sole());
}

/** Saves CORE's page in Settings as Chris, with this repository or '' for the team's default. */
function saveDemoCore(string|int $repository, array $fields = []): void
{
    $core = demoCore();
    test()->actingAs(demoUser('chris'))->put(route('projects.jira', $core->project_id), ['links' => [$core->project_id => [
        ['key' => 'CORE', 'was' => 'CORE', 'purpose' => 'work', 'repository' => $repository, ...$fields],
    ]]])->assertSessionHasNoErrors();
}

it('sends CORE tickets to lifna-core on a new preview', function () {
    seedDemo();

    expect(demoCore()->defaultRepository->full_name)->toBe('Lifnaio/lifna-core');
    $this->actingAs(demoUser('chris'))->get(route('settings.jira.project', demoCore()))->assertOk()->assertSee('Lifnaio/lifna-core');
});

it('mends CORE on an older preview, whichever version it says it holds', function (int $version) {
    seedDemo();
    demoCore()->update(['default_repository_id' => null]);
    // Saving something else on its page is not a choice of repository, and stays.
    saveDemoCore('', ['filter_label' => 'from-a-tester']);
    $others = fn () => RepositoryAccess::unrestricted(fn () => JiraProjectLink::query()->where('jira_project_key', '!=', 'CORE')->orderBy('id')->get()->map->getAttributes()->all());
    $before = $others();
    app(DemoStore::class)->put(DemoSeeder::DATASET_VERSION, $version);

    $this->artisan('lifna:demo:seed', ['--if-enabled' => true])->assertSuccessful()
        ->expectsOutputToContain("version {$version} to ".DemoSeeder::VERSION)
        ->expectsOutputToContain('CORE to Lifnaio/lifna-core');

    expect(demoCore()->defaultRepository->full_name)->toBe('Lifnaio/lifna-core')
        ->and(demoCore()->filter_label)->toBe('from-a-tester')
        ->and($others())->toBe($before)
        ->and(app(DemoStore::class)->get(DemoSeeder::DATASET_VERSION))->toBe(DemoSeeder::VERSION);

    // Nothing left to do on the next deployment.
    $this->artisan('lifna:demo:seed', ['--if-enabled' => true])->assertSuccessful()->expectsOutputToContain('Nothing was missing.');
})->with([5, 6, 7]);

it('keeps the repository a tester chose for CORE, the team\'s default included, when a version 6 preview is upgraded', function (string $choice) {
    seedDemo();
    $pilot = RepositoryAccess::unrestricted(fn () => ProjectRepository::query()->where('project_id', demoCore()->project_id)->where('full_name', 'Lifnaio/lifna-pilot')->sole());
    $chosen = $choice === 'lifna-pilot' ? $pilot->id : null;
    saveDemoCore($chosen ?? '');
    app(DemoStore::class)->put(DemoSeeder::DATASET_VERSION, 6);

    $this->artisan('lifna:demo:seed', ['--if-enabled' => true])->assertSuccessful()->expectsOutputToContain('Left as it is.');

    expect(demoCore()->default_repository_id)->toBe($chosen);
})->with(['lifna-pilot', 'the team\'s default']);

it('leaves an account whose GitHub link a tester removed alone when a version 6 preview is upgraded', function () {
    seedDemo();
    demoUser('sam')->forceFill(['github_user_id' => null, 'github_username' => null])->save();
    app(DemoStore::class)->put(DemoSeeder::DATASET_VERSION, 6);

    $this->artisan('lifna:demo:seed', ['--if-enabled' => true])->assertSuccessful();

    expect(demoUser('sam')->hasLinkedGitHub())->toBeFalse();
});

it('never touches a real installation\'s Jira projects', function () {
    $link = JiraProjectLink::query()->create(['project_id' => Project::factory()->create()->id, 'jira_project_key' => 'CORE', 'purpose' => 'work']);

    $this->artisan('lifna:demo:seed', ['--if-enabled' => true])->assertSuccessful()->expectsOutputToContain('nothing to seed');

    expect($link->fresh()->default_repository_id)->toBeNull();
});

it('says which commit is running, so a preview can be matched with its pull request', function () {
    seedDemo();
    config(['app.commit' => str_repeat('abc1234', 5).'abcde']);
    $this->actingAs(demoUser('chris'))->get(route('demo.guide'))->assertOk()->assertSee('Running commit')->assertSee('abc1234');

    config(['app.commit' => null]);
    $this->get(route('demo.guide'))->assertOk()->assertSee('can\'t tell which commit', false);
});

it('refuses to seed without a configured password, and never prints one', function () {
    enableDemo(['pilot.demo.password' => '']);

    $this->artisan('lifna:demo:seed', ['--if-enabled' => true])->assertFailed()->expectsOutputToContain('PILOT_DEMO_PASSWORD');
    expect(User::query()->count())->toBe(0);
});

it('sets every demonstration account to a changed password only when asked, and refuses outside a demo', function () {
    seedDemo();
    config(['pilot.demo.password' => 'a-new-demo-secret-1']);

    $this->artisan('lifna:demo:passwords', ['--force' => true])->assertSuccessful()->doesntExpectOutputToContain('a-new-demo-secret-1');
    expect(Hash::check('a-new-demo-secret-1', demoUser('priya')->password))->toBeTrue();

    app()->detectEnvironment(fn () => 'production');
    $this->artisan('lifna:demo:passwords', ['--force' => true])->assertFailed();
});

it('swaps every integration for a simulation and refuses outbound requests', function () {
    enableDemo();

    expect(app(GitHubApp::class))->toBeInstanceOf(DemoGitHubApp::class)
        ->and(config('queue.default'))->toBe('sync')
        ->and(config('mail.default'))->toBe('demo')
        ->and(config('pilot.billing.enabled'))->toBeFalse()
        ->and(Features::enabled(Features::registration()))->toBeFalse();

    expect(fn () => Http::get('https://api.github.com'))->toThrow(SimulatedIntegrationRefused::class)
        // Claude, Jira, GitLab, hosting and the agent's own work are simulations too, so no SDK reaches out either.
        ->and(app(AnthropicChat::class))->toBeInstanceOf(DemoAnthropicChat::class)
        ->and(app(AnthropicKeyVerifier::class))->toBeInstanceOf(DemoAnthropicKeyVerifier::class)
        ->and(app(JiraClient::class))->toBeInstanceOf(DemoJiraClient::class)
        ->and(app(GitLabClient::class))->toBeInstanceOf(DemoGitLabClient::class)
        ->and(app(FigmaClient::class))->toBeInstanceOf(DemoFigmaClient::class)
        ->and(app(PlanImplementer::class))->toBeInstanceOf(DemoPlanImplementer::class)
        ->and(config('pilot.github_sign_in'))->toBeFalse();
});

it('has a Figma design that changed after its plan, and a new version follows it', function () {
    seedDemo();
    $task = demoTask('journey');
    $chris = demoUser('chris');
    $page = route('projects.tasks.show', [$task->project, $task]);

    $this->actingAs($chris)->get($page)->assertOk()->assertSee('Record result, desktop')->assertSee('Built from your components')->assertDontSee('after this plan was written');
    $this->post(route('projects.tasks.designs.check', [$task->project, $task]))->assertOk()->assertSee('New text: "Add a screenshot"');

    $this->post(route('projects.tasks.plans.design.update', [$task->project, $task, $task->plans()->reorder('version', 'desc')->first()]))->assertSessionHas('status');
    $latest = $task->plans()->reorder('version', 'desc')->first();
    expect($latest->version)->toBe(3)->and($latest->body)->toContain('Screenshots use the file picker');
    $this->get($page)->assertDontSee('Keep plan v');

    // Connecting is simulated too, start to finish.
    $this->delete(route('settings.figma.destroy'));
    $this->followingRedirects()->post(route('figma.connect'))->assertOk()->assertSee('Chris Archer');
});

it('still shows each version of a design after a deployment has wiped the disk', function () {
    Storage::fake('local');
    seedDemo();
    $task = demoTask('journey');
    $this->actingAs(demoUser('chris'))->post(route('projects.tasks.designs.check', [$task->project, $task]))->assertOk();
    $desktop = $task->designs()->with('snapshots')->get()->firstWhere('node_id', '!=', DemoWorld::FIGMA_PHONE);
    $phone = $task->designs()->with('snapshots')->get()->firstWhere('node_id', DemoWorld::FIGMA_PHONE);
    [$before, $after] = $desktop->snapshots->sortBy('id')->values()->all();
    Storage::disk('local')->deleteDirectory('designs');

    $picture = fn ($design, $snapshot) => $this->get(route('projects.tasks.designs.image', [$task->project, $task, $design, $snapshot]))->assertOk()->getContent();
    $bundled = fn (string $name) => file_get_contents(resource_path("demo/figma/{$name}.webp"));
    expect($picture($desktop, $before))->toBe($bundled('desktop'))
        ->and($picture($desktop, $after))->toBe($bundled('desktop-v2'))
        ->and($picture($phone, $phone->snapshots->sole()))->toBe($bundled('phone'));

    // A copy that is neither bundled version has no picture, rather than the wrong one.
    $before->update(['height' => 700]);
    $this->get(route('projects.tasks.designs.image', [$task->project, $task, $desktop, $before]))->assertNotFound();
});

it('labels every page as a demonstration, signed in or not', function () {
    seedDemo();

    $this->get('/login')->assertOk()->assertSee('data-demo-label', false)->assertSee('Demonstration environment')->assertSee('(demo)</title>', false);
    $this->actingAs(demoUser('chris'))->get('/dashboard')->assertOk()->assertSee('data-demo-label', false)->assertSee('Demo<span', false);
    $this->get('/tasks')->assertSee('data-demo-label', false);
});

it('asks search engines not to index any page', function () {
    enableDemo();

    $this->get('/login')->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
});

it('runs nothing on a timer, so a preview scaled to zero stays asleep', function () {
    enableDemo();
    require base_path('routes/console.php');

    $events = app(Schedule::class)->events();

    expect($events)->not->toBeEmpty()
        ->and(collect($events)->contains(fn ($event) => $event->filtersPass(app())))->toBeFalse();
});

it('answers 404 for the simulated services when demo mode is off', function () {
    $this->actingAs(User::factory()->create())->get('/demo')->assertNotFound();
    $this->get('/demo/jira')->assertNotFound();
});

it('merges a pull request on the simulated GitHub page and the task follows', function () {
    seedDemo();
    $task = demoTask('side_panel');

    $this->actingAs(demoUser('chris'))->get(pullRequestPath($task))->assertOk()->assertSee('Merge pull request');
    $this->post(pullRequestPath($task, 'merge'))->assertRedirect();

    expect($task->fresh()->status)->toBe(Task::STATUS_MERGED)
        ->and(app(DemoGitHubApp::class)->storedPullRequest($task->repository->full_name, $task->pull_request_number)['merged'])->toBeTrue();
});

it('keeps the simulated host\'s permissions: read access can review but not merge', function () {
    seedDemo();
    $task = demoTask('testing');

    $this->actingAs(demoUser('priya'))->post(pullRequestPath($task, 'merge'))->assertForbidden();
    $this->post(pullRequestPath($task, 'approve'))->assertRedirect();

    expect($task->fresh()->status)->toBe(Task::STATUS_PR_OPEN);
});

it('shows a pull request only to people who can see its task', function () {
    seedDemo();
    $task = demoTask('cloud_api');

    $this->actingAs(demoUser('taylor'))->get(pullRequestPath($task))->assertNotFound();
    $this->actingAs(demoUser('riley'))->get(pullRequestPath($task))->assertNotFound();
    $this->actingAs(demoUser('sam'))->get(pullRequestPath($task))->assertOk();
});

it('keeps the simulated Jira site to the team it belongs to', function () {
    seedDemo();

    $this->actingAs(demoUser('riley'))->get('/demo/jira')->assertNotFound();
    $this->actingAs(demoUser('chris'))->get('/demo/jira/browse/PIL-452')->assertOk()->assertSee('Show who is testing a task');

    $this->post('/demo/jira/browse/PIL-452', ['status' => 'In Progress', 'assignee' => 'sam'])->assertRedirect();
    $this->get('/demo/jira/browse/PIL-452')->assertSee('In Progress');

    // Scheduled commands don't run here, so a comment on the simulated ticket is checked at once.
    $task = Task::where('external_id', 'PIL-452')->where('status', Task::STATUS_PR_OPEN)->first() ?? Task::whereNotNull('external_id')->where('source', Task::SOURCE_JIRA)->where('status', Task::STATUS_PR_OPEN)->firstOrFail();
    $this->post("/demo/jira/browse/{$task->external_id}/comments", ['author' => 'jordan', 'comment' => 'Still broken on tablets.'])->assertSessionHasNoErrors()->assertRedirect();
    expect($task->fresh()->jira_comment_author)->toBe('Jordan Reyes');
});

it('shows each person only their own email in the outbox', function () {
    seedDemo();
    $store = app(DemoStore::class);
    $store->push(DemoOutboxTransport::KEY, ['id' => 'a1', 'to' => [DemoWorld::email('sam')], 'subject' => 'Reset your password for Sam', 'text' => 'secret link', 'sent_at' => now()->toIso8601String()]);

    $this->actingAs(demoUser('chris'))->get('/demo/outbox')->assertOk()->assertDontSee('Reset your password for Sam');
    $this->actingAs(demoUser('sam'))->get('/demo/outbox')->assertOk()->assertSee('Reset your password for Sam');
});

it('lists scenarios in the guide without linking tasks the person can\'t open', function () {
    seedDemo();
    $ledger = demoTask('ledger');

    $this->actingAs(demoUser('taylor'))->get('/demo')->assertOk()->assertSee('Not visible to you')
        ->assertDontSee(route('projects.tasks.show', [$ledger->project_id, $ledger->id]));
    $this->actingAs(demoUser('sam'))->get('/demo')->assertSee(route('projects.tasks.show', [$ledger->project_id, $ledger->id]));
});

it('keeps the two demo teams apart', function () {
    seedDemo();
    $westbrook = Organisation::query()->where('name', DemoWorld::OTHER_TEAM)->firstOrFail();
    $task = demoTask('westbrook');

    expect($task->project->organisation_id)->toBe($westbrook->id)
        ->and(app(RepositoryAccess::class)->canSeeTask(demoUser('sam'), $task))->toBeFalse()
        ->and(app(RepositoryAccess::class)->canSeeTask(demoUser('riley'), $task))->toBeTrue();
});

it('lets a new team set itself up from start to finish, with GitHub simulated', function (string $person) {
    seedDemo();
    $user = demoUser($person);
    $this->actingAs($user);

    $install = $this->post(route('github.connect'))->headers->get('Location');
    $page = $this->get($install)->assertOk()->assertSee('Install on northfield')->getContent();
    preg_match('/href="([^"]*github\/setup[^"]*)"/', $page, $setup);
    $authorize = $this->get(html_entity_decode($setup[1]))->headers->get('Location');
    $page = $this->get($authorize)->assertOk()->assertSee('Authorise')->getContent();
    preg_match('/href="([^"]*github\/callback\?code[^"]*)"/', $page, $callback);
    $this->get(html_entity_decode($callback[1]))->assertRedirect(route('repositories.index'))->assertSessionHas('status');

    $team = $user->organisations()->firstOrFail();
    $this->get(route('repositories.add'));
    $project = $team->projects()->firstOrFail();
    $this->post(route('projects.repositories.store', $project), ['source' => 'github:'.$team->githubInstallations()->firstOrFail()->id.':83000001'])->assertSessionHasNoErrors()->assertRedirect(route('dashboard'));
    $this->get(route('repositories.index'))->assertOk()->assertSee('storefront');

    $this->put(route('settings.ai.update'), ['api_key' => 'sk-ant-api03-looks-real'])->assertSessionHasErrors('api_key');
    $this->put(route('settings.ai.update'), ['api_key' => 'sk-ant-demo'])->assertSessionHasNoErrors()->assertRedirect(route('dashboard'));
    $this->post(route('onboarding.workflow'));

    expect($this->get(route('dashboard'))->assertOk()->getContent())->toMatch('/data-setup-step="current" data-setup-key="task"/');
})->with(['blake', 'alex']);

it('resumes Jamie at adding a repository, also on a preview seeded before', function () {
    seedDemo();
    demoUser('jamie')->forceFill(['github_user_id' => null, 'github_username' => null])->save();
    app(DemoStore::class)->put(DemoSeeder::DATASET_VERSION, 3);
    $this->artisan('lifna:demo:seed', ['--if-enabled' => true])->assertSuccessful();

    expect($this->actingAs(demoUser('jamie'))->get(route('dashboard'))->getContent())->toMatch('/data-setup-step="current" data-setup-key="repository"/');
});

it('keeps new addresses on the test domain, so the next deployment can still seed', function () {
    config(['pilot.demo.registration' => true]);
    seedDemo();
    $details = ['name' => 'Nia New', 'password' => 'a-long-demo-password', 'password_confirmation' => 'a-long-demo-password'];

    $this->actingAs(demoUser('morgan'))->post(route('member-invitations.store'), ['email' => 'real@example.com', 'role' => 'developer'])->assertSessionHasErrors('email');
    $this->put('/user/profile-information', ['name' => 'Morgan', 'email' => 'real@example.com', 'current_password' => 'demo-password-for-tests'])->assertSessionHasErrorsIn('updateProfileInformation', 'email');

    expect(fn () => app(CreateNewUser::class)->create([...$details, 'email' => 'real@example.com']))->toThrow(ValidationException::class);
    app(CreateNewUser::class)->create([...$details, 'email' => 'nia@demo.lifna.test']);
    $this->artisan('lifna:demo:seed', ['--if-enabled' => true])->assertSuccessful();
});

it('shows a reset email to the browser that asked for it, but never one for a shared test account', function () {
    seedDemo();
    app(CreateNewUser::class)->create(['name' => 'Nia New', 'email' => 'nia@demo.lifna.test', 'password' => 'a-long-demo-password', 'password_confirmation' => 'a-long-demo-password']);

    $this->post(route('password.email'), ['email' => 'chris@demo.lifna.test']);
    $this->get(route('demo.sent'))->assertOk()->assertSee('Nothing to show')->assertDontSee('reset-password/');

    $this->post(route('password.email'), ['email' => 'nia@demo.lifna.test']);
    $this->get(route('demo.sent'))->assertOk()->assertSee('reset-password/');

    $this->flushSession();
    $this->get(route('demo.sent'))->assertOk()->assertDontSee('reset-password/');
});

it('shows an invitation to the person who sent it, so the link can be opened, and nobody\'s other email', function () {
    seedDemo();
    $this->actingAs(demoUser('morgan'))->post(route('member-invitations.store'), ['email' => 'nia@demo.lifna.test', 'role' => 'developer'])->assertSessionHasNoErrors();

    $this->get(route('demo.outbox'))->assertOk()->assertSee('/invitations/')->assertSee('nia@demo.lifna.test');
    $this->actingAs(demoUser('sam'))->get(route('demo.outbox'))->assertDontSee('nia@demo.lifna.test');
});
