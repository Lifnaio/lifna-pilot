<?php

namespace App\Services\Jira;

use App\Models\JiraAppInstallation;
use App\Models\JiraConnection;
use App\Models\Organisation;
use App\Models\User;
use App\Services\AuditLogger;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Throwable;

/**
 * The optional Pilot Forge app, which gives Pilot its own user in Jira. Forge calls Pilot (on install, upgrade and
 * hourly) with a signed invocation token and an app token; Pilot keeps the latest app token per Jira site. A team
 * opts in, and from then on the work Pilot does by itself in Jira runs as the app, never as a person.
 */
class JiraApp
{
    private const ISSUER = 'forge/invocation-token';

    private const JWKS_CACHE = 'jira-app:forge-jwks';

    /** Forge guarantees a delivered app token lasts at least two hours and at most four. */
    private const FALLBACK_TOKEN_LIFETIME = 7200;

    private const MAX_TOKEN_LIFETIME = 4 * 3600;

    public function __construct(
        private readonly JiraClient $jira,
        private readonly JiraConnectionService $connections,
        private readonly AuditLogger $audit,
    ) {}

    public function isConfigured(): bool
    {
        return filled(config('services.atlassian.forge_app_id'));
    }

    /**
     * Verifies a call from Forge and keeps the app token it carries.
     *
     * @throws InvalidArgumentException when the call isn't a valid invocation of this Pilot's app
     */
    public function receive(string $authorization, string $systemToken): JiraAppInstallation
    {
        if (! $this->isConfigured() || ! preg_match('/^Bearer\s+(\S+)$/i', $authorization, $match)) {
            throw new InvalidArgumentException('Missing invocation token.');
        }

        $claims = $this->verify($match[1]);
        $app = (array) ($claims->app ?? []);
        $context = (array) ($claims->context ?? []);
        $cloudId = (string) ($context['cloudId'] ?? '');
        $installationId = (string) ($app['installationId'] ?? '');

        if (! preg_match('/^[A-Za-z0-9-]{1,100}$/', $cloudId) || $installationId === '' || strlen($installationId) > 200) {
            throw new InvalidArgumentException('The invocation does not name a Jira site.');
        }

        if ($systemToken === '' || strlen($systemToken) > 8000) {
            throw new InvalidArgumentException('The invocation carries no app token.');
        }

        $expires = $this->tokenExpiry($systemToken);

        if (! $expires->isAfter(now()->addMinute())) {
            throw new InvalidArgumentException('The app token has expired.');
        }

        return JiraAppInstallation::updateOrCreate(['cloud_id' => $cloudId], [
            'installation_id' => $installationId,
            'system_token' => $systemToken,
            'token_expires_at' => $expires,
        ]);
    }

    public function installationFor(Organisation $organisation): ?JiraAppInstallation
    {
        return $organisation->hasJiraSite() ? JiraAppInstallation::where('cloud_id', $organisation->jira_cloud_id)->first() : null;
    }

    /**
     * Who Pilot acts as for work nobody is signed in for (pickup, status moves, comments, attachments): the Pilot app
     * once the team turned it on, otherwise the person given. Null when that one can't act right now.
     */
    public function actor(Organisation $organisation, ?User $person): JiraConnection|JiraAppInstallation|null
    {
        if ($organisation->usesJiraApp()) {
            $installation = $this->installationFor($organisation);

            return $installation?->isWorking() ? $installation : null;
        }

        return $person ? $this->connections->connectionFor($organisation, $person) : null;
    }

    /** What to tell people when the Pilot app can't act for this team. */
    public function unavailableReason(Organisation $organisation): string
    {
        return "The Pilot app hasn't checked in from {$organisation->jira_site_name} in the last few hours, so it may have been removed from Jira. An owner or admin can check it on Pilot's Jira page.";
    }

