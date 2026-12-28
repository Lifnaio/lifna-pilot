<?php

namespace App\Jobs;

use App\Models\ProjectRepository;
use App\Models\User;
use App\Services\Security\SecurityUpdates;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;
use Throwable;

/** One repository of a scan somebody asked for across the team. */
class ScanVulnerabilitiesNow
{
    use Dispatchable;

    public function __construct(public readonly ProjectRepository $repository, public readonly User $actor) {}

    public function handle(SecurityUpdates $security): void
    {
        try {
            $security->scan($this->repository, $this->actor);
        } catch (Throwable $e) {
            // The repository keeps the reason and Radar shows it; the rest are still scanned.
            Log::info('Security scan failed', ['repository_id' => $this->repository->id, 'reason' => $e->getMessage()]);
        }
    }
}
