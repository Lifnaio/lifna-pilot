<?php

namespace App\Services\Tasks;

use App\Models\ProjectRepository;
use App\Services\Repositories\GitProvider;
use App\Services\Repositories\GitProviders;
use App\Services\Repositories\PackageSources;
use App\Services\Repositories\RepositoryPaths;
use App\Services\Repositories\RepositoryUnavailable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Read-only tools the task agent uses to look around the task's repository before it asks the
 * team anything, and the implementer uses to find the files a plan touches. They only read,
 * with the repository's own GitHub installation token or GitLab token; nothing runs and nothing is written. Results
 * are untrusted repository content and are framed as such for the model.
 */
class RepositoryTools
{
    private const MAX_LIST_ENTRIES = 500;

    private const MAX_FIND_RESULTS = 200;

    private const READ_WINDOW_LINES = 400;

    // search_files reads every file it searches, so a pattern has to narrow things down first.
    private const MAX_SEARCH_FILES = 20;

    private const MAX_SEARCH_MATCHES = 150;

    private const MAX_MATCHES_PER_FILE = 40;

    private const MAX_READ_BYTES = 40_000;

    // Package files are read from a local archive, so many more can be searched than over the API.
    private const MAX_PACKAGE_SEARCH_FILES = 3000;

    // Across one reply, so a curious agent can't pour a whole repository into the prompt.
    private const REPLY_READ_BUDGET = 250_000;

    private ProjectRepository $repository;

    /** @var array{paths: list<string>, truncated: bool}|null */
    private ?array $tree = null;

    private int $bytesRead = 0;

    /** @var list<string> */
    private array $read = [];

    private int $searches = 0;

    private ?string $ref = null;

    private GitProvider $provider;

    private ?string $lock = null;

    /**
     * The repository and branch the tools read unless a call names another, and the task's other
     * repositories it may name, each with the branch to read.
     *
     * @var array<string, array{0: ProjectRepository, 1: ?string}>
     */
    private array $readable = [];

    private string $home = '';

    /** Reads other versions of the code: pull requests and branches people named in the chat. */
    private ?LinkedPullRequests $linked = null;

    /** The version a call asked for, as it named it, or null for the usual branch. */
    private ?string $version = null;

    public function __construct(private readonly GitProviders $providers, private readonly PackageSources $packages) {}

    /**
     * Starts a fresh reply against one repository, reading its default branch unless another is
     * given (the implementer reads the branch its pull request will target).
     */
    public function start(ProjectRepository $repository, ?string $ref = null): static
    {
        $this->repository = $repository;
        $this->provider = $this->providers->for($repository);
        $this->ref = $ref;
        $this->tree = null;
        $this->bytesRead = 0;
        $this->read = [];
        $this->searches = 0;
        $this->lock = null;
        $this->home = $repository->full_name;
        $this->readable = [$this->home => [$repository, $ref]];
        $this->linked = null;
        $this->version = null;

        return $this;
    }

    /**
     * Lets this reply also read the task's other repositories: every tool then takes a `repository`
     * to say which one. Only repositories of the task itself are ever passed here.
     *
     * @param  iterable<array{0: ProjectRepository, 1: ?string}>  $others  each with the branch to read, or null for its default
     */
    public function alongside(iterable $others): static
    {
        foreach ($others as [$repository, $ref]) {
            $this->readable[$repository->full_name] ??= [$repository, $ref];
        }

        return $this;
    }

    /** Lets a call also read a pull request or branch that people named in the chat, instead of the usual branch. */
    public function orVersions(?LinkedPullRequests $linked): static
    {
        $this->linked = $linked;

        return $this;
    }

    /**
     * Points the tools at the repository and version a call names, or back at the main one and its usual branch when it
     * names none.
     *
     * @throws RepositoryUnavailable when the version can't be read
     */
    private function lookIn(string $name, string $version): bool
    {
        $name = $name === '' ? $this->home : $name;

        if (! isset($this->readable[$name])) {
            return false;
        }

        [$repository, $ref] = $this->readable[$name];
        $version = $this->linked === null || trim($version) === '' ? null : trim($version);

        if ($version !== null) {
            $ref = $this->linked->commit($repository, $version);
        }

        if ($name !== $this->repository->full_name || $ref !== $this->ref) {
            $this->repository = $repository;
            $this->ref = $ref;
            $this->provider = $this->providers->for($repository);
            $this->tree = null;
            $this->lock = null;
        }

        $this->version = $version;

        return true;
    }

