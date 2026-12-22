<?php

namespace App\Services\Demo\Simulated;

use App\Models\HostingConnection;
use App\Services\Demo\DemoStore;
use App\Services\Demo\DemoWorld;
use App\Services\Hosting\CredentialRejected;
use App\Services\Hosting\HostingDeployment;
use App\Services\Hosting\HostingEnvironment;
use App\Services\Hosting\HostingProvider;
use App\Services\Hosting\HostingSite;
use App\Services\Hosting\ProvidesDeployments;
use App\Services\Hosting\ProvidesPreviews;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Lifna Cloud hosting, simulated for demonstration environments (decision A56). A branch pushed to
 * the simulated Git host gets a preview environment that builds for a short while and then opens a
 * simulated preview page, so the Preview card, testing handover and deploy logs all have something
 * to show. Same key as the real provider, so repository links look exactly as they would.
 */
class DemoLifnaProvider implements HostingProvider, ProvidesDeployments, ProvidesPreviews
{
    public function __construct(private readonly DemoStore $store, private readonly DemoGitHubApp $github) {}

    public function key(): string
    {
        return 'lifna';
    }

    public function name(): string
    {
        return 'Lifna Cloud';
    }

    public function isValidSiteId(string $siteId): bool
    {
        return preg_match('/^[a-z0-9](?:[a-z0-9-]{0,62})$/', $siteId) === 1;
    }

    public function verify(#[\SensitiveParameter] string $credential): void
    {
        throw new CredentialRejected('Connecting real hosting is turned off in this demonstration environment.');
    }

    public function site(HostingConnection $connection, string $siteId): ?HostingSite
    {
        $repository = $this->repositoryFor($siteId);

        return $repository ? new HostingSite($siteId, DemoWorld::repositories()[$repository]['hosting']['name']) : null;
    }

    public function preview(HostingConnection $connection, string $siteId, ?string $branch, ?int $pullRequest): ?HostingEnvironment
    {
        $repository = $this->repositoryFor($siteId);

        if (! $repository || $branch === null) {
            return null;
        }

        $commits = $this->github->branchCommits($repository, $branch);
        $last = end($commits) ?: null;
        $built = $last === null || now()->timestamp - $last['at'] >= 2 * $this->github->checkSeconds();
        $slug = 'pr-'.($pullRequest ?? Str::slug($branch));

        return new HostingEnvironment(
            id: $slug,
            name: $slug,
            status: $built ? HostingEnvironment::STATUS_ACTIVE : HostingEnvironment::STATUS_BUILDING,
            url: DemoWorld::link('demo.preview', ['site' => $siteId, 'environment' => $slug]),
            passwordProtected: true,
            lastDeploySucceeded: $built ? true : null,
            lastDeployAt: $last ? CarbonImmutable::createFromTimestamp($last['at'] + 2 * $this->github->checkSeconds()) : CarbonImmutable::now()->subHour(),
            consoleUrl: DemoWorld::link('demo.external', ['kind' => 'lifna-environment', 'ref' => $siteId.'/'.$slug]),
        );
    }

    public function deployments(HostingConnection $connection, string $siteId, HostingEnvironment $environment, int $limit = 5): array
    {
        $at = $environment->lastDeployAt ?? CarbonImmutable::now();

        return array_slice([
            new HostingDeployment('d-'.substr(sha1($environment->id.'2'), 0, 8), 'Deploy of '.$environment->name, $environment->status === HostingEnvironment::STATUS_BUILDING ? HostingDeployment::STATE_RUNNING : HostingDeployment::STATE_SUCCEEDED,
                $at->subMinutes(2), $environment->status === HostingEnvironment::STATUS_BUILDING ? null : $at,
                "$ composer install --no-dev\n$ npm ci && npm run build\n$ php artisan migrate --force\nDeployed {$environment->name} (simulated)."),
            new HostingDeployment('d-'.substr(sha1($environment->id.'1'), 0, 8), 'First deploy of '.$environment->name, HostingDeployment::STATE_SUCCEEDED, $at->subHours(3), $at->subHours(3)->addMinutes(2), null),
        ], 0, $limit);
    }

    private function repositoryFor(string $siteId): ?string
    {
        foreach (DemoWorld::repositories() as $name => $repository) {
            if (($repository['hosting']['site'] ?? null) === $siteId) {
                return $name;
            }
        }

        return null;
    }
}
