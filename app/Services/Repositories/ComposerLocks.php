<?php

namespace App\Services\Repositories;

use Composer\Package\Locker;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Symfony\Component\Process\PhpExecutableFinder;

/**
 * Regenerates a repository's composer.lock with Composer, so a change to composer.json ships with
 * a matching lock instead of a hand-edited one (decision A40). Composer resolves versions only: it
 * runs with --no-install, --no-scripts and --no-plugins, in an empty folder holding just the two
 * files, with none of Pilot's environment, and may fetch only from the registries the operator
 * allows. Nothing from the repository runs and no credentials are offered, so private packages are
 * left to people.
 */
class ComposerLocks
{
    public static function enabled(): bool
    {
        return (bool) config('pilot.composer.enabled');
    }

    public static function isLock(string $path): bool
    {
        return basename($path) === 'composer.lock';
    }

    public static function isManifest(string $path): bool
    {
        return basename($path) === 'composer.json';
    }

    public static function lockFor(string $manifest): string
    {
        $dir = dirname($manifest);

        return $dir === '.' ? 'composer.lock' : $dir.'/composer.lock';
    }

    /**
     * Packages whose requirement was added, removed or changed between two versions of composer.json.
     *
     * @return list<string>
     */
    public function changedPackages(?string $before, string $after): array
    {
        $old = json_decode((string) $before, true);
        $new = json_decode($after, true);
        $requirements = fn ($json) => is_array($json) ? [...(array) ($json['require'] ?? []), ...(array) ($json['require-dev'] ?? [])] : [];
        [$old, $new] = [$requirements($old), $requirements($new)];

        $changed = array_keys(array_diff_assoc($new, $old) + array_diff_key($old, $new));

        // Platform requirements such as php or ext-gd aren't packages Composer can update.
        return array_values(array_filter($changed, fn ($name) => is_string($name) && str_contains($name, '/')));
    }

    /**
     * Packages one composer.lock holds at a different version from another, or that only the newer one holds.
     *
     * @return list<string>
     */
    public function changedLockPackages(?string $before, string $after): array
    {
        $versions = function (?string $lock): array {
            $json = json_decode((string) $lock, true);
            $packages = is_array($json) ? [...(array) ($json['packages'] ?? []), ...(array) ($json['packages-dev'] ?? [])] : [];

            return collect($packages)->filter(fn ($p) => is_array($p) && is_string($p['name'] ?? null))
                ->mapWithKeys(fn ($p) => [$p['name'] => (string) ($p['version'] ?? '').'@'.(string) ($p['dist']['reference'] ?? $p['source']['reference'] ?? '')])->all();
        };

        return array_keys(array_diff_assoc($versions($after), $versions($before)));
    }

    /** @return list<string> the names of the packages a composer.lock holds */
    public function lockedPackages(string $lock): array
    {
        return $this->changedLockPackages(null, $lock);
    }

