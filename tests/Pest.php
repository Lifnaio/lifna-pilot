<?php

use App\Models\ProjectRepository;
use App\Models\User;
use App\Models\Workflow;
use App\Services\Workflows\WorkflowService;
use App\Services\Workflows\WorkflowSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
