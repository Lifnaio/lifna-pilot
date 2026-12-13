<?php

namespace App\Services\Hosting;

use App\Models\HostingConnection;

/** A provider that builds an environment per branch or pull request that people can open and test. */
interface ProvidesPreviews
{
    /**
     * The environment built for a pull request, or else for the branch; null when there isn't one.
     * How environments are named is the platform's convention, so matching belongs to the provider.
     *
     * @throws HostingUnavailable
     */
    public function preview(HostingConnection $connection, string $siteId, ?string $branch, ?int $pullRequest): ?HostingEnvironment;
}
