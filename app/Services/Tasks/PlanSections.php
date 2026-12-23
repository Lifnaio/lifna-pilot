<?php

namespace App\Services\Tasks;

use Illuminate\Support\Str;

/**
 * Splits a plan's Markdown into a summary and titled sections, so the task page can show the
 * summary and fold the detail away. The text itself is never changed: joined back together it is
 * the plan as the agent wrote it.
 */
class PlanSections
{
    /** The section where the agent lists what is still open, as AgentReplier asks for it. */
    public const CONCERNS = 'check before approving';

    /** The section about the task's Figma designs, as DesignContext asks for it. */
    public const DESIGN = 'design';

    /** The most files one build writes. A plan that names more is built in parts. */
    public const BUILD_FILES = 20;

    // Below the limit, because tests and files the plan only implies come on top of those it names.
    private const PART_FILES = 16;

    // A name without a folder counts as a file only with one of these endings, so `response.data` doesn't.
    private const SOURCE_FILES = 'php|module|install|inc|theme|twig|html?|js|mjs|cjs|jsx|ts|tsx|vue|svelte|css|scss|sass|less|ya?ml|json|lock|toml|xml|neon|md|txt|mod|py|rb|go|java|kt|swift|rs|cs|sh|sql|graphql|svg';

    /**
     * @return array{summary: string, sections: list<array{title: string, body: string}>}
     */
    public static function split(string $markdown): array
    {
        $summary = [];
        $sections = [];
        $current = null;
        $fenced = false;

        foreach (preg_split('/\R/', $markdown) ?: [] as $line) {
            // A "#" inside a code block is a comment, not a heading.
            if (preg_match('/^\s*(```|~~~)/', $line)) {
                $fenced = ! $fenced;
            }

            if (! $fenced && preg_match('/^#{1,3}\s+(.+?)\s*#*\s*$/', $line, $match)) {
                $current = count($sections);
                $sections[] = ['title' => trim($match[1], " \t*_:"), 'body' => ''];

                continue;
            }

            if ($current === null) {
                $summary[] = $line;
            } else {
                $sections[$current]['body'] .= $line."\n";
            }
        }

        $summary = trim(implode("\n", $summary));

        // Plans usually open with a "Summary" heading; that section is the summary.
        if ($summary === '' && $sections !== [] && preg_match('/^(summary|overview|what|goal)/i', $sections[0]['title'])) {
            $summary = trim(array_shift($sections)['body']);
        }

        return [
            'summary' => $summary,
            'sections' => array_values(array_filter(
                array_map(fn (array $section) => ['title' => $section['title'], 'body' => trim($section['body'])], $sections),
                fn (array $section) => $section['body'] !== '',
            )),
        ];
    }

