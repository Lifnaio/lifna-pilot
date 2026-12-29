<?php

use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TicketSuggestion;
use App\Models\User;
use App\Models\Workflow;
use App\Services\Jira\JiraFollowThrough;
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

/** A task reaches a stage and a person accepts what Pilot suggests for its ticket. */
function acceptTicketUpdate(Task $task, string $stage): void
{
    $jira = app(JiraFollowThrough::class);
    $jira->reached($task, $stage);
    $task->ticketSuggestions()->where('stage', $stage)->where('status', TicketSuggestion::STATUS_PENDING)->get()
        ->each(fn (TicketSuggestion $suggestion) => $jira->accept($suggestion, $task->creator ?? User::factory()->create()));
}
