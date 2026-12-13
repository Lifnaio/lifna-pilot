<?php

namespace App\Services\Tasks;

use App\Models\ProjectRepository;
use App\Services\GitHub\GitHubApp;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A read-only snapshot of a repository (file list and README) for the agent to plan against.
 * It is cached so the prompt stays byte-identical between replies, which is what lets
 * Anthropic's prompt cache serve it at a fraction of the normal price.
 */
class RepositoryContext
{
    private const MAX_PATHS = 2000;

    private const MAX_README_CHARS = 12000;

    public function __construct(private readonly GitHubApp $github) {}

    public function for(ProjectRepository $repository): ?string
    {
        return Cache::remember("pilot:repo-context:{$repository->id}", now()->addMinutes(30), function () use ($repository) {
            try {
                return $this->build($repository);
            } catch (Throwable $e) {
                Log::warning('Could not load repository context', ['repository_id' => $repository->id, 'error' => $e->getMessage()]);

                return null;
            }
        });
    }

    private function build(ProjectRepository $repository): string
    {
        $installationId = (int) $repository->installation->installation_id;
        $tree = $this->github->repositoryTree($installationId, $repository->full_name, $repository->default_branch);
        $readme = $this->github->readme($installationId, $repository->full_name);

        $paths = array_slice($tree['paths'], 0, self::MAX_PATHS);
        $omitted = count($tree['paths']) - count($paths);

        $lines = [
            "Repository: {$repository->full_name} (branch {$repository->default_branch})",
            '',
            'Files:',
            ...$paths,
        ];

        if ($omitted > 0 || $tree['truncated']) {
            $lines[] = '(file list shortened)';
        }

        if ($readme !== null) {
            $lines = [...$lines, '', 'README:', mb_substr($readme, 0, self::MAX_README_CHARS)];
        }

        return implode("\n", $lines);
    }
}
