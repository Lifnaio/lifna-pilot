<?php

namespace App\Services\Feedback;

/** The commit this copy of Pilot was built from, read from files so the web app never runs git. */
final class BuildCommit
{
    public static function read(string $root): ?string
    {
        // An archive downloaded from GitHub has no .git, but GitHub writes the commit into this file (.gitattributes).
        return self::sha(self::contents("{$root}/release-commit.txt")) ?? self::fromGit("{$root}/.git");
    }

    private static function fromGit(string $git): ?string
    {
        $head = self::contents("{$git}/HEAD");

        if (! str_starts_with($head, 'ref: ')) {
            return self::sha($head);
        }

        $ref = substr($head, 5);

        if (! preg_match('#^refs/heads/[\w./-]+$#', $ref) || str_contains($ref, '..')) {
            return null;
        }

        return self::sha(self::contents("{$git}/{$ref}"))
            ?? (preg_match('/^([0-9a-f]{40}) '.preg_quote($ref, '/').'$/m', self::contents("{$git}/packed-refs"), $match) ? $match[1] : null);
    }

    private static function contents(string $path): string
    {
        return is_file($path) ? trim((string) file_get_contents($path)) : '';
    }

    private static function sha(string $text): ?string
    {
        return preg_match('/^[0-9a-f]{40}$/', $text) ? $text : null;
    }
}
