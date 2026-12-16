<?php

namespace App\Services\Hosting\SiteWatch;

use App\Models\SiteFinding;
use App\Models\Task;
use App\Services\Tasks\TaskLiveSite;

/**
 * Lets the agent read what site watching has seen on the task's live site while it replies. Only Pilot's
 * own stored numbers and wording go to the model: no log text and no fresh call to the hosting provider.
 */
class SiteHealth
{
    public const TOOL = 'read_site_health';

    private const DAYS = 7;

    private const MAX_FINDINGS = 10;

    private Task $task;

    private bool $read = false;

    public function __construct(private readonly TaskLiveSite $liveSite) {}

    /** Starts a fresh reply, or returns null when the repository isn't watched or the task's live site switch is off. */
    public function start(Task $task): ?static
    {
        if (! $task->repository?->watch_site || ! $this->liveSite->isOn($task)) {
            return null;
        }

        $this->task = $task;
        $this->read = false;

        return $this;
    }

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => self::TOOL,
            'description' => 'Read what Pilot\'s site watching has seen on the live site this repository runs over the last '.self::DAYS.' days: problems found from CPU, memory, disk, request, server error, response time and log count numbers, with the numbers behind each. Takes no input.',
            'inputSchema' => ['type' => 'object', 'properties' => new \stdClass],
        ];
    }

    /** @return array{content: string, error: bool} */
    public function run(): array
    {
        $this->read = true;
        $repository = $this->task->repository;
        $findings = $repository->siteFindings()
            ->where('last_seen_at', '>=', now()->subDays(self::DAYS))
            ->orderByRaw('status = ? desc', [SiteFinding::STATUS_OPEN])
            ->latest('last_seen_at')
            ->limit(self::MAX_FINDINGS)
            ->get();

        $checked = $repository->watch_checked_at
            ? 'Last checked '.$repository->watch_checked_at->utc()->format('Y-m-d H:i').' UTC.'
            : 'Not checked yet.';
        $lines = ["Site watching on {$repository->hosting_site_name}. {$checked}".($repository->watch_error ? " The last check failed: {$repository->watch_error}" : '')];

        if ($findings->isEmpty()) {
            $lines[] = 'No problems found in the last '.self::DAYS.' days.';
        }

        foreach ($findings as $finding) {
            $lines[] = sprintf('- [%s] %s (%s environment, first seen %s UTC, last seen %s UTC): %s Numbers: %s',
                $finding->status, $finding->title, $finding->environment,
                $finding->opened_at->utc()->format('Y-m-d H:i'), $finding->last_seen_at->utc()->format('Y-m-d H:i'),
                $finding->summary, json_encode($finding->evidence, JSON_UNESCAPED_SLASHES));
        }

        return ['content' => implode("\n", $lines), 'error' => false];
    }

    /** Short summary of what this reply read, for the team to see. */
    public function summary(): ?string
    {
        return $this->read ? 'checked site watching' : null;
    }
}
