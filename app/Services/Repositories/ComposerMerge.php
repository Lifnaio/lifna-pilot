<?php

namespace App\Services\Repositories;

use Closure;
use stdClass;

/**
 * Does what wikimedia/composer-merge-plugin does to the root package, from the repository's files,
 * so Composer can resolve a site that uses it without running the plugin (decision A40). The
 * included composer.json files are read as data: their require, require-dev, conflict, provide,
 * replace and repositories are merged in following the plugin's rules (globs relative to the file
 * that names them, recursion, and its three ways of handling a package required twice). Autoload,
 * extra, scripts and suggest don't change which versions are chosen, so they are left out.
 */
class ComposerMerge
{
    private const MAX_FILES = 200;

    private const LINKS = ['require', 'conflict', 'provide'];

    /** @var array<string, true> */
    private array $merged = [];

    /** @var array<string, mixed> */
    private array $settings = [];

    /**
     * @param  Closure(string): ?string  $read  a file's contents in the repository, null when missing
     * @param  Closure(): array{paths: list<string>, truncated: bool}  $tree  every file in the repository
     */
    public function __construct(private readonly Closure $read, private readonly Closure $tree) {}

    public static function uses(mixed $manifest): bool
    {
        return $manifest instanceof stdClass && isset($manifest->extra->{'merge-plugin'});
    }

    /**
     * Merges the files the root composer.json at $path includes into $root, in place.
     *
     * @throws ComposerLockFailed
     */
    public function into(stdClass $root, string $path): void
    {
        $this->merged = [$path => true];
        $config = (array) $root->extra->{'merge-plugin'};
        $this->settings = [
            'recurse' => (bool) ($config['recurse'] ?? true),
            'replace' => (bool) ($config['replace'] ?? false),
            'ignore-duplicates' => (bool) ($config['ignore-duplicates'] ?? false),
            'merge-dev' => (bool) ($config['merge-dev'] ?? true),
            'merge-replace' => (bool) ($config['merge-replace'] ?? true),
        ];

        $this->mergeIncludes($root, $root, $path);
    }

    private function mergeIncludes(stdClass $root, stdClass $from, string $path): void
    {
        $config = (array) ($from->extra->{'merge-plugin'} ?? []);

        foreach (['include' => false, 'require' => true] as $key => $required) {
            foreach ((array) ($config[$key] ?? []) as $pattern) {
                foreach ($this->matches((string) $pattern, $path, $required) as $file) {
                    $this->mergeFile($root, $file);
                }
            }
        }
    }

    private function mergeFile(stdClass $root, string $path): void
    {
        if (isset($this->merged[$path])) {
            return;
        }

        if (count($this->merged) > self::MAX_FILES) {
            throw new ComposerLockFailed('composer.json merges in more than '.self::MAX_FILES.' files, more than Pilot will read. A person needs to run composer update and push the result.');
        }

        $this->merged[$path] = true;
        $json = json_decode((string) ($this->read)($path));

        if (! $json instanceof stdClass) {
            throw new ComposerLockFailed("{$path}, which the merge plugin includes, isn't valid JSON.");
        }

        foreach ([...self::LINKS, ...($this->settings['merge-dev'] ? ['require-dev'] : []), ...($this->settings['merge-replace'] ? ['replace'] : [])] as $type) {
            if (isset($json->{$type})) {
                $root->{$type} = (object) $this->mergeLinks((array) ($root->{$type} ?? []), (array) $json->{$type});
            }
        }

        // The plugin puts an included file's repositories ahead of the root's.
        if (isset($json->repositories)) {
            $root->repositories = [...array_values((array) $json->repositories), ...array_values((array) ($root->repositories ?? []))];
        }

        if ($this->settings['recurse']) {
            $this->mergeIncludes($root, $json, $path);
        }
    }

    /**
     * @param  array<string, string>  $origin
     * @param  array<string, string>  $merge
     * @return array<string, string>
     */
    private function mergeLinks(array $origin, array $merge): array
    {
        foreach ($merge as $name => $constraint) {
            $constraint = (string) $constraint;

            $origin[$name] = match (true) {
                ! isset($origin[$name]) => $constraint,
                $this->settings['ignore-duplicates'] => $origin[$name],
                $this->settings['replace'] => $constraint,
                // Both must hold, as in the plugin; Composer reads ", " as "and".
                $origin[$name] === $constraint => $constraint,
                default => $origin[$name].', '.$constraint,
            };
        }

        return $origin;
    }

    /**
     * Files matching a glob() pattern, which is relative to the folder of the file naming it,
     * sorted as glob() sorts them.
     *
     * @return list<string>
     */
    private function matches(string $pattern, string $from, bool $required): array
    {
        $base = dirname($from);
        $full = $this->normalise(($base === '.' ? '' : $base.'/').$pattern);

        if ($full === null) {
            throw new ComposerLockFailed("The merge plugin pattern {$pattern} reaches outside the repository, so Pilot can't follow it.");
        }

        $tree = ($this->tree)();
        if ($tree['truncated']) {
            throw new ComposerLockFailed('The repository is too large for Pilot to list every file the merge plugin includes. A person needs to run composer update and push the result.');
        }

        $files = array_values(array_filter($tree['paths'], fn (string $p) => fnmatch($full, $p, FNM_PATHNAME | FNM_PERIOD)));
        sort($files, SORT_STRING);

        if ($required && $files === []) {
            throw new ComposerLockFailed("No files match {$pattern}, which the merge plugin requires.");
        }

        return $files;
    }

    /** The path without ./ and ../, or null when it is absolute or leaves the repository. */
    private function normalise(string $path): ?string
    {
        if (str_starts_with($path, '/') || str_contains($path, '\\')) {
            return null;
        }

        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if ($parts === []) {
                    return null;
                }
                array_pop($parts);

                continue;
            }
            $parts[] = $part;
        }

        return implode('/', $parts);
    }
}
