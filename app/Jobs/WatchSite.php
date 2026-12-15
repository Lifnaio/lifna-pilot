<?php

namespace App\Jobs;

use App\Models\ProjectRepository;
use App\Services\Hosting\SiteWatch\SiteWatcher;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;
use Throwable;

class WatchSite
{
    use Dispatchable;

    public function __construct(public readonly ProjectRepository $repository) {}

    public function handle(SiteWatcher $watcher): void
    {
        try {
            $watcher->check($this->repository);
        } catch (Throwable $e) {
            // One site's failure must not stop the rest of the scheduled run.
            Log::warning('Site watch failed', ['repository_id' => $this->repository->id, 'error' => $e->getMessage()]);
        }
    }
}