    /** @return list<array<string, mixed>> */
    public function definitions(): array
    {
        $definitions = $this->ownDefinitions();

        if ($this->linked !== null) {
            foreach ($definitions as &$definition) {
                // Code search only ever covers the default branch, on GitHub and GitLab alike.
                if ($definition['name'] !== 'search_code') {
                    $definition['inputSchema']['properties']['version'] = [
                        'type' => 'string',
                        'description' => 'Another version of the code to read: a pull request or merge request number such as "#12", or a branch name, that a team member named in the chat, or this task\'s own. Leave it out for the branch this task works from.',
                    ];
                }
            }
            unset($definition);
        }

        if (count($this->readable) > 1) {
            foreach ($definitions as &$definition) {
                $definition['inputSchema']['properties']['repository'] = [
                    'type' => 'string',
                    'enum' => array_keys($this->readable),
                    'description' => "Which of the task's repositories to look in. Leave it out for {$this->home}.",
                ];
            }
        }

        return $definitions;
    }

    /** @return list<array<string, mixed>> */
    private function ownDefinitions(): array
    {
        return [
            [
                'name' => 'list_directory',
                'description' => 'List the files and folders in one directory of the repository, with file sizes. Use an empty path for the root. Works for every folder, including ones left out of the file list.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'path' => ['type' => 'string', 'description' => 'Directory path relative to the repository root, e.g. config/sync'],
                ], 'required' => ['path']],
            ],
            [
                'name' => 'find_files',
                'description' => 'Find files by path across the whole repository, including third-party folders and anything missing from the file list. Use * for any characters within one folder or file name and ** for any number of folders, e.g. config/**/user.role.*.yml or **/OrderForm.php. A pattern without a slash matches file names anywhere. A pattern without * matches any path containing the text.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'pattern' => ['type' => 'string'],
                ], 'required' => ['pattern']],
            ],
            [
                'name' => 'search_code',
                'description' => 'Search file contents on the default branch with the code host\'s search. Use it to find where a permission, route, function, class or piece of UI text is defined or used. Returns up to 20 matching files with short excerpts. Exact phrases go in double quotes; path limits the search to a folder. Code search does not index very large files or every file in very large repositories, so no result is not proof that something is absent.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'query' => ['type' => 'string'],
                    'path' => ['type' => 'string', 'description' => 'Optional folder to search in'],
                ], 'required' => ['query']],
            ],
            [
                'name' => 'read_file',
                'description' => 'Read a text file from the repository, with line numbers. Long files come in windows of '.self::READ_WINDOW_LINES.' lines; pass start_line to read further.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'path' => ['type' => 'string'],
                    'start_line' => ['type' => 'integer', 'minimum' => 1],
                ], 'required' => ['path']],
            ],
            [
                'name' => 'search_files',
                'description' => 'Find every line containing some text in one file, or in up to '.self::MAX_SEARCH_FILES.' files matching a find_files pattern, with line numbers. Unlike search_code it reads the files themselves, so it works for very large files such as Drupal config YAML that code search does not index. Matching ignores case. Then use read_file with start_line to read around a match.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'files' => ['type' => 'string', 'description' => 'A file path, or a pattern such as config/sync/views.view.*.yml'],
                    'text' => ['type' => 'string', 'description' => 'Plain text to look for, e.g. Lot Location'],
                ], 'required' => ['files', 'text']],
            ],
            ...(PackageSources::enabled() ? $this->packageDefinitions() : []),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function packageDefinitions(): array
    {
        $package = ['type' => 'string', 'description' => 'Composer package name as composer.lock has it, e.g. drupal/commerce for web/modules/contrib/commerce, drupal/core for web/core, or symfony/http-foundation for vendor/symfony/http-foundation'];

        return [
            [
                'name' => 'find_package_files',
                'description' => 'Find files in a Composer-installed package that is not committed to the repository, such as a Drupal contrib module, at the exact version composer.lock pins. Paths are relative to the package root. Patterns work as in find_files, e.g. **/*.permissions.yml or src/Access/*.php; leave pattern empty to list the package.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'package' => $package,
                    'pattern' => ['type' => 'string'],
                ], 'required' => ['package']],
            ],
            [
                'name' => 'read_package_file',
                'description' => 'Read a text file from a Composer-installed package at the version composer.lock pins, with line numbers, in windows of '.self::READ_WINDOW_LINES.' lines; pass start_line to read further.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'package' => $package,
                    'path' => ['type' => 'string', 'description' => 'Path inside the package, e.g. modules/order/commerce_order.permissions.yml'],
                    'start_line' => ['type' => 'integer', 'minimum' => 1],
                ], 'required' => ['package', 'path']],
            ],
            [
                'name' => 'search_package_files',
                'description' => 'Find every line containing some text across a Composer-installed package at the version composer.lock pins, with paths and line numbers. Matching ignores case. Use files to narrow it to a pattern such as **/*.routing.yml.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'package' => $package,
                    'text' => ['type' => 'string', 'description' => 'Plain text to look for, e.g. reassign'],
                    'files' => ['type' => 'string', 'description' => 'Optional pattern of files to search'],
                ], 'required' => ['package', 'text']],
            ],
        ];
    }

    /**
     * Runs one tool call. Failures come back as an error result for the model, never as an exception.
     *
     * @param  array<string, mixed>  $input
     * @return array{content: string, error: bool}
     */
    public function run(string $name, array $input): array
    {
        try {
            if (! $this->lookIn((string) ($input['repository'] ?? ''), $name === 'search_code' ? '' : (string) ($input['version'] ?? ''))) {
                return $this->error('This task doesn\'t work on a repository called '.$input['repository'].'. Choose one of: '.implode(', ', array_keys($this->readable)).'.');
            }

            return match ($name) {
                'list_directory' => $this->listDirectory((string) ($input['path'] ?? '')),
                'find_files' => $this->findFiles((string) ($input['pattern'] ?? '')),
                'search_code' => $this->searchCode((string) ($input['query'] ?? ''), (string) ($input['path'] ?? '')),
                'read_file' => $this->readFile((string) ($input['path'] ?? ''), max(1, (int) ($input['start_line'] ?? 1))),
                'search_files' => $this->searchFiles((string) ($input['files'] ?? ''), (string) ($input['text'] ?? '')),
                'find_package_files' => $this->packagesOn(fn () => $this->findPackageFiles((string) ($input['package'] ?? ''), (string) ($input['pattern'] ?? ''))),
                'read_package_file' => $this->packagesOn(fn () => $this->readPackageFile((string) ($input['package'] ?? ''), (string) ($input['path'] ?? ''), max(1, (int) ($input['start_line'] ?? 1)))),
                'search_package_files' => $this->packagesOn(fn () => $this->searchPackageFiles((string) ($input['package'] ?? ''), (string) ($input['text'] ?? ''), (string) ($input['files'] ?? ''))),
                default => $this->error("There is no tool called {$name}."),
            };
        } catch (RepositoryUnavailable $e) {
            return $this->error($e->getMessage());
        } catch (RequestException $e) {
            $status = $e->response->status();
            $host = $this->provider->name();

            return $this->error(match (true) {
                $status === 403 || $status === 429 => "{$host} is rate limiting these requests. Wait or carry on with what you have.",
                $status === 422 || $status === 400 => "{$host} could not run that request. Try simpler terms.",
                default => "{$host} returned an error ({$status}).",
            });
        } catch (Throwable $e) {
            Log::warning('Repository tool failed', ['repository_id' => $this->repository->id, 'tool' => $name, 'error' => $e->getMessage()]);

            return $this->error('That lookup failed. Try another way or carry on with what you have.');
        }
    }

    public function filesRead(): int
    {
        return count($this->read);
    }

    /** Short summary of what this reply looked at, for the team to see. */
    public function summary(): ?string
    {
        if ($this->read === [] && $this->searches === 0) {
            return null;
        }

        $parts = [];

        if ($this->read !== []) {
            $shown = array_slice($this->read, 0, 12);
            $more = count($this->read) - count($shown);
            $parts[] = 'Read '.collect($shown)->map(fn ($p) => "`{$p}`")->implode(', ').($more > 0 ? " and {$more} more" : '');
        }

        if ($this->searches > 0) {
            $parts[] = $this->searches === 1 ? 'searched the code once' : "searched the code {$this->searches} times";
        }

        return '_'.ucfirst(implode('; ', $parts)).'._';
    }

    /** @return array{content: string, error: bool} */
    private function listDirectory(string $path): array
    {
        $path = trim(str_replace('\\', '/', $path), " \t\n/");

        if ($path !== '' && RepositoryPaths::clean($path) === null) {
            return $this->error('That path is not available.');
        }

        $entries = $this->provider->directory($this->repository, $path, $this->ref());

        if ($entries === null) {
            return $this->error("{$path} is not a directory on {$this->refName()}.");
        }

        usort($entries, fn ($a, $b) => [$a['type'] !== 'dir', $a['name']] <=> [$b['type'] !== 'dir', $b['name']]);
        $shown = array_slice($entries, 0, self::MAX_LIST_ENTRIES);

        $lines = array_map(fn ($e) => match (true) {
            $e['type'] === 'dir' => "{$e['name']}/",
            $e['size'] === null => $e['name'],
            default => "{$e['name']} ({$e['size']} bytes)",
        }, $shown);

        if (count($entries) > count($shown)) {
            $lines[] = '('.(count($entries) - count($shown)).' more entries not shown; use find_files with a pattern to narrow down)';
        }

        return $this->result(($path === '' ? 'Repository root' : $path.'/').' ('.count($entries)." entries):\n".implode("\n", $lines));
    }

    /** @return array{content: string, error: bool} */
    private function findFiles(string $pattern): array
    {
        $pattern = trim(str_replace('\\', '/', $pattern), " \t\n/");

        if ($pattern === '' || strlen($pattern) > 200) {
            return $this->error('Give a pattern such as **/user.role.*.yml.');
        }

        $tree = $this->tree ??= $this->provider->tree($this->repository, $this->ref());
        $regex = $this->patternRegex($pattern);
        $byName = ! str_contains($pattern, '/');

        $matches = array_values(array_filter($tree['paths'], fn (string $path) => preg_match($regex, $byName ? basename($path) : $path)));
        $shown = array_slice($matches, 0, self::MAX_FIND_RESULTS);

        $lines = [count($matches).' matching '.(count($matches) === 1 ? 'file' : 'files').':', ...$shown];

        if (count($matches) > count($shown)) {
            $lines[] = '('.(count($matches) - count($shown)).' more not shown; narrow the pattern)';
        }

        if ($tree['truncated']) {
            $lines[] = '('.$this->provider->name().' returned only part of this very large repository, so some files may be missing here; use list_directory to browse a folder directly)';
        }

        return $this->result(implode("\n", $lines));
    }

    /** @return array{content: string, error: bool} */
    private function searchCode(string $query, string $path): array
    {
        // Qualifiers that could point the search at another repository the installation can see are removed.
        $query = trim(preg_replace('/(?<!\S)-?(repo|org|user|owner|is|fork|archived):\S*/i', '', $query));
        $query = mb_substr($query, 0, 200);

        if ($query === '') {
            return $this->error('Give some text to search for.');
        }

        $path = trim(str_replace('\\', '/', $path), " \t\n/");

        if ($path !== '') {
            if (RepositoryPaths::clean($path) === null || preg_match('/\s/', $path)) {
                return $this->error('That path is not available.');
            }
            $query .= " path:{$path}";
        }

        $this->searches++;
        $found = $this->provider->searchCode($this->repository, $query);

        if ($found['items'] === []) {
            return $this->result('No matches. Code search does not index every file, and skips very large ones, so try search_files on the files you expect it in.'.$this->searchedElsewhere());
        }

        $lines = ["{$found['total']} matching files".($found['total'] > count($found['items']) ? ', first '.count($found['items']).' shown' : '').':'];

        foreach ($found['items'] as $item) {
            if (RepositoryPaths::isSecret($item['path'])) {
                continue;
            }

            $lines[] = '';
            $lines[] = $item['path'];

            foreach (array_slice($item['fragments'], 0, 2) as $fragment) {
                $lines[] = '    '.str_replace("\n", "\n    ", trim(mb_substr($fragment, 0, 400)));
            }
        }

        return $this->result(implode("\n", $lines).$this->searchedElsewhere());
    }

    /** Without this, a build adding to a pull request took a search of the default branch as proof that the earlier work wasn't there. */
    private function searchedElsewhere(): string
    {
        return $this->ref() === $this->repository->default_branch ? ''
            : "\n\nThis searched only {$this->repository->default_branch}. You are working on {$this->ref()}, so code added or changed there doesn't show here: look for it with find_files, read_file and search_files, which read {$this->ref()}.";
    }

    /** @return array{content: string, error: bool} */
    private function readFile(string $path, int $startLine): array
    {
        $path = RepositoryPaths::clean($path);

        if ($path === null) {
            return $this->error('That file is not available. Files that may hold secrets, such as .env files and keys, are never read.');
        }

        if ($this->bytesRead >= self::REPLY_READ_BUDGET) {
            return $this->error('You have read as much as one reply allows. Answer with what you have, and say what you would check next.');
        }

        $content = $this->provider->fileContent($this->repository, $path, $this->ref());

        if ($content === null) {
            return $this->error("{$path} does not exist on {$this->refName()}. Use find_files to look for it.");
        }

        if (str_contains(substr($content, 0, 8000), "\0")) {
            return $this->error("{$path} is a binary file.");
        }

        return $this->numbered($path, $content, $startLine);
    }

    /**
     * One window of a file with line numbers. Package files carry their package, so the model can't
     * mistake them for files in the repository it may change.
     *
     * @return array{content: string, error: bool}
     */
    private function numbered(string $path, string $content, int $startLine, ?string $package = null): array
    {
        $lines = explode("\n", str_replace("\r\n", "\n", $content));
        $total = count($lines);

        if ($startLine > $total) {
            return $this->error("{$path} has only {$total} lines.");
        }

        $window = [];
        $bytes = 0;
        $last = $startLine - 1;

        foreach (array_slice($lines, $startLine - 1, self::READ_WINDOW_LINES) as $i => $line) {
            $numbered = ($startLine + $i).': '.mb_strcut($line, 0, 1000);
            $bytes += strlen($numbered) + 1;

            if ($bytes > self::MAX_READ_BYTES && $window !== []) {
                break;
            }

            $window[] = $numbered;
            $last = $startLine + $i;
        }

        $this->bytesRead += $bytes;
        $label = $package === null ? $this->labelled($path) : "{$package}:{$path}";

        if (! in_array($label, $this->read, true)) {
            $this->read[] = $label;
        }

        $header = $startLine === 1 && $last === $total
            ? "{$path} ({$total} lines)"
            : "{$path} (lines {$startLine} to {$last} of {$total}".($last < $total ? '; pass start_line '.($last + 1).' to read on' : '').')';
        $version = $this->version === null ? '' : ' version="'.e($this->version).'"';
        $tag = $package === null ? "<file path=\"{$path}\"{$version}>" : "<package_file package=\"{$package}\" path=\"{$path}\">";

        return $this->result($tag."\n".($package === null ? '' : "From {$package}, installed by Composer, not part of this repository\n").$header."\n".implode("\n", $window)."\n".($package === null ? '</file>' : '</package_file>'));
    }

    /** @return array{content: string, error: bool} */
    private function searchFiles(string $pattern, string $text): array
    {
        $pattern = trim(str_replace('\\', '/', $pattern), " \t\n/");
        $text = trim($text);

        if ($pattern === '' || strlen($pattern) > 200) {
            return $this->error('Give a file path or a pattern such as config/sync/views.view.*.yml.');
        }

        if ($text === '' || mb_strlen($text) > 200) {
            return $this->error('Give some text to look for, up to 200 characters.');
        }

        $tree = $this->tree ??= $this->provider->tree($this->repository, $this->ref());
        $wildcard = str_contains($pattern, '*') || str_contains($pattern, '?');

        if (! $wildcard && in_array($pattern, $tree['paths'], true)) {
            $files = [$pattern];
        } else {
            $regex = $this->patternRegex($pattern);
            $byName = ! str_contains($pattern, '/');
            $files = array_values(array_filter($tree['paths'], fn (string $path) => preg_match($regex, $byName ? basename($path) : $path)));
            // A very large repository's file list can be cut short, so a plain path is still tried.
            $files = $files === [] && ! $wildcard ? [$pattern] : $files;
        }

        $files = array_values(array_filter($files, fn (string $path) => RepositoryPaths::clean($path) !== null));

        if ($files === []) {
            return $this->error("No files match {$pattern}. Use find_files to look for them.");
        }

        if (count($files) > self::MAX_SEARCH_FILES) {
            return $this->error(count($files).' files match '.$pattern.'. Narrow the pattern to '.self::MAX_SEARCH_FILES.' files or fewer.');
        }

        if ($this->bytesRead >= self::REPLY_READ_BUDGET) {
            return $this->error('You have read as much as one reply allows. Answer with what you have, and say what you would check next.');
        }

        $this->searches++;
        $out = [];
        $total = 0;
        $missing = [];

        foreach ($files as $path) {
            $content = $this->provider->fileContent($this->repository, $path, $this->ref());

            if ($content === null || str_contains(substr($content, 0, 8000), "\0")) {
                $missing[] = $path;

                continue;
            }

            $lines = explode("\n", str_replace("\r\n", "\n", $content));
            $hits = [];

            foreach ($lines as $i => $line) {
                if (mb_stripos($line, $text) !== false) {
                    $hits[] = '  '.($i + 1).': '.trim(mb_strcut($line, 0, 300));
                }
            }

            if ($hits === []) {
                continue;
            }

            $shown = array_slice($hits, 0, min(self::MAX_MATCHES_PER_FILE, self::MAX_SEARCH_MATCHES - $total));
            $total += count($shown);
            $out[] = "{$path} (".count($hits).' of '.count($lines).' lines match'.(count($hits) > count($shown) ? ', first '.count($shown).' shown' : '').'):';
            array_push($out, ...$shown);

            if (! in_array($this->labelled($path), $this->read, true)) {
                $this->read[] = $this->labelled($path);
            }

            if ($total >= self::MAX_SEARCH_MATCHES) {
                $out[] = '(more matches not shown; search for more specific text)';

                break;
            }
        }

        if ($missing === $files) {
            return $this->error(count($files) === 1 ? "{$files[0]} does not exist on {$this->refName()} or is not a text file." : 'None of those files could be read.');
        }

        $content = $out === []
            ? 'No line contains "'.$text.'" in '.(count($files) === 1 ? $files[0] : count($files).' files').'.'
            : implode("\n", $out);
        $this->bytesRead += strlen($content);

        return $this->result($content);
    }

    /**
     * @param  callable(): array{content: string, error: bool}  $tool
     * @return array{content: string, error: bool}
     */
    private function packagesOn(callable $tool): array
    {
        return PackageSources::enabled() ? $tool() : $this->error('Reading Composer packages is not turned on for this installation.');
    }

    /** @return array{name: string, version: string, url: string}|array{content: string, error: bool} */
    private function lockedPackage(string $name): array
    {
        if (! preg_match('#^[a-z0-9_.-]+/[a-z0-9_.-]+$#i', trim($name))) {
            return $this->error('Give a Composer package name such as drupal/commerce.');
        }

        $this->lock ??= $this->provider->fileContent($this->repository, 'composer.lock', $this->ref()) ?? '';

        if ($this->lock === '') {
            return $this->error("There is no composer.lock at the root of the repository on {$this->refName()}, so the installed versions are unknown.");
        }

        $package = $this->packages->locked($this->lock, $name);

        if (! isset($package['name'])) {
            return $this->error("composer.lock has no package called {$name}.".($package === [] ? '' : ' Similar names: '.implode(', ', $package).'.'));
        }

        if ($package['url'] === null) {
            return $this->error("{$package['name']} {$package['version']} is not downloaded from a host this installation allows, so it can't be read here. It may be a private package.");
        }

        return $package;
    }

    /** @return array{content: string, error: bool} */
    private function findPackageFiles(string $name, string $pattern): array
    {
        $package = $this->lockedPackage($name);

        if (isset($package['error'])) {
            return $package;
        }

        $files = $this->packages->files($package['url']);
        $pattern = trim(str_replace('\\', '/', $pattern), " \t\n/");

        if ($pattern !== '') {
            $regex = $this->patternRegex($pattern);
            $byName = ! str_contains($pattern, '/');
            $files = array_values(array_filter($files, fn (string $path) => preg_match($regex, $byName ? basename($path) : $path)));
        }

        $shown = array_slice($files, 0, self::MAX_FIND_RESULTS);
        $lines = ["{$package['name']} {$package['version']}: ".count($files).' matching '.(count($files) === 1 ? 'file' : 'files').':', ...$shown];

        if (count($files) > count($shown)) {
            $lines[] = '('.(count($files) - count($shown)).' more not shown; narrow the pattern)';
        }

        return $this->result(implode("\n", $lines));
    }

    /** @return array{content: string, error: bool} */
    private function readPackageFile(string $name, string $path, int $startLine): array
    {
        $package = $this->lockedPackage($name);

        if (isset($package['error'])) {
            return $package;
        }

        $path = RepositoryPaths::clean($path);

        if ($path === null) {
            return $this->error('That file is not available.');
        }

        if ($this->bytesRead >= self::REPLY_READ_BUDGET) {
            return $this->error('You have read as much as one reply allows. Answer with what you have, and say what you would check next.');
        }

        $content = $this->packages->read($package['url'], $path);

        if ($content === null) {
            return $this->error("{$package['name']} {$package['version']} has no file {$path}, or it is too large. Use find_package_files to look for it.");
        }

        if (str_contains(substr($content, 0, 8000), "\0")) {
            return $this->error("{$path} is a binary file.");
        }

        return $this->numbered($path, $content, $startLine, "{$package['name']} {$package['version']}");
    }

    /** @return array{content: string, error: bool} */
    private function searchPackageFiles(string $name, string $text, string $pattern): array
    {
        $package = $this->lockedPackage($name);

        if (isset($package['error'])) {
            return $package;
        }

        $text = trim($text);

        if ($text === '' || mb_strlen($text) > 200) {
            return $this->error('Give some text to look for, up to 200 characters.');
        }

        if ($this->bytesRead >= self::REPLY_READ_BUDGET) {
            return $this->error('You have read as much as one reply allows. Answer with what you have, and say what you would check next.');
        }

        $files = $this->packages->files($package['url']);
        $pattern = trim(str_replace('\\', '/', $pattern), " \t\n/");

        if ($pattern !== '') {
            $regex = $this->patternRegex($pattern);
            $byName = ! str_contains($pattern, '/');
            $files = array_values(array_filter($files, fn (string $path) => preg_match($regex, $byName ? basename($path) : $path)));
        }

        if (count($files) > self::MAX_PACKAGE_SEARCH_FILES) {
            return $this->error(count($files).' files to search in '.$package['name'].'. Narrow it with files, such as **/*.php or modules/order/**.');
        }

        $this->searches++;
        $out = [];
        $total = 0;

        foreach ($files as $path) {
            $content = $this->packages->read($package['url'], $path);

            if ($content === null || str_contains(substr($content, 0, 8000), "\0")) {
                continue;
            }

            foreach (explode("\n", str_replace("\r\n", "\n", $content)) as $i => $line) {
                if (mb_stripos($line, $text) !== false) {
                    $out[] = "{$path}:".($i + 1).': '.trim(mb_strcut($line, 0, 300));

                    if (++$total >= self::MAX_SEARCH_MATCHES) {
                        $out[] = '(more matches not shown; search for more specific text or narrow files)';

                        break 2;
                    }
                }
            }
        }

        $content = $out === []
            ? "No line contains \"{$text}\" in ".count($files)." files of {$package['name']} {$package['version']}."
            : "{$package['name']} {$package['version']}:\n".implode("\n", $out);
        $this->bytesRead += strlen($content);

        return $this->result($content);
    }

    private function patternRegex(string $pattern): string
    {
        if (! str_contains($pattern, '*') && ! str_contains($pattern, '?')) {
            return '#'.preg_quote($pattern, '#').'#i';
        }

        $regex = strtr(preg_quote($pattern, '#'), [
            '\*\*/' => '(?:.*/)?',
            '\*\*' => '.*',
            '\*' => '[^/]*',
            '\?' => '[^/]',
        ]);

        return '#^'.$regex.'$#i';
    }

    /** So the team, and the agent, can tell a file on another pull request from the task's own copy. */
    private function labelled(string $path): string
    {
        return $this->version === null ? $path : "{$path} ({$this->version})";
    }

    private function refName(): string
    {
        return $this->version ?? $this->ref();
    }

    private function ref(): string
    {
        return $this->ref ?? $this->repository->default_branch;
    }

    /** @return array{content: string, error: bool} */
    private function result(string $content): array
    {
        return ['content' => $content, 'error' => false];
    }

    /** @return array{content: string, error: bool} */
    private function error(string $message): array
    {
        return ['content' => $message, 'error' => true];
    }
}
