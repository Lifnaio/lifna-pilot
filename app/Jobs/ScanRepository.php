<?php

namespace App\Jobs;

use App\Models\ProjectRepository;
use App\Services\Repositories\RepositoryHealthScanner;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;
use Throwable;

class ScanRepository
{
    use Dispatchable;

    public function __construct(public readonly ProjectRepository $repository) {}

    public function handle(RepositoryHealthScanner $scanner): void
    {
        try {
            $scanner->scan($this->repository);
        } catch (Throwable $e) {
            Log::warning('Repository scan failed', ['repository_id' => $this->repository->id, 'error' => $e->getMessage()]);
        }
    }
}