    /**
     * What the plan card shows at a glance, as designed: the summary, what changed in this version, four facts and
     * a short count beside each fold. Everything is read from the plan text; nothing is invented.
     *
     * @param  list<string>  $repositories  the full names of the task's repositories
     * @return array{summary: string, changed: ?string, facts: list<array{0: string, 1: string}>, sections: list<array{title: string, body: string, meta: ?string, repository: bool, deletes: bool}>}
     */
    public static function present(string $markdown, array $repositories): array
    {
        $parts = self::split($markdown);
        $changed = null;

        // A revision opens with one "Changed:" line (AgentReplier asks for it); a material change has its own section.
        if (preg_match('/^\s*\**Changed(?: in this version)?\**\s*:\**\s*(.+)$/mi', $parts['summary'], $match)) {
            $changed = trim($match[1], ' *');
            $parts['summary'] = trim(str_replace($match[0], '', $parts['summary']));
        }
        foreach ($parts['sections'] as $i => $section) {
            if ($changed === null && preg_match('/^what changed/i', $section['title'])) {
                $changed = Str::limit(Str::squish(strip_tags(Str::markdown($section['body']))), 240);
            }
        }

        $deletions = self::deletions($markdown);
        $paths = array_values(array_unique([...self::files($markdown), ...$deletions]));
        $migrations = count(array_filter($paths, fn (string $path) => str_contains($path, 'migrations/')));
        $packages = array_values(array_filter($paths, fn (string $path) => in_array(basename($path), ['composer.json', 'package.json', 'composer.lock', 'package-lock.json', 'Gemfile', 'go.mod', 'requirements.txt', 'pyproject.toml'], true)));

        $names = array_map('strtolower', $repositories);

        return [
            'summary' => $parts['summary'],
            'changed' => $changed,
            'facts' => [
                ['Repositories', (string) max(1, count($repositories))],
                ['Files', $paths === [] ? 'Not named' : count($paths).($deletions === [] ? '' : ' ('.count($deletions).' deleted)')],
                ['Schema', $migrations === 0 ? 'No change' : ($migrations === 1 ? '1 migration' : "{$migrations} migrations")],
                ['Dependencies', $packages === [] ? 'None new' : implode(', ', array_unique(array_map('basename', $packages)))],
            ],
            'sections' => array_map(function (array $section) use ($names, $markdown): array {
                $repository = in_array(strtolower(trim($section['title'], '` ')), $names, true);
                preg_match_all('/^\s*\d+[.)]\s+/m', $section['body'], $numbered);
                preg_match_all('/^\s*[-*+]\s+/m', $section['body'], $bullets);
                $deletes = self::isDeletions($section['title']);
                $files = count($deletes ? self::deletions("# {$section['title']}\n{$section['body']}") : self::files($section['body']));
                $meta = match (true) {
                    $repository && self::leavesAlone($markdown, trim($section['title'], '` ')) => 'No changes',
                    ($repository || preg_match('/\bfiles?\b/i', $section['title'])) && $files > 0 => $files === 1 ? '1 file' : "{$files} files",
                    count($numbered[0]) > 0 => count($numbered[0]) === 1 ? '1 step' : count($numbered[0]).' steps',
                    count($bullets[0]) > 0 => count($bullets[0]) === 1 ? '1 note' : count($bullets[0]).' notes',
                    default => null,
                };

                return [...$section, 'meta' => $meta, 'repository' => $repository, 'deletes' => $deletes];
            }, $parts['sections']),
        ];
    }

    /**
     * Whether the plan says outright that nothing changes in this repository. Anything less than plain, such as a missing
     * section, a file named in it or a "but", counts as a change: approved work is never dropped on a guess.
     */
    public static function leavesAlone(string $markdown, string $repository): bool
    {
        $section = self::under($markdown, $repository);

        return $section !== null
            && self::paths($section) === []
            && self::deletions($section) === []
            && self::saysNoChange($section);
    }

    /**
     * Whether the plan names files to change in this repository, so an agent that writes nothing there hasn't carried it
     * out. A section that opens by saying nothing changes may still name a file, to say why.
     */
    public static function expectsChange(string $markdown, string $repository): bool
    {
        return self::filesIn($markdown, $repository) > 0 && ! self::saysNoChange((string) self::under($markdown, $repository));
    }

    private static function saysNoChange(string $section): bool
    {
        return preg_match('/^[\s*_>-]*(?:no (?:code |file )?changes?(?: (?:is|are))?(?: (?:needed|required|planned))?(?: (?:here|in this repository))?|nothing (?:to change|changes)(?: here)?)[\s*_]*(?:[.:;,]|$)/i', $section) === 1
            && preg_match('/\b(?:but|except|however|unless|apart from|other than|instead|although)\b/i', $section) !== 1;
    }

    /** What the plan says is still open, for the warning beside Approve plan, or null when nothing is. */
    public static function concerns(string $markdown): ?string
    {
        foreach (self::split($markdown)['sections'] as $section) {
            if (strcasecmp($section['title'], self::CONCERNS) === 0) {
                return $section['body'];
            }
        }

        return null;
    }

    /** Shows each hex colour in a plan's HTML beside its code, for people who don't read hex. */
    public static function withSwatches(string $html): string
    {
        // Between tags only, so nothing inside an address or an attribute is touched.
        return (string) preg_replace_callback('/(?<=[\s>(])#([0-9A-Fa-f]{6})\b(?=[^<>]*(?:<|$))/', fn (array $match) => '<svg class="mr-1 inline-block h-2.5 w-2.5 align-[-1px]" viewBox="0 0 10 10" aria-hidden="true"><rect width="10" height="10" rx="3" fill="#'.$match[1].'"/></svg>'.$match[0], $html);
    }

    /** How many files the plan names under this repository's heading. */
    public static function filesIn(string $markdown, string $repository): int
    {
        $section = (string) self::under($markdown, $repository);

        return count(array_unique([...self::paths($section), ...self::deletions($section)]));
    }

