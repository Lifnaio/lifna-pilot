<?php

namespace App\Services\Hosting;

use App\Models\HostingConnection;

/**
 * A hosting platform Pilot reads from with a team's own credential. Read-only: no implementation
 * may deploy, change or delete anything. What a provider can report beyond this is declared by the
 * capability interfaces it also implements, such as ProvidesPreviews, so a provider only builds what
 * its platform offers. Register implementations in config('pilot.hosting.providers').
 */
interface HostingProvider
{
    /** Stored on connections and repositories; never change it once released. */
    public function key(): string;

    public function name(): string;

    /**
     * @throws CredentialRejected when the platform refuses the credential
     * @throws HostingUnavailable when the platform can't be reached
     */
    public function verify(#[\SensitiveParameter] string $credential): void;

    /**
     * The site, project or application, when this connection can see it; null when it can't.
     *
     * @throws HostingUnavailable
     */
    public function site(HostingConnection $connection, string $siteId): ?HostingSite;

    /** Checks a site id's shape before any call, so a typed value never reaches a URL unchecked. */
    public function isValidSiteId(string $siteId): bool;
}
