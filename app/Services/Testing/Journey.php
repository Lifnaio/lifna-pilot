<?php

namespace App\Services\Testing;

use App\Services\Monitoring\MonitoredSite;
use Carbon\CarbonImmutable;

/** One browser journey: what a person does on a site, written as steps and checks that become a Playwright test. */
final readonly class Journey
{
    public const DRAFT = 'draft';

    public const APPROVED = 'approved';

    public const ACTIONS = ['click' => 'Press', 'fill' => 'Type into', 'select' => 'Choose in', 'visit' => 'Go to', 'wait' => 'Wait for text'];

    public const CHECKS = ['text' => 'Page shows', 'no-text' => 'Page doesn\'t show', 'url' => 'Address contains', 'enabled' => 'Can be pressed'];

    public const BROWSERS = ['chromium' => 'Chromium', 'firefox' => 'Firefox', 'webkit' => 'WebKit (Safari)'];

    public const VIEWPORTS = ['desktop' => 'Computer, 1280 × 800', 'tablet' => 'Tablet, 820 × 1180', 'phone' => 'Phone, 390 × 844'];

    public const SCHEDULES = ['none' => 'Only when someone runs it', '1h' => 'Every hour', '6h' => 'Every 6 hours', '1d' => 'Every day', '7d' => 'Every week'];

    /** Names only. Which account each one signs in as is set up outside Pilot's pages and never shown. */
    public const ACCOUNTS = ['none' => 'No, it stays signed out', 'customer' => 'Yes, as the test customer', 'editor' => 'Yes, as the test editor'];

    /**
     * @param  list<array{action: string, target: string, value: string}>  $steps
     * @param  list<array{kind: string, value: string}>  $checks
     * @param  ?int  $taskId  the task that adds the approved test to the repository
     */
    public function __construct(
        public string $key,
        public string $name,
        public string $description,
        public MonitoredSite $site,
        public string $environment,
        public string $path,
        public string $account,
        public bool $changesData,
        public array $steps,
        public array $checks,
        public string $browser,
        public string $viewport,
        public string $schedule,
        public bool $onDeployment,
        public bool $onPullRequest,
        public int $timeout,
        public string $notify,
        public string $status,
        public ?string $approvedBy = null,
        public ?string $file = null,
        public ?int $taskId = null,
        public ?TestRun $lastRun = null,
        public ?CarbonImmutable $lastPassed = null,
    ) {}

    public function isApproved(): bool
    {
        return $this->status === self::APPROVED;
    }

    /** The journey as the form and the store hold it. */
    public function toForm(): array
    {
        return ['name' => $this->name, 'description' => $this->description, 'site' => $this->site->key, 'environment' => $this->environment, 'path' => $this->path, 'account' => $this->account,
            'changes_data' => $this->changesData, 'steps' => $this->steps, 'checks' => $this->checks, 'browser' => $this->browser, 'viewport' => $this->viewport, 'schedule' => $this->schedule,
            'on_deployment' => $this->onDeployment, 'on_pull_request' => $this->onPullRequest, 'timeout' => $this->timeout, 'notify' => $this->notify];
    }

    /** When it runs, in one line. */
    public function runsWhen(): string
    {
        $when = array_filter([
            $this->schedule === 'none' ? null : self::SCHEDULES[$this->schedule],
            $this->onDeployment ? 'After each deployment' : null,
            $this->onPullRequest ? 'On pull requests' : null,
        ]);

        return $when === [] ? self::SCHEDULES['none'] : implode(', ', array_map(fn (string $each, int $i) => $i ? lcfirst($each) : $each, $when = array_values($when), array_keys($when)));
    }
}
