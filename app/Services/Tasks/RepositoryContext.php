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
    private const MAX_PATHS = 1500;

    // Third-party and generated code the team doesn't edit. Listing it would cost tokens on every reply
    // (Drupal core alone is thousands of files) without helping the agent plan.
    private const SKIP = '#(^|/)(vendor|node_modules|bower_components|\.git|dist|build|\.next|\.nuxt|coverage|libraries)/'
        .'|^(web/|docroot/|html/)?core/'
        .'|(^|/)(modules|themes|profiles|drush)/contrib/'
        .'|(^|/)sites/[^/]+/files/'
        .'|\.min\.(js|css)$|\.map$#i';

    private const MAX_README_CHARS = 12000;

    public function __construct(private readonly GitHubApp $github) {}

    public function for(ProjectRepository $repository): ?string
    {
        return Cache::remember("pilot:repo-context:v3:{$repository->id}", now()->addMinutes(30), function () use ($repository) {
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

        $own = array_values(array_filter($tree['paths'], fn (string $path) => ! preg_match(self::SKIP, $path)));
        $skipped = count($tree['paths']) - count($own);
        $paths = array_slice($own, 0, self::MAX_PATHS);
        $omitted = count($own) - count($paths);

        $lines = [
            "Repository: {$repository->full_name} (branch {$repository->default_branch})",
            '',
            'Files:',
            ...$paths,
        ];

        if ($skipped > 0) {
            $lines[] = "({$skipped} third-party or generated files not listed, such as vendor/, node_modules/, Drupal core and contrib)";
        }

        // Said plainly, so the agent knows a file missing from the list may still exist.
        if ($omitted > 0) {
            $lines[] = '(This list is incomplete: '.number_format($omitted).' more files in the repository are not shown here.)';
        }

        if ($tree['truncated']) {
            $lines[] = '(GitHub returned only part of the file tree because the repository is very large, so more files exist than are listed.)';
        }

        if ($readme !== null) {
            $lines = [...$lines, '', 'README:', mb_substr($readme, 0, self::MAX_README_CHARS)];
        }

        return implode("\n", $lines);
    }
}
