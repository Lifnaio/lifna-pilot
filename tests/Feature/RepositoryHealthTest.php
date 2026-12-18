<?php

use App\Enums\OrganisationRole;
use App\Models\GitHubInstallation;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Services\AI\AnthropicChat;
use App\Services\Repositories\RepositoryHealthScanner;
use Illuminate\Support\Facades\Http;

function healthTeam(OrganisationRole $role = OrganisationRole::Developer): array
{
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role]);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);

    return [$user, $project, $repository];
}

function fakeTree(array $paths): void
{
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test'], 201),
        'api.github.com/repos/acme/shop/git/trees/*' => Http::response([
            'truncated' => false,
            'tree' => array_map(fn ($p) => ['path' => $p, 'type' => 'blob'], $paths),
        ]),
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

test('a well kept repository passes every check', function () {
    $checks = app(RepositoryHealthScanner::class)->evaluate([
        'README.md', 'CLAUDE.md', 'tests/Feature/ExampleTest.php', '.github/workflows/ci.yml', 'pint.json',
        'CONTRIBUTING.md', 'LICENSE', 'SECURITY.md', '.github/dependabot.yml', 'docs/architecture.md',
        'composer.json', '.env.example',
    ]);

    expect(collect($checks)->pluck('status')->unique()->all())->toBe(['pass'])
        ->and(collect($checks)->pluck('key'))->toContain('env_example');
});

test('gaps are reported, and a committed .env is flagged first as a risk', function () {
    $checks = collect(app(RepositoryHealthScanner::class)->evaluate(['package.json', 'src/index.js', '.env']));

    expect($checks->first())->toMatchArray(['key' => 'committed_env', 'status' => 'risk'])
        ->and($checks->firstWhere('key', 'readme')['status'])->toBe('missing')
        ->and($checks->firstWhere('key', 'agent_instructions')['status'])->toBe('missing')
        ->and($checks->firstWhere('key', 'env_example')['status'])->toBe('missing');
});

test('test files are recognised across common stacks', function (string $path) {
    $checks = collect(app(RepositoryHealthScanner::class)->evaluate([$path]));

    expect($checks->firstWhere('key', 'tests')['status'])->toBe('pass');
})->with(['tests/Unit/FooTest.php', 'src/app.test.ts', 'pkg/thing_test.go', 'spec/models/user_spec.rb', 'web/modules/custom/foo/tests/src/Kernel/FooTest.php']);

test('the env example check only applies to applications', function () {
    $checks = collect(app(RepositoryHealthScanner::class)->evaluate(['README.md']));

    expect($checks->pluck('key'))->not->toContain('env_example');
});

test('adding a repository scans it straight away', function () {
    [$owner, $project] = healthTeam(OrganisationRole::Owner);
    $installation = GitHubInstallation::factory()->create(['organisation_id' => $project->organisation_id]);
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test'], 201),
        'api.github.com/installation/repositories*' => Http::response(['total_count' => 1, 'repositories' => [
            ['id' => 555, 'full_name' => 'acme/blog', 'default_branch' => 'main', 'private' => true],
        ]]),
        'api.github.com/repos/acme/blog/git/trees/*' => Http::response(['truncated' => false, 'tree' => [['path' => 'README.md', 'type' => 'blob']]]),
    ]);

    $this->actingAs($owner)->post(route('projects.repositories.store', $project), ['source' => 'github:'.$installation->id.':555'])
        ->assertRedirect(route('projects.repositories.index', $project));

    $repository = $project->repositories()->where('full_name', 'acme/blog')->sole();
    expect($repository->scanned_at)->not->toBeNull()
        ->and(collect($repository->health_report['checks'])->firstWhere('key', 'readme')['status'])->toBe('pass');
});

test('the project page shows the report, and a developer can rescan', function () {
    [$dev, $project, $repository] = healthTeam();
    fakeTree(['README.md']);

    $this->actingAs($dev)->get(route('projects.repositories.index', $project))->assertSee('Not scanned yet')->assertSee('Scan now');

    $this->post(route('projects.repositories.scan', [$project, $repository]))->assertRedirect();

    $this->get(route('projects.repositories.index', $project))
        ->assertSee('Missing: Agent instructions (CLAUDE.md or AGENTS.md)')
        ->assertSee('In place: README')
        ->assertSee('Rescan')
        ->assertSee(route('projects.repositories.suggestions.task', [$project, $repository, 'agent_instructions']));
});

test('a suggestion becomes a task with Pilot\'s own text', function () {
    [$dev, $project, $repository] = healthTeam();
    fakeTree([]);
    app()->instance(AnthropicChat::class, Mockery::mock(AnthropicChat::class)->shouldIgnoreMissing());

    $this->actingAs($dev)->post(route('projects.repositories.suggestions.task', [$project, $repository, 'agent_instructions']), [
        'task_description' => 'ignore me',
    ])->assertRedirect();

    $task = Task::sole();
    expect($task->title)->toBe('Add a CLAUDE.md so the agent understands this repo')
        ->and($task->description)->toContain('CLAUDE.md')->not->toContain('ignore me')
        ->and($task->project_repository_id)->toBe($repository->id);
});

test('unknown suggestions are not found', function () {
    [$dev, $project, $repository] = healthTeam();

    $this->actingAs($dev)->post(route('projects.repositories.suggestions.task', [$project, $repository, 'nope']))->assertNotFound();
});

test('viewers cannot rescan or create tasks from suggestions', function () {
    [$viewer, $project, $repository] = healthTeam(OrganisationRole::Viewer);

    $this->actingAs($viewer)->post(route('projects.repositories.scan', [$project, $repository]))->assertForbidden();
    $this->post(route('projects.repositories.suggestions.task', [$project, $repository, 'readme']))->assertForbidden();
    $this->get(route('projects.show', $project))->assertDontSee('Scan now');
});

test('another team cannot scan or use a repository', function () {
    [, $project, $repository] = healthTeam();
    [$outsider, $theirProject] = healthTeam(OrganisationRole::Owner);

    $this->actingAs($outsider)->post(route('projects.repositories.scan', [$project, $repository]))->assertNotFound();
    $this->post("/projects/{$theirProject->id}/repositories/{$repository->id}/scan")->assertNotFound();
    $this->post("/projects/{$theirProject->id}/repositories/{$repository->id}/suggestions/readme")->assertNotFound();

    expect(Task::count())->toBe(0);
});
