<?php

namespace App\Services\Hosting;

use App\Models\HostingConnection;
use Carbon\CarbonImmutable;

/** A provider that can report a live site's resource use, traffic and log volume, for site watching. */
interface ProvidesSiteSignals
{
    /**
     * Numbers for the site's production environment: the hour before $now, and the 24 hours before that
     * as the site's normal. Null when the site has no production environment this connection can see.
     *
     * @throws HostingUnavailable
     */
    public function siteSignals(HostingConnection $connection, string $siteId, CarbonImmutable $now): ?SiteSignals;
}
