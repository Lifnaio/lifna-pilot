<?php

namespace App\Services\Repositories;

use Closure;
use Composer\Semver\VersionParser;
use Throwable;

/**
 * Which PHP a site runs, for resolving its composer.lock (decision A40): Pilot's own PHP says nothing
 * about the site's servers, and Composer would otherwise choose, or refuse, versions for it. Read
 * from the files a Drupal repository usually has, most specific first, falling back to the lowest
 * PHP that composer.json allows.
 */
class SitePhpVersion
{
    /** Files that name the PHP version, with a pattern for it. */
    private const FILES = [
        '.ddev/config.yaml' => '/^php_version:\s*["\']?(\d+\.\d+)/m',
        '.upsun/config.yaml' => '/\btype:\s*["\']?php:(\d+\.\d+)/',
        '.platform.app.yaml' => '/\btype:\s*["\']?php:(\d+\.\d+)/',
        '.lando.yml' => '/^\s+php:\s*["\']?(\d+\.\d+)/m',
    ];

    /**
     * @param  array<string, mixed>  $manifest  the decoded composer.json
     * @param  Closure(string): ?string  $read  a file's contents in the repository, null when missing
     * @param  string  $dir  the folder holding composer.json, '' for the repository's root
     * @return array{version: string, from: string}|null
     */
    public function detect(array $manifest, Closure $read, string $dir = ''): ?array
    {
        foreach (array_unique([$dir === '' ? '' : $dir.'/', '']) as $prefix) {
            foreach (self::FILES as $file => $pattern) {
                if (preg_match($pattern, (string) $read($prefix.$file), $m)) {
                    return ['version' => $m[1], 'from' => $prefix.$file];
                }
            }
        }

        $constraint = $manifest['require']['php'] ?? null;
        if (! is_string($constraint)) {
            return null;
        }

        try {
            $lowest = (new VersionParser)->parseConstraints($constraint)->getLowerBound()->getVersion();
        } catch (Throwable) {
            return null;
        }

        return preg_match('/^(\d+\.\d+)\./', $lowest, $m) && $m[1] !== '0.0'
            ? ['version' => $m[1], 'from' => 'the lowest PHP composer.json allows']
            : null;
    }
}
