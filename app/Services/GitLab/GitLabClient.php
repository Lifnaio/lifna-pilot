<?php

namespace App\Services\GitLab;

use App\Models\GitLabConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Talks to a GitLab instance's REST API with one person's personal access token, so GitLab's
 * own permissions for that person decide what Pilot can see. Only hosts the operator listed in
 * config are ever called, and redirects are never followed: git.drupalcode.org answers blocked
 * endpoints with a redirect, and following one could leave the allowed host.
 */
class GitLabClient
{
    // Caps tree walks so one huge repository can't hold a request open; Drupal modules are far smaller.
    private const MAX_TREE_PAGES = 50;

    /** @return list<string> */
    public function hosts(): array
    {
        return array_values(array_filter(array_map(
            fn ($host) => strtolower(trim((string) $host)),
            (array) config('pilot.gitlab.hosts', []),
        )));
    }

    public function allowsHost(string $host): bool
    {
        return in_array(strtolower($host), $this->hosts(), true);
    }

    /**
     * Checks a token before it is saved.
     *
     * @return array{id: int, username: string, scopes: list<string>|null, expires_at: ?string}
     */
    public function verify(string $host, #[\SensitiveParameter] string $token): array
    {
        $user = $this->api($host, $token)->get('/user');

        if (in_array($user->status(), [401, 403], true)) {
            throw new GitLabTokenRejected('GitLab rejected that token.');
        }

        $user->throw();

        // Not every instance exposes this endpoint, so a token is only refused here when GitLab says
        // plainly that it can't read the API.
        $self = $this->api($host, $token)->get('/personal_access_tokens/self');
        $scopes = $self->successful() ? array_values(array_map('strval', (array) $self->json('scopes', []))) : null;

        if ($scopes !== null && array_intersect($scopes, ['api', 'read_api']) === []) {
            throw new GitLabTokenRejected('That token can\'t read the GitLab API. Create one with the read_api or api scope.');
        }

        return [
            'id' => (int) $user->json('id'),
            'username' => (string) $user->json('username'),
            'scopes' => $scopes,
            'expires_at' => $self->successful() ? $self->json('expires_at') : null,
        ];
    }

    /**
     * Projects the person can push to (Developer or above), most recently active first. Issue forks
     * on git.drupalcode.org live under issue/ and are left out: they belong to one issue, not a module.
     *
     * @return list<array{id: int, full_name: string, default_branch: string, private: bool}>
     */
    public function projects(GitLabConnection $connection): array
    {
        $projects = [];

        for ($page = 1; $page <= 3; $page++) {
            $batch = $this->for($connection)->get('/projects', [
                'membership' => 'true', 'min_access_level' => 30, 'simple' => 'true', 'archived' => 'false',
                'order_by' => 'last_activity_at', 'per_page' => 100, 'page' => $page,
            ])->throw()->json();

            foreach ($batch as $project) {
                if (str_starts_with((string) $project['path_with_namespace'], 'issue/') || empty($project['default_branch'])) {
                    continue;
                }

                $projects[] = $this->summary($project);
            }

            if (count($batch) < 100) {
                break;
            }
        }

        return $projects;
    }

    /** @return array{id: int, full_name: string, default_branch: string, private: bool}|null */
    public function project(GitLabConnection $connection, int $projectId): ?array
    {
        $response = $this->for($connection)->get("/projects/{$projectId}");

        if ($response->status() === 404) {
            return null;
        }

        $project = $response->throw()->json();

        return empty($project['default_branch']) ? null : $this->summary($project);
    }

    /** @return array{paths: list<string>, truncated: bool} */
    public function tree(GitLabConnection $connection, int $projectId, string $ref): array
    {
        $paths = [];

        for ($page = 1; $page <= self::MAX_TREE_PAGES; $page++) {
            $response = $this->for($connection)
                ->get("/projects/{$projectId}/repository/tree", ['ref' => $ref, 'recursive' => 'true', 'per_page' => 100, 'page' => $page])
                ->throw();

            foreach ($response->json() as $entry) {
                if ($entry['type'] === 'blob') {
                    $paths[] = (string) $entry['path'];
                }
            }

            if (! $this->hasNextPage($response)) {
                return ['paths' => $paths, 'truncated' => false];
            }
        }

        return ['paths' => $paths, 'truncated' => true];
    }

    /**
     * One directory's entries. GitLab doesn't report sizes here, so size is null. Null when the path
     * doesn't exist or is a file.
     *
     * @return list<array{name: string, type: string, size: ?int}>|null
     */
    public function directory(GitLabConnection $connection, int $projectId, string $path, string $ref): ?array
    {
        $entries = [];

        for ($page = 1; $page <= 10; $page++) {
            $response = $this->for($connection)
                ->get("/projects/{$projectId}/repository/tree", array_filter(['ref' => $ref, 'path' => $path, 'per_page' => 100, 'page' => $page]));

            if ($response->status() === 404) {
                return null;
            }

            foreach ($response->throw()->json() as $entry) {
                $entries[] = [
                    'name' => (string) $entry['name'],
                    'type' => match ($entry['type']) {
                        'tree' => 'dir',
                        'commit' => 'submodule',
                        default => 'file',
                    },
                    'size' => null,
                ];
            }

            if (! $this->hasNextPage($response)) {
                break;
            }
        }

        // GitLab answers a file's path with an empty list rather than an error.
        return $entries === [] && $path !== '' ? null : $entries;
    }

    public function fileContent(GitLabConnection $connection, int $projectId, string $path, string $ref): ?string
    {
        $response = $this->for($connection)
            ->get("/projects/{$projectId}/repository/files/".rawurlencode($path).'/raw', ['ref' => $ref]);

        if ($response->status() === 404) {
            return null;
        }

        return $response->throw()->body();
    }

    public function readme(GitLabConnection $connection, int $projectId, string $ref): ?string
    {
        $root = $this->directory($connection, $projectId, '', $ref) ?? [];
        $readme = collect($root)
            ->where('type', 'file')
            ->pluck('name')
            ->sortBy(fn (string $name) => [strlen($name), $name])
            ->first(fn (string $name) => (bool) preg_match('/^readme(\.(md|txt|markdown|rst))?$/i', $name));

        return $readme ? $this->fileContent($connection, $projectId, $readme, $ref) : null;
    }

    /**
     * GitLab's basic search within one project's default branch.
     *
     * @return array{total: int, items: list<array{path: string, fragments: list<string>}>}
     */
    public function searchCode(GitLabConnection $connection, int $projectId, string $query): array
    {
        $response = $this->for($connection)
            ->get("/projects/{$projectId}/search", ['scope' => 'blobs', 'search' => $query, 'per_page' => 20])
            ->throw();

        $items = collect($response->json())
            ->groupBy(fn (array $blob) => (string) $blob['path'])
            ->map(fn ($blobs, string $path) => [
                'path' => $path,
                'fragments' => $blobs->pluck('data')->map(fn ($data) => (string) $data)->values()->all(),
            ])
            ->values()
            ->all();

        return ['total' => (int) ($response->header('X-Total') ?: count($items)), 'items' => $items];
    }

    /**
     * Open issues, most recently updated first. $labels must all be present; $assignee is a GitLab username.
     *
     * @param  list<string>  $labels
     * @return array{issues: list<array{number: int, title: string, url: string, author: string, labels: list<string>, assignees: list<string>, comments: int, updated_at: string}>, more: bool}
     */
    public function openIssues(GitLabConnection $connection, int $projectId, array $labels = [], ?string $assignee = null, ?string $search = null): array
    {
        $response = $this->for($connection)->get("/projects/{$projectId}/issues", array_filter([
            'state' => 'opened', 'order_by' => 'updated_at', 'sort' => 'desc', 'per_page' => 50,
            'labels' => $labels === [] ? null : implode(',', $labels),
            'assignee_username' => $assignee,
            'search' => $search,
        ]))->throw();

        return [
            'issues' => array_map(fn (array $issue) => $this->issueSummary($issue), $response->json()),
            'more' => $this->hasNextPage($response),
        ];
    }

    /** @return array{number: int, title: string, body: string, state: string, url: string, author: string, labels: list<string>, assignees: list<string>, comments: int, updated_at: string}|null */
    public function issue(GitLabConnection $connection, int $projectId, int $iid): ?array
    {
        $response = $this->for($connection)->get("/projects/{$projectId}/issues/{$iid}");

        if ($response->status() === 404) {
            return null;
        }

        $issue = $response->throw()->json();

        return [...$this->issueSummary($issue), 'body' => (string) ($issue['description'] ?? ''), 'state' => (string) ($issue['state'] ?? 'opened')];
    }

    /** @return array{number: int, url: string} */
    public function createIssue(GitLabConnection $connection, int $projectId, string $title, string $description): array
    {
        $response = $this->for($connection)->post("/projects/{$projectId}/issues", ['title' => $title, 'description' => $description]);

        // A redirect means the host blocks this call; it must fail rather than read as success.
        if (! $response->successful()) {
            throw new RequestException($response);
        }

        return ['number' => (int) $response->json('iid'), 'url' => (string) $response->json('web_url')];
    }

    /** The commit a branch points at, or null when the branch doesn't exist. */
    public function branchHead(GitLabConnection $connection, int $projectId, string $branch): ?string
    {
        $response = $this->for($connection)->get("/projects/{$projectId}/repository/branches/".rawurlencode($branch));

        if ($response->status() === 404) {
            return null;
        }

        if (! $response->successful()) {
            throw new RequestException($response);
        }

        return (string) $response->json('commit.id');
    }

    public function isBranchProtected(GitLabConnection $connection, int $projectId, string $branch): bool
    {
        return (bool) $this->answered($this->for($connection)->get("/projects/{$projectId}/repository/branches/".rawurlencode($branch)))->json('protected');
    }

    /**
     * Commits whole files in one commit through GitLab's commits API, so nothing is cloned or pushed.
     * With $startSha the branch is created from that commit; without it the commit goes on top of the
     * existing branch. Paths in $create are new files; the rest replace existing ones, or delete them
     * where the contents are null.
     *
     * @param  array<string, ?string>  $files
     * @param  list<string>  $create
     */
    public function commit(GitLabConnection $connection, int $projectId, string $branch, ?string $startSha, array $files, array $create, string $message): Response
    {
        $actions = [];
        foreach ($files as $path => $content) {
            $actions[] = $content === null
                ? ['action' => 'delete', 'file_path' => $path]
                : ['action' => in_array($path, $create, true) ? 'create' : 'update', 'file_path' => $path, 'content' => $content];
        }

        return $this->for($connection)->post("/projects/{$projectId}/repository/commits", array_filter([
            'branch' => $branch,
            'start_sha' => $startSha,
            'commit_message' => $message,
            'actions' => $actions,
        ], fn ($value) => $value !== null));
    }

    /**
     * GitLab marks a merge request as a draft by its title, so a draft gets the "Draft:" prefix.
     *
     * @return array{number: int, url: string}
     */
    public function openMergeRequest(GitLabConnection $connection, int $projectId, string $source, string $target, string $title, string $description, bool $draft): array
    {
        $response = $this->for($connection)->post("/projects/{$projectId}/merge_requests", [
            'source_branch' => $source,
            'target_branch' => $target,
            'title' => ($draft ? 'Draft: ' : '').$title,
            'description' => $description,
        ]);

        // A redirect means the host blocks this call; it must fail rather than read as success.
        if (! $response->successful()) {
            throw new RequestException($response);
        }

        $mergeRequest = $response->json();

        return ['number' => (int) $mergeRequest['iid'], 'url' => (string) $mergeRequest['web_url'], 'draft' => (bool) ($mergeRequest['draft'] ?? $draft)];
    }

    /** @return array{state: string, merged_at: ?string, merged_by: ?string, draft: bool, head_sha: ?string, mergeable: ?bool, checks_failed: bool}|null */
    public function mergeRequest(GitLabConnection $connection, int $projectId, int $iid): ?array
    {
        $response = $this->for($connection)->get("/projects/{$projectId}/merge_requests/{$iid}");

        if ($response->status() === 404) {
            return null;
        }

        $mergeRequest = $response->throw()->json();

        return [
            'state' => (string) $mergeRequest['state'],
            'merged_at' => $mergeRequest['merged_at'] ?? null,
            'merged_by' => $mergeRequest['merged_by']['username'] ?? $mergeRequest['merge_user']['username'] ?? null,
            'draft' => (bool) ($mergeRequest['draft'] ?? $mergeRequest['work_in_progress'] ?? false),
            'head_sha' => $mergeRequest['sha'] ?? null,
            // False only when GitLab knows of conflicts; it works them out after each push.
            'mergeable' => ($mergeRequest['has_conflicts'] ?? false) ? false : null,
            // Only a pipeline for the commit at the head says anything about it.
            'checks_failed' => ($mergeRequest['head_pipeline']['status'] ?? null) === 'failed' && ($mergeRequest['head_pipeline']['sha'] ?? null) === ($mergeRequest['sha'] ?? null),
        ];
    }

    /**
     * A merge request as someone reading it sees it, whoever opened it.
     *
     * @return array{number: int, title: string, body: string, author: string, state: string, draft: bool, head_ref: string, head_sha: string, base_ref: string, fork: bool, url: string}|null
     */
    public function mergeRequestDetails(GitLabConnection $connection, int $projectId, int $iid): ?array
    {
        $response = $this->for($connection)->get("/projects/{$projectId}/merge_requests/{$iid}");

        if ($response->status() === 404) {
            return null;
        }

        $mergeRequest = $this->answered($response)->json();

        return [
            'number' => $iid,
            'title' => (string) ($mergeRequest['title'] ?? ''),
            'body' => (string) ($mergeRequest['description'] ?? ''),
            'author' => (string) ($mergeRequest['author']['username'] ?? 'unknown'),
            'state' => $mergeRequest['state'] === 'opened' ? 'open' : (string) $mergeRequest['state'],
            'draft' => (bool) ($mergeRequest['draft'] ?? false),
            'head_ref' => (string) $mergeRequest['source_branch'],
            'head_sha' => (string) $mergeRequest['sha'],
            'base_ref' => (string) $mergeRequest['target_branch'],
            'url' => (string) ($mergeRequest['web_url'] ?? ''),
            'fork' => (int) ($mergeRequest['source_project_id'] ?? 0) !== $projectId,
        ];
    }

    /** @return list<array{path: string, previous: ?string, status: string, additions: int, deletions: int, patch: ?string}> */
    public function mergeRequestFiles(GitLabConnection $connection, int $projectId, int $iid): array
    {
        return array_map(function (array $file) {
            $patch = (string) ($file['diff'] ?? '');

            return [
                'path' => (string) $file['new_path'],
                'previous' => ($file['renamed_file'] ?? false) ? (string) $file['old_path'] : null,
                'status' => match (true) {
                    (bool) ($file['new_file'] ?? false) => 'added',
                    (bool) ($file['deleted_file'] ?? false) => 'removed',
                    (bool) ($file['renamed_file'] ?? false) => 'renamed',
                    default => 'modified',
                },
                'additions' => (int) preg_match_all('/^\+/m', $patch),
                'deletions' => (int) preg_match_all('/^-/m', $patch),
                // GitLab leaves the diff empty for binary files and ones it finds too large.
                'patch' => $patch === '' ? null : $patch,
            ];
        }, $this->pages($connection, "/projects/{$projectId}/merge_requests/{$iid}/diffs"));
    }

    /**
     * What people wrote on a merge request, oldest first, without the notes GitLab writes itself.
     *
     * @return list<array{author: string, author_id: int, bot: bool, body: string, path: ?string, line: ?int}>
     */
    public function mergeRequestNotes(GitLabConnection $connection, int $projectId, int $iid): array
    {
        return collect($this->pages($connection, "/projects/{$projectId}/merge_requests/{$iid}/notes", ['sort' => 'asc', 'order_by' => 'created_at']))
            ->reject(fn (array $note) => (bool) ($note['system'] ?? false))
            ->map(fn (array $note) => [
                'author' => (string) ($note['author']['username'] ?? 'unknown'),
                'author_id' => (int) ($note['author']['id'] ?? 0),
                // GitLab names the accounts behind project and group access tokens this way.
                'bot' => (bool) ($note['author']['bot'] ?? false) || (bool) preg_match('/^(project|group)_\d+_bot/', (string) ($note['author']['username'] ?? '')),
                'body' => (string) ($note['body'] ?? ''),
                'path' => $note['position']['new_path'] ?? null,
                'line' => $note['position']['new_line'] ?? $note['position']['old_line'] ?? null,
            ])->values()->all();
    }

    /** Whether someone may change a project's code: a Developer or above, directly or through a group. */
    public function isDeveloper(GitLabConnection $connection, int $projectId, int $userId): bool
    {
        $response = $this->for($connection)->get("/projects/{$projectId}/members/all/{$userId}");

        return $response->successful() && (int) $response->json('access_level') >= 30;
    }

    /** @return list<array<string, mixed>> at most 1,000 */
    private function pages(GitLabConnection $connection, string $path, array $query = []): array
    {
        $items = [];

        for ($page = 1; $page <= 10; $page++) {
            $response = $this->answered($this->for($connection)->get($path, [...$query, 'per_page' => 100, 'page' => $page]));
            array_push($items, ...$response->json());

            if (! $this->hasNextPage($response)) {
                break;
            }
        }

        return $items;
    }

    /** A redirect means the host blocks this call; it must fail rather than read as an empty answer. */
    private function answered(Response $response): Response
    {
        return $response->successful() ? $response : throw new RequestException($response);
    }

    /**
     * What GitLab lets the token's owner do in a project, asked as that person (A49): 'admin'
     * (Maintainer or Owner), 'write' (Developer), 'read', or null when GitLab doesn't show them the
     * project or they are a Guest of a private one, who can't read its code.
     *
     * @throws RequestException|ConnectionException when GitLab can't be asked, which is not a refusal
     */
    public function access(GitLabConnection $connection, int $projectId): ?string
    {
        $response = $this->for($connection)->get("/projects/{$projectId}");

        // A revoked or expired token proves nothing about who is asking any more.
        if (in_array($response->status(), [401, 403, 404], true)) {
            return null;
        }

        $project = $response->throw()->json();
        $level = max((int) ($project['permissions']['project_access']['access_level'] ?? 0), (int) ($project['permissions']['group_access']['access_level'] ?? 0));

        if ($level >= 40) {
            return 'admin';
        }

        if ($level >= 30) {
            return 'write';
        }

        // Reporter and above read the code of a private project; anyone GitLab shows a public or internal one to can read it.
        return $level >= 20 || ($project['visibility'] ?? 'private') !== 'private' ? 'read' : null;
    }

    /** @return array{number: int, title: string, url: string, author: string, labels: list<string>, assignees: list<string>, comments: int, updated_at: string} */
    private function issueSummary(array $issue): array
    {
        return [
            'number' => (int) $issue['iid'],
            'title' => (string) $issue['title'],
            'url' => (string) $issue['web_url'],
            'author' => (string) ($issue['author']['username'] ?? 'unknown'),
            'labels' => array_values(array_map('strval', $issue['labels'] ?? [])),
            'assignees' => collect($issue['assignees'] ?? [])->map(fn ($user) => (string) ($user['username'] ?? ''))->filter()->values()->all(),
            'comments' => (int) ($issue['user_notes_count'] ?? 0),
            'updated_at' => (string) ($issue['updated_at'] ?? ''),
        ];
    }

    /** @return array{id: int, full_name: string, default_branch: string, private: bool} */
    private function summary(array $project): array
    {
        return [
            'id' => (int) $project['id'],
            'full_name' => (string) $project['path_with_namespace'],
            'default_branch' => (string) $project['default_branch'],
            // The simple listing leaves visibility out; anything not shown as public is treated as private.
            'private' => ($project['visibility'] ?? 'private') !== 'public',
        ];
    }

    private function hasNextPage(Response $response): bool
    {
        return filled($response->header('X-Next-Page'));
    }

    private function for(GitLabConnection $connection): PendingRequest
    {
        return $this->api($connection->host, $connection->token);
    }

    private function api(string $host, #[\SensitiveParameter] string $token): PendingRequest
    {
        if (! $this->allowsHost($host)) {
            throw new GitLabHostNotAllowed("{$host} is not a GitLab host this Pilot is set up to use.");
        }

        return Http::baseUrl("https://{$host}/api/v4")
            ->acceptJson()
            ->withHeaders(['PRIVATE-TOKEN' => $token])
            ->withOptions(['allow_redirects' => false])
            ->timeout(20);
    }
}