    /**
     * The files a plan says to delete (A76): the path each bullet starts with, under a "Files to delete" heading. Only
     * these may be deleted, so a file merely mentioned, there or anywhere else in the plan, never counts.
     *
     * @param  string|null  $repository  only those under this repository's own heading
     * @return list<string>
     */
    public static function deletions(string $markdown, ?string $repository = null): array
    {
        return array_values(array_unique(array_filter(array_map(self::pathOf(...),
            self::deletionBullets($repository === null ? $markdown : (string) self::under($markdown, $repository))))));
    }

    /** @return list<string> bullets under "Files to delete" that name no file, so nobody approves one Pilot would leave behind */
    public static function unreadableDeletions(string $markdown): array
    {
        return array_values(array_filter(self::deletionBullets($markdown),
            fn (string $bullet) => self::pathOf($bullet) === null && ! preg_match('~^[\s*_]*(?:none|nothing|no files|n/a)\b~i', $bullet)));
    }

    private static function pathOf(string $bullet): ?string
    {
        return preg_match('~^[*_]*`([^`]+)`~', $bullet, $match) ? (preg_replace('~^(?:\./)+~', '', trim($match[1])) ?: null) : null;
    }

    private static function isDeletions(string $title): bool
    {
        return preg_match('/^files? to (?:delete|remove)$/i', trim($title, " \t*_:`")) === 1;
    }

    /** @return list<string> */
    private static function deletionBullets(string $markdown): array
    {
        $bullets = [];
        $level = null;
        $fenced = false;

        foreach (preg_split('/\R/', $markdown) ?: [] as $line) {
            if (preg_match('/^\s*(```|~~~)/', $line)) {
                $fenced = ! $fenced;
            }

            if ($fenced) {
                continue;
            }

            if (preg_match('/^(#{1,6})\s+(.+?)\s*#*\s*$/', $line, $match)) {
                if (self::isDeletions($match[2])) {
                    $level = strlen($match[1]);
                } elseif ($level !== null && strlen($match[1]) <= $level) {
                    $level = null;
                }
            } elseif ($level !== null && preg_match('/^\s*(?:[-*+]|\d+[.)])\s+(.+)$/', $line, $match)) {
                $bullets[] = trim($match[1]);
            }
        }

        return $bullets;
    }

    /** Everything under a repository's own heading, smaller headings included, or null unless there is exactly one. */
    public static function under(string $markdown, string $repository): ?string
    {
        $found = [];
        $level = null;
        $fenced = false;

        foreach (preg_split('/\R/', $markdown) ?: [] as $line) {
            if (preg_match('/^\s*(```|~~~)/', $line)) {
                $fenced = ! $fenced;
            }

            if (! $fenced && preg_match('/^(#{1,6})\s+(.+?)\s*#*\s*$/', $line, $match)) {
                if (strcasecmp(trim($match[2], " \t*_:`"), $repository) === 0) {
                    $level = strlen($match[1]);
                    $found[] = '';

                    continue;
                }

                if ($level !== null && strlen($match[1]) <= $level) {
                    $level = null;
                }
            }

            if ($level !== null) {
                $found[array_key_last($found)] .= $line."\n";
            }
        }

        return count($found) === 1 ? trim($found[0]) : null;
    }

    /**
     * The files a plan names, each once. Plans often give a file's name or the end of its path under a heading for its
     * folder, such as `Helper.php`, so unlike paths() this counts those too when they end like a source file. Checking a
     * build against anything less let whole parts of a plan go missing without a word.
     *
     * @return list<string>
     */
    public static function files(string $text): array
    {
        preg_match_all('~`([^`\s]+)`~', $text, $quoted);

        $names = array_filter(
            array_map(fn (string $name) => preg_replace('~^(?:\./|/)+~', '', rtrim($name, '.,:;')), $quoted[1]),
            fn (string $name) => preg_match('~^[\w@+-][\w.@+-]*\.(?:'.self::SOURCE_FILES.')$~i', $name) === 1,
        );
        $all = array_values(array_unique([...array_filter(self::paths($text), fn (string $path) => ! str_starts_with($path, '/')), ...$names]));

        return array_values(array_filter($all, fn (string $file) => ! self::covered($file, array_diff($all, [$file]))));
    }

