<?php

use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Models\Workflow;
use App\Providers\DemoServiceProvider;
use App\Services\Demo\DemoStore;
use App\Services\Demo\DemoWorld;
use App\Services\Repositories\RepositoryAccess;
use App\Services\Workflows\WorkflowService;
use App\Services\Workflows\WorkflowSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/** Changes the workflow a repository follows, for tests of what Pilot does under different rules. */
function changeWorkflow(ProjectRepository $repository, User $actor, array $changes): Workflow
{
    $service = app(WorkflowService::class);
    $workflow = $service->workflowFor($repository);
    $current = $service->currentVersionFor($repository)->settings()->toArray();

    $service->update($workflow, $actor, $workflow->name, WorkflowSettings::fromArray(array_replace_recursive($current, $changes)));

    return $workflow->fresh();
}

/** A Drupal site's composer.json, with config and scripts Pilot must never pass to Composer. */
const DRUPAL_MANIFEST = <<<'JSON'
    {
        "name": "acme/shop",
        "repositories": [{"type": "composer", "url": "https://packages.drupal.org/8"}],
        "require": {"drupal/core-recommended": "11.4.15", "guzzlehttp/guzzle": "^7.9", "php": ">=8.3"},
        "config": {"cache-dir": "/var/www", "secure-http": false, "platform": {"php": "8.3.0"}},
        "scripts": {"post-update-cmd": "rm -rf /"}
    }
    JSON;

/** Fakes Composer, writing $lock as its result, and returns what it was asked to run. */
function fakeComposer(string $lock = "{\"content-hash\": \"new\"}\n", int $exitCode = 0): ArrayObject
{
    $runs = new ArrayObject;
    Process::fake(function (PendingProcess $process) use ($runs, $lock, $exitCode) {
        $runs[] = ['command' => $process->command, 'env' => $process->environment, 'manifest' => file_get_contents($process->path.'/composer.json'), 'lock' => file_get_contents($process->path.'/composer.lock')];

        if ($exitCode === 0) {
            file_put_contents($process->path.'/composer.lock', $lock);
        }

        return Process::result(errorOutput: $exitCode ? 'Your requirements could not be resolved to an installable set of packages.' : '', exitCode: $exitCode);
    });

    return $runs;
}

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
