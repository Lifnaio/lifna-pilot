<?php

namespace App\Providers;

use App\Http\Middleware\DemoEnvironmentHeaders;
use App\Http\Middleware\RefreshDemoRepositoryAccess;
use App\Services\AI\AnthropicChat;
use App\Services\AI\AnthropicKeyVerifier;
use App\Services\Demo\DemoMode;
use App\Services\Demo\DemoStore;
use App\Services\Demo\Simulated\DemoAgentReplier;
use App\Services\Demo\Simulated\DemoAnthropicChat;
use App\Services\Demo\Simulated\DemoAnthropicKeyVerifier;
use App\Services\Demo\Simulated\DemoFigmaClient;
use App\Services\Demo\Simulated\DemoGitHubApp;
use App\Services\Demo\Simulated\DemoGitLabClient;
use App\Services\Demo\Simulated\DemoJiraClient;
use App\Services\Demo\Simulated\DemoLifnaProvider;
use App\Services\Demo\Simulated\DemoMonitoring;
use App\Services\Demo\Simulated\DemoOutboxTransport;
use App\Services\Demo\Simulated\DemoOvernightPlanner;
use App\Services\Demo\Simulated\DemoPilotRepository;
use App\Services\Demo\Simulated\DemoPlanImplementer;
use App\Services\Demo\Simulated\DemoTesting;
use App\Services\Demo\Simulated\SimulatedIntegrationRefused;
use App\Services\Feedback\PilotRepository;
use App\Services\Figma\FigmaClient;
use App\Services\GitHub\GitHubApp;
use App\Services\GitLab\GitLabClient;
use App\Services\Hosting\Lifna\LifnaProvider;
use App\Services\Jira\JiraClient;
use App\Services\Monitoring\Monitoring;
use App\Services\Tasks\AgentReplier;
use App\Services\Tasks\OvernightPlanner;
use App\Services\Tasks\PlanImplementer;
use App\Services\Testing\Testing;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Features;
use Psr\Http\Message\RequestInterface;

/**
 * Turns a preview environment into a self-contained demonstration (decision A56, docs/demo-environments.md).
 *
 * With PILOT_DEMO=true, and only where DemoMode allows it (never APP_ENV=production, never a
 * forbidden host), every integration is replaced by a simulation, outbound HTTP is refused, mail
 * goes to an in-app outbox, queued work runs in the request that caused it, registration is off,
 * and every response asks search engines not to index it. Without it this provider does nothing.
 * The two artisan commands (lifna:demo:seed and lifna:demo:reset) refuse to run anywhere unsafe.
 */
class DemoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (! DemoMode::active()) {
            return;
        }

        $this->app->singleton(DemoStore::class);
        $this->app->singleton(DemoGitHubApp::class);
        $this->app->singleton(DemoJiraClient::class);
        $this->app->singleton(DemoGitLabClient::class);

        $this->app->singleton(GitHubApp::class, fn ($app) => $app->make(DemoGitHubApp::class));
        $this->app->singleton(JiraClient::class, fn ($app) => $app->make(DemoJiraClient::class));
        $this->app->singleton(GitLabClient::class, fn ($app) => $app->make(DemoGitLabClient::class));
        $this->app->singleton(FigmaClient::class, DemoFigmaClient::class);
        $this->app->bind(PilotRepository::class, DemoPilotRepository::class);
        $this->app->bind(AnthropicChat::class, DemoAnthropicChat::class);
        $this->app->bind(AnthropicKeyVerifier::class, DemoAnthropicKeyVerifier::class);
        $this->app->bind(AgentReplier::class, DemoAgentReplier::class);
        $this->app->bind(PlanImplementer::class, DemoPlanImplementer::class);
        $this->app->bind(OvernightPlanner::class, DemoOvernightPlanner::class);
        $this->app->bind(LifnaProvider::class, DemoLifnaProvider::class);
        $this->app->bind(Monitoring::class, DemoMonitoring::class);
        $this->app->bind(Testing::class, DemoTesting::class);

        $features = array_values(array_filter((array) config('fortify.features'), fn ($feature) => $feature !== Features::registration()));

        config([
            // Nothing is queued for a worker that may be asleep: work runs in the request that asked for it.
            'queue.default' => 'sync',
            'mail.default' => 'demo',
            'mail.mailers.demo' => ['transport' => 'demo'],
            'fortify.features' => config('pilot.demo.registration') ? [...$features, Features::registration()] : $features,
            // Each of these reaches a third party, so they are off whatever the environment says.
            'pilot.billing.enabled' => false,
            'pilot.github_sign_in' => false,
            'pilot.composer.enabled' => false,
            'pilot.package_sources.enabled' => false,
            'pilot.ai.helper_model' => '',
            // With sign-up open, confirming an address is part of the journey; its email lands in the simulated outbox.
            'pilot.email_verification' => (bool) config('pilot.demo.registration'),
            'pilot.hosting.providers' => [DemoLifnaProvider::class],
            'pilot.gitlab.hosts' => ['gitlab.com'],
            'pilot.monitoring.enabled' => true,
            'pilot.feedback.repository' => 'Lifnaio/lifna-pilot',
            'app.version' => 'v0.2.0',
            'services.github.app_slug' => 'lifna-pilot-demo',
        ]);
    }

    public function boot(): void
    {
        if (DemoMode::requestedButRefused()) {
            Log::warning('PILOT_DEMO is set but demo mode is refused here (APP_ENV is production or APP_URL is a forbidden host), so it stays off.');
        }

        if (! DemoMode::active()) {
            return;
        }

        Mail::extend('demo', fn () => new DemoOutboxTransport($this->app->make(DemoStore::class)));

        // A last line of defence: anything that still tries to reach the network through Laravel's HTTP client fails here.
        Http::globalRequestMiddleware(function (RequestInterface $request) {
            throw new SimulatedIntegrationRefused('A demonstration environment makes no outbound requests ('.$request->getUri()->getHost().').');
        });

        $this->app->make(Kernel::class)->pushMiddleware(DemoEnvironmentHeaders::class);
        $this->app->make(Router::class)->pushMiddlewareToGroup('web', RefreshDemoRepositoryAccess::class);

    }
}
