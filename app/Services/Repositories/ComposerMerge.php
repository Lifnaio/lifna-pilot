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
 *
 * It also reads the packages a "path" repository names, for ComposerLocks.
 */
class ComposerMerge
{
    private const MAX_FILES = 200;

    private const LINKS = ['require', 'conflict', 'provide'];

    /** @var array<string, true> */
    private array $merged = [];

    /** @var array<string, mixed> */
    private array $settings = [];

    private string $rootDir = '';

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
        $this->rootDir = dirname($path) === '.' ? '' : dirname($path).'/';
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

    /**
     * The composer.json of each package a path repository's $url names, by its path in the repository.
     *
     * @return array<string, string>
     *
     * @throws ComposerLockFailed
     */
    public function pathPackages(string $url, string $from): array
    {
        $manifest = self::pathManifest($url, $from) ?? throw new ComposerLockFailed("The package folder {$url} is outside the repository, so Pilot can't read it.");

        // A plain folder needs no listing, so it works in a repository too large to list.
        $files = strpbrk($manifest, '*?[') === false ? [$manifest] : $this->glob($manifest, 'package its path sources name');

        if (count($files) > self::MAX_FILES) {
            throw new ComposerLockFailed("{$url} names more than ".self::MAX_FILES.' packages, more than Pilot will read. A person needs to run composer update and push the result.');
        }

        $packages = [];
        foreach ($files as $file) {
            $json = ($this->read)($file);
            if ($json === null) {
                continue;
            }
            if (! json_decode($json) instanceof stdClass) {
                throw new ComposerLockFailed("{$file}, a package in this repository, isn't valid JSON.");
            }
            $packages[$file] = $json;
        }

        return $packages;
    }

    /**
     * The pattern matching the composer.json files a path repository's $url names, relative to the
     * repository, or null when it isn't a folder inside it. Composer expands ~, $VAR and %VAR%, and
     * braces, which fnmatch() doesn't, so those are refused.
     */
    public static function pathManifest(string $url, string $from): ?string
    {
        if ($url === '' || preg_match('/[~$%{}\\\\\x00-\x1f]/', $url) === 1 || str_contains($url, '://')) {
            return null;
        }

        $path = self::normalise((dirname($from) === '.' ? '' : dirname($from).'/').$url, absolute: str_starts_with($url, '/'));

        return $path === null || $path === '' || in_array('.git', explode('/', strtolower($path)), true) ? null : $path.'/composer.json';
    }

    /** An included file's path repository, relative to the root composer.json as the plugin makes it. */
    private function fromRoot(mixed $repository, string $path): mixed
    {
        if (! $repository instanceof stdClass || ($repository->type ?? null) !== 'path' || ! is_string($repository->url ?? null)
            || self::pathManifest($repository->url, $path) === null || dirname($path) === '.') {
            return $repository;
        }

        $dir = dirname($path).'/';
        $repository = clone $repository;
        $repository->url = (str_starts_with($dir, $this->rootDir) ? substr($dir, strlen($this->rootDir)) : str_repeat('../', substr_count($this->rootDir, '/')).$dir).$repository->url;

        return $repository;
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
            $repositories = array_map(fn ($repository) => $this->fromRoot($repository, $path), array_values((array) $json->repositories));
            $root->repositories = [...$repositories, ...array_values((array) ($root->repositories ?? []))];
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
        $full = self::normalise(($base === '.' ? '' : $base.'/').$pattern);

        if ($full === null) {
            throw new ComposerLockFailed("The merge plugin pattern {$pattern} reaches outside the repository, so Pilot can't follow it.");
        }

        $files = $this->glob($full, 'file the merge plugin includes');

        if ($required && $files === []) {
            throw new ComposerLockFailed("No files match {$pattern}, which the merge plugin requires.");
        }

        return $files;
    }

    /** @return list<string> */
    private function glob(string $pattern, string $what): array
    {
        $tree = ($this->tree)();
        if ($tree['truncated']) {
            throw new ComposerLockFailed("The repository is too large for Pilot to list every {$what}. A person needs to run composer update and push the result.");
        }

        $files = array_values(array_filter($tree['paths'], fn (string $p) => fnmatch($pattern, $p, FNM_PATHNAME | FNM_PERIOD)));
        sort($files, SORT_STRING);

        return $files;
    }

    /** The path without ./ and ../, or null when it is absolute or leaves the repository. */
    private static function normalise(string $path, bool $absolute = false): ?string
    {
        if ($absolute || str_starts_with($path, '/') || str_contains($path, '\\')) {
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
