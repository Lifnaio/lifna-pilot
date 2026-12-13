<?php

namespace App\Services\Hosting;

use App\Models\HostingConnection;

/** A provider that can list an environment's recent deploys, with their logs. */
interface ProvidesDeployments
{
    /**
     * Newest first.
     *
     * @return list<HostingDeployment>
     *
     * @throws HostingUnavailable
     */
    public function deployments(HostingConnection $connection, string $siteId, HostingEnvironment $environment, int $limit = 5): array;
}
