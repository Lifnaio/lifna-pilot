<?php

namespace App\Services\Hosting;

use App\Models\Task;
use App\Models\User;
use App\Services\AuditLogger;

/**
 * A task preview environment's recent deploys and their logs, fetched when a person asks.
 * Logs are shown to that person only: nothing here is sent to an AI provider.
 */
class DeployActivity
{
    public function __construct(
        private readonly PreviewFinder $previews,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array{preview: array<string, mixed>, deployments: ?list<HostingDeployment>, unavailable: bool} */
    public function for(Task $task, User $viewer): array
    {
        $preview = $this->previews->for($task);
        $repository = $task->repository;
        $provider = $this->previews->provider($task);

        if ($preview['state'] !== PreviewFinder::FOUND || ! $provider instanceof ProvidesDeployments) {
            return ['preview' => $preview, 'deployments' => null, 'unavailable' => false];
        }

        $connection = $repository->project->organisation->hostingConnections()->where('provider', $repository->hosting_provider)->first();

        try {
            $deployments = $provider->deployments($connection, $repository->hosting_site_id, $preview['environment']);
        } catch (HostingUnavailable) {
            return ['preview' => $preview, 'deployments' => null, 'unavailable' => true];
        }

        // Deploy logs can hold whatever a build prints, so who read them is kept on the audit trail.
        $this->audit->record($repository->project->organisation, $viewer, 'hosting.deploy_logs_viewed', $task, [
            'provider' => $repository->hosting_provider,
            'environment' => $preview['environment']->name,
        ]);

        return ['preview' => $preview, 'deployments' => $deployments, 'unavailable' => false];
    }
}