    /**
     * The files a plan names other than those it deletes, which is what a build has to have written.
     *
     * @return list<string>
     */
    public static function toWrite(string $text): array
    {
        $deletions = self::deletions($text);

        return array_values(array_filter(self::files($text), fn (string $file) => ! self::covered($file, $deletions)));
    }

    /**
     * The parts a plan too long for one build is built in, following its own sections in order, or none when it fits in
     * one. Worked out from the approved text alone, so what the approver saw is what is built.
     *
     * @return list<array{title: string, files: list<string>}>
     */
    public static function parts(string $text): array
    {
        $left = self::toWrite($text);

        if (count($left) <= self::BUILD_FILES) {
            return [];
        }

        $groups = [];
        foreach (self::split($text)['sections'] as $section) {
            // Its bullets may say where a moved file goes, but the heading would make a misleading name for a part.
            if (self::isDeletions($section['title'])) {
                continue;
            }

            $named = self::files($section['body']);
            $files = array_values(array_filter($left, fn (string $file) => array_filter($named, fn (string $name) => self::covered($name, [$file])) !== []));
            $left = array_values(array_diff($left, $files));

            if ($files !== []) {
                $groups[] = ['title' => trim(preg_replace('/^\d+[.)]\s*/', '', str_replace(['`', '*'], '', $section['title']))), 'files' => $files];
            }
        }
        if ($left !== []) {
            $groups[] = ['title' => $groups === [] ? 'Files' : 'Other files', 'files' => $left];
        }

        $parts = [];
        foreach ($groups as $group) {
            $chunks = array_chunk($group['files'], (int) ceil(count($group['files']) / ceil(count($group['files']) / self::PART_FILES)));

            foreach ($chunks as $i => $files) {
                $title = $group['title'].(count($chunks) > 1 ? ' ('.($i + 1).' of '.count($chunks).')' : '');
                $last = array_key_last($parts);

                if ($last !== null && count($parts[$last]['files']) + count($files) <= self::PART_FILES) {
                    $parts[$last]['titles'][] = $title;
                    $parts[$last]['files'] = [...$parts[$last]['files'], ...$files];
                } else {
                    $parts[] = ['titles' => [$title], 'files' => $files];
                }
            }
        }

        return array_map(fn (array $part) => [
            // "Back end and saved searches page", but never "aPI".
            'title' => Str::limit(collect($part['titles'])->map(fn (string $title, int $i) => $i > 0 && preg_match('/^\p{Lu}\p{Ll}/u', $title) ? Str::lcfirst($title) : $title)->join(', ', ' and '), 120),
            'files' => $part['files'],
        ], $parts);
    }

    /**
     * The parts in each repository that needs more than one, by repository name.
     *
     * @param  list<string>  $repositories  the full names of the task's repositories
     * @return array<string, list<array{title: string, files: list<string>}>>
     */
    public static function partsIn(string $markdown, array $repositories): array
    {
        return array_filter(array_combine($repositories, array_map(
            fn (string $name) => self::parts(count($repositories) > 1 ? (string) self::under($markdown, $name) : $markdown), $repositories,
        )));
    }

    /**
     * Whether one of these paths is the file a plan named, by its whole path or the end of it.
     *
     * @param  array<array-key, string>  $paths
     */
    public static function covered(string $file, array $paths): bool
    {
        foreach ($paths as $path) {
            if ($path === $file || str_ends_with($path, "/{$file}")) {
                return true;
            }
        }

        return false;
    }

    /**
     * File paths a plan names, in backticks or bare, the way the implementer reads them.
     *
     * @return list<string>
     */
    public static function paths(string $text): array
    {
        preg_match_all('~`([^`\s]+)`~', $text, $quoted);
        preg_match_all('~(?<![\w./:@-])((?:[\w.-]+/)+[\w.-]*\w\.[A-Za-z0-9]+)(?![\w/])~', $text, $bare);

        return array_values(array_unique(array_filter(
            array_map(fn (string $path) => ltrim(rtrim($path, '.,:;'), './'), [...$quoted[1], ...$bare[1]]),
            fn (string $path) => preg_match('~^[\w.@+/-]+$~', $path) && preg_match('~/.*\.[A-Za-z0-9]+$|^[\w.-]+\.(json|lock|toml|txt|mod)$~', $path) && ! str_contains($path, '://'),
        )));
    }
}
