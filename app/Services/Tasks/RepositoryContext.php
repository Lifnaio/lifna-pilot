<?php

namespace App\Services\Tasks;

use App\Models\ProjectRepository;
use App\Services\GitHub\GitHubApp;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A read-only snapshot of a repository (file list or folder overview, and README) for the agent
 * to plan against. It is cached so the prompt stays byte-identical between replies, which is what
 * lets Anthropic's prompt cache serve it at a fraction of the normal price.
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

    // Lines in the folder overview. Enough to show a repository's shape without listing every file.
    private const MAX_OVERVIEW_LINES = 150;

    private const MAX_OVERVIEW_DEPTH = 3;

    public function __construct(private readonly GitHubApp $github) {}

    /**
     * The full file list (up to 1,500 paths) for callers that can't look files up, such as an
     * overnight batch request.
     */
    public function for(ProjectRepository $repository): ?string
    {
        return $this->cached($repository, 'full', fn () => $this->build($repository));
    }

    /**
     * A short folder overview for an agent that has the repository tools. The full file list was
     * most of every prompt (about 30,000 tokens for a large repository), and an agent that can run
     * find_files and list_directory doesn't need it.
     */
    public function overview(ProjectRepository $repository): ?string
    {
        return $this->cached($repository, 'overview', fn () => $this->buildOverview($repository));
    }

    private function cached(ProjectRepository $repository, string $kind, callable $build): ?string
    {
        return Cache::remember("pilot:repo-context:v4:{$kind}:{$repository->id}", now()->addMinutes(30), function () use ($repository, $build) {
            try {
                return $build();
            } catch (Throwable $e) {
                Log::warning('Could not load repository context', ['repository_id' => $repository->id, 'error' => $e->getMessage()]);

                return null;
            }
        });
    }

    /** @return array{tree: array{paths: list<string>, truncated: bool}, readme: ?string} */
    private function fetch(ProjectRepository $repository): array
    {
        $installationId = (int) $repository->installation->installation_id;

        return [
            'tree' => $this->github->repositoryTree($installationId, $repository->full_name, $repository->default_branch),
            'readme' => $this->github->readme($installationId, $repository->full_name),
        ];
    }

    private function build(ProjectRepository $repository): string
    {
        ['tree' => $tree, 'readme' => $readme] = $this->fetch($repository);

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

        return $this->withReadme($lines, $readme);
    }

    private function buildOverview(ProjectRepository $repository): string
    {
        ['tree' => $tree, 'readme' => $readme] = $this->fetch($repository);

        $own = array_values(array_filter($tree['paths'], fn (string $path) => ! preg_match(self::SKIP, $path)));
        $rootFiles = array_values(array_filter($own, fn (string $path) => ! str_contains($path, '/')));

        // Files under each folder, counting everything below it, for folders up to MAX_OVERVIEW_DEPTH deep.
        $counts = [];
        foreach ($own as $path) {
            $parts = explode('/', $path);
            array_pop($parts);
            for ($depth = 1; $depth <= min(count($parts), self::MAX_OVERVIEW_DEPTH); $depth++) {
                $folder = implode('/', array_slice($parts, 0, $depth));
                $counts[$folder] = ($counts[$folder] ?? 0) + 1;
            }
        }

        // Shallow folders first, so a large repository still shows its whole top level.
        $folders = array_keys($counts);
        usort($folders, fn (string $a, string $b) => [substr_count($a, '/'), $a] <=> [substr_count($b, '/'), $b]);
        $budget = max(0, self::MAX_OVERVIEW_LINES - count($rootFiles));
        $shown = array_slice($folders, 0, $budget);
        sort($shown);

        $lines = [
            "Repository: {$repository->full_name} (branch {$repository->default_branch})",
            '',
            'Folders (files in each, including subfolders):',
            ...array_map(fn (string $folder) => "{$folder}/ ({$counts[$folder]})", $shown),
        ];

        if (count($folders) > count($shown)) {
            $lines[] = '('.number_format(count($folders) - count($shown)).' deeper folders not shown.)';
        }

        if ($rootFiles !== []) {
            $lines = [...$lines, '', 'Files at the root:', ...array_slice($rootFiles, 0, self::MAX_OVERVIEW_LINES)];
        }

        $skipped = count($tree['paths']) - count($own);
        if ($skipped > 0) {
            $lines[] = "({$skipped} third-party or generated files not counted, such as vendor/, node_modules/, Drupal core and contrib)";
        }

        if ($tree['truncated']) {
            $lines[] = '(GitHub returned only part of the file tree because the repository is very large, so the counts are incomplete.)';
        }

        // Said plainly, so the agent looks files up instead of asking the team for them.
        $lines[] = 'This is an overview, not a file list. Use find_files, list_directory and search_code to find individual files.';

        return $this->withReadme($lines, $readme);
    }

    /** @param list<string> $lines */
    private function withReadme(array $lines, ?string $readme): string
    {
        if ($readme !== null) {
            $lines = [...$lines, '', 'README:', mb_substr($readme, 0, self::MAX_README_CHARS)];
        }

        return implode("\n", $lines);
    }
}
