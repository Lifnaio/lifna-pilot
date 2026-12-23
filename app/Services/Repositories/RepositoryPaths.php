<?php

namespace App\Services\Repositories;

/**
 * Path rules shared by everything that reads repository files into a prompt.
 */
class RepositoryPaths
{
    // Files that may hold secrets are never read into a prompt or written by the agent.
    private const SECRET = '#(^|/)(\.env(\..*)?|\.npmrc|\.pypirc|id_[a-z0-9]+|.*\.(pem|key|p12|pfx)|auth\.json|credentials(\..*)?|settings\.local\.php)$#i';

    /** A tidy repository-relative path, or null for one that escapes the repository, points into .git or may hold secrets. */
    public static function clean(string $path): ?string
    {
        $path = trim(str_replace('\\', '/', $path), " \t\n/");

        if ($path === '' || strlen($path) > 255 || str_contains($path, '..') || $path === '.git' || str_starts_with($path, '.git/')
            || self::isSecret($path)) {
            return null;
        }

        return $path;
    }

    /** A tidy path the agent may write or delete: never a workflow file, which decides what runs with the repository's secrets. */
    public static function writable(string $path): ?string
    {
        $path = self::clean($path);

        return $path === null || str_starts_with($path, '.github/workflows/') ? null : $path;
    }

    public static function isSecret(string $path): bool
    {
        return (bool) preg_match(self::SECRET, $path);
    }
}