    /**
     * Turns the Pilot app on for a team. The app user acts across the whole Jira site, so only someone who is a Jira
     * admin there, and so could have installed the app themselves, may hand it to a Pilot team.
     *
     * @throws InvalidArgumentException
     */
    public function enable(Organisation $organisation, User $actor): void
    {
        $installation = $this->installationFor($organisation);

        if (! $installation?->isWorking()) {
            throw new InvalidArgumentException("Install the Pilot app on {$organisation->jira_site_name} first. It can take a minute to show up here after installing.");
        }

        $connection = $this->connections->connectionFor($organisation, $actor)
            ?? throw new InvalidArgumentException('Link your Atlassian account first, so Pilot can check you are a Jira admin.');

        try {
            $admin = $this->jira->isAdmin($connection, $organisation->jira_cloud_id);
        } catch (JiraNeedsReconnect) {
            $this->connections->unlink($organisation, $actor);

            throw new InvalidArgumentException('Link your Atlassian account again, then try once more.');
        } catch (RequestException|ConnectionException) {
            throw new InvalidArgumentException('Atlassian could not be reached. Please try again.');
        }

        if (! $admin) {
            throw new InvalidArgumentException("Only a Jira admin on {$organisation->jira_site_name} can turn this on, because the Pilot app can act anywhere Jira lets it.");
        }

        $organisation->update(['jira_app_enabled_by' => $actor->id, 'jira_app_enabled_at' => now()]);
        $this->audit->record($organisation, $actor, 'jira.app_enabled', $organisation, ['site' => $organisation->jira_site_name]);
    }

    public function disable(Organisation $organisation, User $actor): void
    {
        if ($organisation->jira_app_enabled_at === null) {
            return;
        }

        $organisation->update(['jira_app_enabled_by' => null, 'jira_app_enabled_at' => null]);
        $this->audit->record($organisation, $actor, 'jira.app_disabled', $organisation, ['site' => $organisation->jira_site_name]);
    }

    private function verify(string $jwt): object
    {
        try {
            $claims = $this->decode($jwt, false);
        } catch (Throwable) {
            // Forge rotates its signing keys, so an unknown key gets one fresh look at the published set.
            try {
                $claims = $this->decode($jwt, true);
            } catch (Throwable) {
                throw new InvalidArgumentException('The invocation token is not valid.');
            }
        }

        $expected = 'ari:cloud:ecosystem::app/'.config('services.atlassian.forge_app_id');
        $audience = (array) ($claims->aud ?? []);

        if (($claims->iss ?? null) !== self::ISSUER || ! in_array($expected, $audience, true)) {
            throw new InvalidArgumentException('The invocation token is for another app.');
        }

        // Isolated Cloud signs with keys published elsewhere; Pilot only trusts the commercial cloud's.
        if (filled($claims->icLabel ?? null)) {
            throw new InvalidArgumentException('Isolated Cloud is not supported.');
        }

        return $claims;
    }

    private function decode(string $jwt, bool $fresh): object
    {
        if ($fresh) {
            Cache::forget(self::JWKS_CACHE);
        }

        $jwks = Cache::remember(self::JWKS_CACHE, 3600, fn () => Http::acceptJson()->timeout(5)
            ->get(config('services.atlassian.forge_jwks_url'))->throw()->json());

        return JWT::decode($jwt, JWK::parseKeySet($jwks, 'RS256'));
    }

    /** The app token's own expiry when it carries one, kept within what Forge promises. */
    private function tokenExpiry(string $token): Carbon
    {
        $parts = explode('.', $token);
        $payload = count($parts) === 3 ? json_decode((string) JWT::urlsafeB64Decode($parts[1]), true) : null;
        $exp = is_array($payload) && is_int($payload['exp'] ?? null) ? $payload['exp'] : now()->getTimestamp() + self::FALLBACK_TOKEN_LIFETIME;

        return now()->setTimestamp(min($exp, now()->getTimestamp() + self::MAX_TOKEN_LIFETIME));
    }
}