    /**
     * The new composer.lock for $manifest, with $packages updated (and what they depend on). With no
     * packages, only the lock's content hash is brought up to date.
     *
     * @param  list<string>  $packages
     * @param  ?ComposerMerge  $merge  reads the files a composer.json using the merge plugin includes
     * @param  ?string  $php  the site's PHP version, such as 8.3, used unless composer.json sets config.platform.php
     *
     * @throws ComposerLockFailed
     */
    public function refresh(string $manifest, string $lock, array $packages, string $path = 'composer.json', ?ComposerMerge $merge = null, ?string $php = null): string
    {
        if (! self::enabled()) {
            throw new ComposerLockFailed('Updating composer.lock with Composer is turned off on this installation, so a person needs to run composer update and push the result.');
        }

        $json = json_decode($manifest, true);
        if (! is_array($json) || ! json_decode($manifest) instanceof \stdClass) {
            throw new ComposerLockFailed('composer.json isn\'t valid JSON, so Composer can\'t read it.');
        }

        foreach ($packages as $package) {
            if (! preg_match('/^[a-z0-9_.*-]+\/[a-z0-9_.*-]+$/i', $package)) {
                throw new ComposerLockFailed("\"{$package}\" isn't a package name Composer can update.");
            }
        }

        // Only config.platform changes which versions are chosen, and it's the only config in the
        // lock's content hash. Everything else, such as cache-dir, auth or secure-http, is dropped.
        // Decoded as objects, so an empty {} stays one and the hash still matches the repository's.
        $safe = json_decode($manifest);
        $platform = $safe->config->platform ?? null;
        unset($safe->config, $safe->scripts);
        if (is_object($platform)) {
            $safe->config = (object) ['platform' => $platform];
        }

        // Resolve for the site's PHP, not Pilot's own. The latest patch release stands in for the
        // minor version, so packages needing a recent patch aren't refused.
        // A composer.json that sets a platform already says what to resolve for.
        $pinnedPhp = $php !== null && preg_match('/^\d+\.\d+$/', $php) === 1 && $platform === null;
        if ($pinnedPhp) {
            $safe->config = (object) ['platform' => (object) ['php' => $php.'.99']];
        }

        if (ComposerMerge::uses($safe)) {
            if ($merge === null) {
                throw new ComposerLockFailed('composer.json uses the merge plugin, and Pilot can\'t read the files it includes here. A person needs to run composer update and push the result.');
            }
            $merge->into($safe, $path);
        }

        // Checked after merging, since included files can name package sources too.
        $this->checkSources(json_decode(json_encode($safe), true));

        $dir = sys_get_temp_dir().'/pilot-composer-'.Str::random(16);
        File::ensureDirectoryExists($dir.'/home', 0700);

        try {
            File::put($dir.'/composer.json', json_encode($safe, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            File::put($dir.'/composer.lock', $lock);

            // As few changes as possible: only the named packages and what they need. Packages the site
            // requires itself are only touched when the update can't be resolved without them.
            $run = fn (string $dependencies) => Process::path($dir)
                ->env($this->environment($dir))
                ->timeout((int) config('pilot.composer.timeout'))
                ->run([
                    (new PhpExecutableFinder)->find(false) ?: 'php',
                    '-d', 'memory_limit='.config('pilot.composer.memory_limit'),
                    base_path('vendor/composer/composer/bin/composer'),
                    'update', ...($packages === [] ? ['--lock'] : [...$packages, $dependencies, '--minimal-changes']),
                    '--no-install', '--no-scripts', '--no-plugins', '--no-interaction', '--no-progress', '--no-audit',
                    // Pilot's own PHP extensions say nothing about the site's servers.
                    '--ignore-platform-req=ext-*',
                ]);

            $result = $run('--with-dependencies');
            if (! $result->successful() && $packages !== []) {
                $result = $run('--with-all-dependencies');
            }

            if (! $result->successful()) {
                throw new ComposerLockFailed("Composer couldn't update composer.lock:\n\n```\n".$this->tail($result->errorOutput() ?: $result->output())."\n```");
            }

            // Composer hashed the file it was given; the repository's own composer.json is what the
            // lock must match, as it would after composer update with the merge plugin.
            $new = preg_replace('/"content-hash": "[0-9a-f]+"/', '"content-hash": "'.Locker::getContentHash($manifest).'"', File::get($dir.'/composer.lock'), 1);

            // The site's own composer.json sets no platform, so its lock records none.
            return $pinnedPhp ? preg_replace('/\n    "platform-overrides": \{[^{}]*\},?/', '', $new, 1) : $new;
        } finally {
            File::deleteDirectory($dir);
        }
    }

    /**
     * The packages whose locked version changed between two locks, by name.
     *
     * @return array<string, array{from: ?string, to: ?string}>
     */
    public function changes(string $old, string $new): array
    {
        $versions = function (string $lock): array {
            $json = json_decode($lock, true);

            return collect([...(array) ($json['packages'] ?? []), ...(array) ($json['packages-dev'] ?? [])])
                ->filter(fn ($p) => is_array($p) && isset($p['name'], $p['version']))
                ->mapWithKeys(fn ($p) => [(string) $p['name'] => (string) $p['version']])
                ->all();
        };
        [$before, $after] = [$versions($old), $versions($new)];

        $changes = [];
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $name) {
            if (($before[$name] ?? null) !== ($after[$name] ?? null)) {
                $changes[$name] = ['from' => $before[$name] ?? null, 'to' => $after[$name] ?? null];
            }
        }
        ksort($changes);

        return $changes;
    }

    /**
     * Only public registries the operator allows, and inline package definitions: anything else
     * could make Composer clone repositories, read local paths or reach private hosts. Every
     * source Pilot can't use is named at once, so the team sees the whole list in one go.
     *
     * @param  array<string, mixed>  $json
     */
    private function checkSources(array $json): void
    {
        $allowed = (array) config('pilot.composer.registries');
        $refused = [];

        foreach ((array) ($json['repositories'] ?? []) as $repository) {
            // { "packagist.org": false } turns a registry off, which is always safe.
            if ($repository === false || (is_array($repository) && array_values($repository) === [false])) {
                continue;
            }

            $type = is_array($repository) ? ($repository['type'] ?? null) : null;

            // A "package" repository is the package's metadata written out in composer.json. Its dist
            // and source URLs are only fetched when installing, which Pilot never does.
            if ($type === 'package') {
                continue;
            }

            $url = is_array($repository) ? (string) ($repository['url'] ?? '') : '';
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));

            if ($type !== 'composer' || parse_url($url, PHP_URL_SCHEME) !== 'https' || ! collect($allowed)->contains(fn ($a) => $host === $a || str_ends_with($host, '.'.$a))) {
                $refused[] = $url !== '' ? "{$type} {$url}" : ($type ?? 'an unnamed repository');
            }
        }

        if ($refused !== []) {
            $refused = array_values(array_unique($refused));

            throw new ComposerLockFailed((count($refused) === 1 ? "composer.json lists a package source Pilot can't use: {$refused[0]}." : "composer.json lists package sources Pilot can't use:\n\n- ".implode("\n- ", $refused)."\n\n")
                .' Pilot only fetches from '.implode(', ', $allowed).' and package definitions written into composer.json, so a person needs to run composer update and push the result.');
        }
    }

    /**
     * None of Pilot's own environment (database, app key, API keys) reaches Composer, apart from
     * the path and any proxy the operator set.
     *
     * @return array<string, string|false>
     */
    private function environment(string $dir): array
    {
        $inherited = array_keys([...getenv(), ...$_ENV, ...array_filter($_SERVER, 'is_string')]);
        $keep = ['PATH', 'HTTP_PROXY', 'HTTPS_PROXY', 'NO_PROXY', 'http_proxy', 'https_proxy', 'no_proxy'];

        return [
            ...array_fill_keys(array_diff($inherited, $keep), false),
            'HOME' => $dir.'/home',
            'COMPOSER_HOME' => $dir.'/home',
            // Holds only public package metadata, so teams can share it.
            'COMPOSER_CACHE_DIR' => storage_path('framework/cache/composer'),
            'COMPOSER_NO_INTERACTION' => '1',
            'COMPOSER_ALLOW_SUPERUSER' => '1',
            'COMPOSER_DISABLE_XDEBUG_WARN' => '1',
        ];
    }

    private function tail(string $output): string
    {
        return str_replace('```', "'''", trim(mb_substr(trim(preg_replace('/\e\[[0-9;]*m/', '', $output)), -3000)));
    }
}
