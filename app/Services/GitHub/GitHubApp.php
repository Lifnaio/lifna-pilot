<?php

namespace App\Services\GitHub;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Talks to GitHub as this Pilot installation's GitHub App. Installation tokens are
 * short-lived and fetched per call; they are never stored or logged.
 */
class GitHubApp
{
    private const ALERT_PAGES = 20;

    public function isConfigured(): bool
    {
        return filled(config('services.github.app_id'))
            && filled(config('services.github.app_slug'))
            && filled(config('services.github.client_id'))
            && filled(config('services.github.client_secret'))
            && filled(config('services.github.private_key'));
    }

    public function installUrl(string $state): string
    {
        return $this->webUrl('/apps/'.rawurlencode(config('services.github.app_slug')).'/installations/new?'.http_build_query(['state' => $state]));
    }

    public function authorizeUrl(string $redirectUri, string $state, string $codeChallenge): string
    {
        return $this->webUrl('/login/oauth/authorize?'.http_build_query([
            'client_id' => config('services.github.client_id'),
            'redirect_uri' => $redirectUri,
            'state' => $state,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
        ]));
    }

    public function exchangeCode(string $code, string $redirectUri, string $codeVerifier): string
    {
        $response = Http::acceptJson()->asForm()->post($this->webUrl('/login/oauth/access_token'), [
            'client_id' => config('services.github.client_id'),
            'client_secret' => config('services.github.client_secret'),
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'code_verifier' => $codeVerifier,
        ])->throw();

        $token = $response->json('access_token');

        if (! is_string($token) || $token === '') {
            throw new RuntimeException('GitHub did not return a user access token.');
        }

        return $token;
    }

    /**
     * The GitHub account a user access token belongs to.
     *
     * @return array{id: int, login: string}
     */
    public function authenticatedUser(string $userToken): array
    {
        $user = $this->api()->withToken($userToken)->get('/user')->throw()->json();

        if (! is_array($user) || ! is_int($user['id'] ?? null) || ! is_string($user['login'] ?? null)) {
            throw new RuntimeException('GitHub did not say which account signed in.');
        }

        return ['id' => $user['id'], 'login' => $user['login']];
    }

    /**
     * Installations of this App that the signed-in GitHub user can administer.
     *
     * @return list<array{id: int, account_id: int, account_login: string, account_type: string}>
     */
    public function userInstallations(string $userToken): array
    {
        $installations = $this->paginate(
            $this->api()->withToken($userToken),
            '/user/installations',
            'installations',
        );

        return array_map(fn (array $i) => [
            'id' => (int) $i['id'],
            'account_id' => (int) $i['account']['id'],
            'account_login' => (string) $i['account']['login'],
            'account_type' => (string) $i['account']['type'],
        ], $installations);
    }

    /**
     * Whether the signed-in GitHub user administers the account an installation belongs to:
     * the account itself for a personal installation, an active org admin otherwise.
     *
     * @param  array{account_id: int, account_login: string, account_type: string}  $installation
     */
    public function userAdministers(string $userToken, array $installation): bool
    {
        $api = $this->api()->withToken($userToken);

        if ($installation['account_type'] === 'User') {
            return (int) $api->get('/user')->throw()->json('id') === $installation['account_id'];
        }

        $membership = $api->get('/user/memberships/orgs/'.rawurlencode($installation['account_login']));

        if ($membership->notFound()) {
            return false;
        }

        $membership->throw();

        return $membership->json('state') === 'active' && $membership->json('role') === 'admin';
    }

    /** @return list<array{id: int, full_name: string, default_branch: string, private: bool}> */
    public function installationRepositories(int $installationId): array
    {
        $repositories = $this->paginate(
            $this->api()->withToken($this->installationToken($installationId)),
            '/installation/repositories',
            'repositories',
        );

        return array_map(fn (array $r) => [
            'id' => (int) $r['id'],
            'full_name' => (string) $r['full_name'],
            'default_branch' => (string) ($r['default_branch'] ?? 'main'),
            'private' => (bool) $r['private'],
        ], $repositories);
    }

    /** The installation that covers one repository, or null when the App isn't installed on it. */
    public function repositoryInstallation(string $fullName): ?int
    {
        $response = $this->api()->withToken($this->jwt())->get("/repos/{$fullName}/installation");

        return $response->notFound() ? null : (int) $response->throw()->json('id');
    }

    /** @return array{paths: list<string>, truncated: bool} */
    public function repositoryTree(int $installationId, string $fullName, string $branch): array
    {
        $response = $this->api()->withToken($this->installationToken($installationId))
            ->get("/repos/{$fullName}/git/trees/".rawurlencode($branch), ['recursive' => 1])
            ->throw();

        $paths = collect($response->json('tree', []))
            ->where('type', 'blob')
            ->pluck('path')
            ->map(fn ($path) => (string) $path)
            ->values()
            ->all();

        return ['paths' => $paths, 'truncated' => (bool) $response->json('truncated')];
    }

    public function readme(int $installationId, string $fullName): ?string
    {
        $response = $this->api()->withToken($this->installationToken($installationId))
            ->withHeaders(['Accept' => 'application/vnd.github.raw+json'])
            ->get("/repos/{$fullName}/readme");

        if ($response->status() === 404) {
            return null;
        }

        return $response->throw()->body();
    }

    /**
     * Open issues, most recently updated first. GitHub lists pull requests as issues too, so those are dropped.
     *
     * $assignee is a GitHub login, or "none" for unassigned issues; null means anyone's.
     *
     * @return array{issues: list<array{number: int, title: string, url: string, author: string, labels: list<string>, assignees: list<string>, comments: int, updated_at: string}>, more: bool}
     */
    public function openIssues(int $installationId, string $fullName, int $page = 1, ?string $assignee = null, ?string $label = null): array
    {
        $batch = $this->repo($installationId)
            ->get("/repos/{$fullName}/issues", array_filter(['state' => 'open', 'sort' => 'updated', 'per_page' => 50, 'page' => $page, 'assignee' => $assignee, 'labels' => $label]))
            ->throw()
            ->json();

        $issues = collect($batch)
            ->reject(fn (array $issue) => isset($issue['pull_request']))
            ->map(fn (array $issue) => $this->issueSummary($issue))
            ->values()
            ->all();

        return ['issues' => $issues, 'more' => count($batch) === 50];
    }

    /**
     * Open issues in one repository whose title or body has every word typed, through GitHub's issue search.
     *
     * @param  list<string>  $labels
     * @return array{issues: list<array{number: int, title: string, url: string, author: string, labels: list<string>, assignees: list<string>, comments: int, updated_at: string}>, more: bool}
     */
    public function searchIssues(int $installationId, string $fullName, string $text, ?string $assignee = null, array $labels = []): array
    {
        // Each word is quoted, and quotes and colons are dropped, so typed text can't add a qualifier such as repo: or OR.
        $words = array_filter(preg_split('/\s+/', str_replace(['"', '\\', ':'], ' ', $text)) ?: [], fn ($word) => $word !== '');
        $query = implode(' ', [
            "repo:{$fullName}", 'is:issue', 'is:open', 'in:title,body',
            ...($assignee ? ["assignee:{$assignee}"] : []),
            ...array_map(fn ($label) => 'label:"'.str_replace(['"', '\\'], '', $label).'"', $labels),
            ...array_map(fn ($word) => "\"{$word}\"", $words),
        ]);

        $response = $this->repo($installationId)
            ->get('/search/issues', ['q' => $query, 'sort' => 'updated', 'order' => 'desc', 'per_page' => 50])
            ->throw();

        return [
            'issues' => collect($response->json('items', []))->map(fn (array $issue) => $this->issueSummary($issue))->values()->all(),
            'more' => (int) $response->json('total_count', 0) > 50,
        ];
    }

    /** @return array{number: int, title: string, body: string, state: string, url: string, author: string, labels: list<string>, assignees: list<string>, comments: int, updated_at: string}|null */
    public function issue(int $installationId, string $fullName, int $number): ?array
    {
        $response = $this->repo($installationId)->get("/repos/{$fullName}/issues/{$number}");

        if ($response->status() === 404 || $response->status() === 410) {
            return null;
        }

        $issue = $response->throw()->json();

        if (isset($issue['pull_request'])) {
            return null;
        }

        return [...$this->issueSummary($issue), 'body' => (string) ($issue['body'] ?? ''), 'state' => (string) ($issue['state'] ?? 'open')];
    }

    public function fileContent(int $installationId, string $fullName, string $path, string $ref): ?string
    {
        $response = $this->repo($installationId)
            ->withHeaders(['Accept' => 'application/vnd.github.raw+json'])
            ->get("/repos/{$fullName}/contents/".implode('/', array_map('rawurlencode', explode('/', $path))), ['ref' => $ref]);

        if ($response->status() === 404) {
            return null;
        }

        return $response->throw()->body();
    }

    /**
     * One directory's entries, straight from the contents API, so it stays complete when the
     * recursive tree is too large for GitHub to return in full. Null when the path doesn't exist
     * or is a file.
     *
     * @return list<array{name: string, type: string, size: int}>|null
     */
    public function directory(int $installationId, string $fullName, string $path, string $ref): ?array
    {
        $response = $this->repo($installationId)
            ->get("/repos/{$fullName}/contents/".implode('/', array_map('rawurlencode', explode('/', $path))), ['ref' => $ref]);

        if ($response->status() === 404) {
            return null;
        }

        $entries = $response->throw()->json();

        if (! array_is_list($entries)) {
            return null;
        }

        return array_map(fn (array $entry) => [
            'name' => (string) $entry['name'],
            'type' => (string) $entry['type'],
            'size' => (int) ($entry['size'] ?? 0),
        ], $entries);
    }

    /**
     * GitHub code search within one repository (default branch only).
     *
     * @return array{total: int, items: list<array{path: string, fragments: list<string>}>}
     */
    public function searchCode(int $installationId, string $fullName, string $query): array
    {
        $response = $this->repo($installationId)
            ->withHeaders(['Accept' => 'application/vnd.github.text-match+json'])
            ->get('/search/code', ['q' => "{$query} repo:{$fullName}", 'per_page' => 20])
            ->throw();

        return [
            'total' => (int) $response->json('total_count', 0),
            'items' => collect($response->json('items', []))->map(fn (array $item) => [
                'path' => (string) $item['path'],
                'fragments' => collect($item['text_matches'] ?? [])->pluck('fragment')->map(fn ($f) => (string) $f)->values()->all(),
            ])->values()->all(),
        ];
    }

    public function branchHead(int $installationId, string $fullName, string $branch): string
    {
        return (string) $this->repo($installationId)
            ->get("/repos/{$fullName}/git/ref/heads/".rawurlencode($branch))
            ->throw()
            ->json('object.sha');
    }

    public function isBranchProtected(int $installationId, string $fullName, string $branch): bool
    {
        return (bool) $this->repo($installationId)->get("/repos/{$fullName}/branches/".rawurlencode($branch))->throw()->json('protected');
    }

    /**
     * Commits files on top of $baseSha as one commit on a new branch, using the Git Data API so no
     * checkout is needed.
     *
     * @param  array<string, ?string>  $files  path => full new contents, or null to delete it
     */
    public function commitToNewBranch(int $installationId, string $fullName, string $baseSha, string $branch, array $files, string $message): string
    {
        $api = $this->repo($installationId);
        $baseTree = $api->get("/repos/{$fullName}/git/commits/{$baseSha}")->throw()->json('tree.sha');

        $tree = $api->post("/repos/{$fullName}/git/trees", [
            'base_tree' => $baseTree,
            'tree' => $this->treeOf($files),
        ])->throw()->json('sha');

        $commit = $api->post("/repos/{$fullName}/git/commits", [
            'message' => $message, 'tree' => $tree, 'parents' => [$baseSha],
        ])->throw()->json('sha');

        $api->post("/repos/{$fullName}/git/refs", ['ref' => "refs/heads/{$branch}", 'sha' => $commit])->throw();

        return (string) $commit;
    }

    /** @return array{state: string, merged: bool, merged_at: ?string, merged_by: ?string, head_sha: ?string, head_ref: ?string, base_ref: ?string, mergeable: ?bool, draft: bool}|null */
    public function pullRequest(int $installationId, string $fullName, int $number): ?array
    {
        $response = $this->repo($installationId)->get("/repos/{$fullName}/pulls/{$number}");

        if ($response->status() === 404) {
            return null;
        }

        $pr = $response->throw()->json();

        return [
            'state' => (string) $pr['state'],
            'merged' => (bool) ($pr['merged'] ?? false),
            'merged_at' => $pr['merged_at'] ?? null,
            'merged_by' => $pr['merged_by']['login'] ?? null,
            'head_sha' => $pr['head']['sha'] ?? null,
            'head_ref' => $pr['head']['ref'] ?? null,
            'base_ref' => $pr['base']['ref'] ?? null,
            'draft' => (bool) ($pr['draft'] ?? false),
            // Null while GitHub is still working it out after a push.
            'mergeable' => $pr['mergeable'] ?? null,
        ];
    }

    /**
     * A pull request as someone reading it sees it, whoever opened it.
     *
     * @return array{number: int, title: string, body: string, author: string, state: string, draft: bool, head_ref: string, head_sha: string, base_ref: string, fork: bool, url: string}|null
     */
    public function pullRequestDetails(int $installationId, string $fullName, int $number): ?array
    {
        $response = $this->repo($installationId)->get("/repos/{$fullName}/pulls/{$number}");

        if ($response->status() === 404) {
            return null;
        }

        $pr = $response->throw()->json();

        return [
            'number' => $number,
            'title' => (string) ($pr['title'] ?? ''),
            'body' => (string) ($pr['body'] ?? ''),
            'author' => (string) ($pr['user']['login'] ?? 'ghost'),
            'state' => ($pr['merged'] ?? false) ? 'merged' : (string) $pr['state'],
            'draft' => (bool) ($pr['draft'] ?? false),
            'head_ref' => (string) $pr['head']['ref'],
            'head_sha' => (string) $pr['head']['sha'],
            'base_ref' => (string) $pr['base']['ref'],
            'url' => (string) ($pr['html_url'] ?? $this->webUrl("/{$fullName}/pull/{$number}")),
            // A deleted fork has no repository left, and is still not this one.
            'fork' => strcasecmp((string) ($pr['head']['repo']['full_name'] ?? ''), $fullName) !== 0,
        ];
    }

    /** @return list<array{path: string, previous: ?string, status: string, additions: int, deletions: int, patch: ?string}> */
    public function pullRequestFiles(int $installationId, string $fullName, int $number): array
    {
        return array_map(fn (array $file) => [
            'path' => (string) $file['filename'],
            'previous' => $file['previous_filename'] ?? null,
            'status' => (string) $file['status'],
            'additions' => (int) ($file['additions'] ?? 0),
            'deletions' => (int) ($file['deletions'] ?? 0),
            'patch' => $file['patch'] ?? null,
        ], $this->paginate($this->repo($installationId), "/repos/{$fullName}/pulls/{$number}/files", null));
    }

    /**
     * What changed on $head since it split from $base (a three-dot comparison).
     *
     * @return array{merge_base: string, status: string, files: list<array{path: string, status: string, previous: ?string, sha: ?string}>, complete: bool}
     */
    public function compare(int $installationId, string $fullName, string $base, string $head): array
    {
        $response = $this->repo($installationId)->get("/repos/{$fullName}/compare/{$base}...{$head}", ['per_page' => 100])->throw();
        $files = $response->json('files', []);

        return [
            'merge_base' => (string) $response->json('merge_base_commit.sha'),
            'status' => (string) $response->json('status'),
            'files' => collect($files)->map(fn (array $f) => [
                'path' => (string) $f['filename'],
                'status' => (string) $f['status'],
                'previous' => $f['previous_filename'] ?? null,
                'sha' => $f['sha'] ?? null,
            ])->values()->all(),
            // GitHub lists at most 300 files; beyond that Pilot can't see the whole change.
            'complete' => count($files) < 300,
        ];
    }

    /** @return array<string, string> path => file mode, for every file in a commit */
    public function fileModes(int $installationId, string $fullName, string $sha): array
    {
        return collect($this->repo($installationId)->get("/repos/{$fullName}/git/trees/{$sha}", ['recursive' => 1])->throw()->json('tree', []))
            ->where('type', 'blob')
            ->mapWithKeys(fn (array $entry) => [(string) $entry['path'] => (string) $entry['mode']])
            ->all();
    }

    /**
     * Brings the base branch into a pull request's branch as a merge commit (parents: the branch,
     * then the base). $tree lists what differs from the branch's own tree. Like commitToBranch, the
     * ref only moves forward.
     *
     * @param  list<array<string, mixed>>  $tree
     */
    public function mergeCommit(int $installationId, string $fullName, string $branch, string $headSha, string $baseSha, array $tree, string $message): string
    {
        $api = $this->repo($installationId);
        $headTree = $api->get("/repos/{$fullName}/git/commits/{$headSha}")->throw()->json('tree.sha');
        $newTree = $api->post("/repos/{$fullName}/git/trees", ['base_tree' => $headTree, 'tree' => $tree])->throw()->json('sha');

        $commit = $api->post("/repos/{$fullName}/git/commits", [
            'message' => $message, 'tree' => $newTree, 'parents' => [$headSha, $baseSha],
        ])->throw()->json('sha');

        $api->patch("/repos/{$fullName}/git/refs/heads/".rawurlencode($branch), ['sha' => $commit, 'force' => false])->throw();

        return (string) $commit;
    }

    /** GitHub's own "Update branch", for a branch that is behind but has no conflicts. */
    public function updatePullRequestBranch(int $installationId, string $fullName, int $number, string $expectedHeadSha): void
    {
        $this->repo($installationId)->put("/repos/{$fullName}/pulls/{$number}/update-branch", ['expected_head_sha' => $expectedHeadSha])->throw();
    }

    /**
     * The inline comments left as part of one review.
     *
     * @return list<array{path: string, line: ?int, body: string}>
     */
    public function reviewComments(int $installationId, string $fullName, int $number, int $reviewId): array
    {
        return collect($this->repo($installationId)
            ->get("/repos/{$fullName}/pulls/{$number}/reviews/{$reviewId}/comments", ['per_page' => 50])
            ->throw()
            ->json())
            ->map(fn (array $comment) => [
                'path' => (string) ($comment['path'] ?? ''),
                'line' => isset($comment['line']) ? (int) $comment['line'] : (isset($comment['original_line']) ? (int) $comment['original_line'] : null),
                'body' => (string) ($comment['body'] ?? ''),
            ])
            ->values()
            ->all();
    }

    /**
     * Every submitted review on a pull request, oldest first, so missed reviews can be caught up
     * without a webhook. Pending (unsubmitted) reviews are left out.
     *
     * @return list<array{id: int, state: string, body: string, user: array{login: string, type: string}, author_association: string, submitted_at: ?string}>
     */
    public function pullRequestReviews(int $installationId, string $fullName, int $number): array
    {
        return collect($this->repo($installationId)
            ->get("/repos/{$fullName}/pulls/{$number}/reviews", ['per_page' => 100])
            ->throw()
            ->json() ?? [])
            ->filter(fn ($review) => is_array($review) && strtoupper((string) ($review['state'] ?? '')) !== 'PENDING')
            ->map(fn (array $review) => [
                'id' => (int) $review['id'],
                'state' => strtolower((string) ($review['state'] ?? '')),
                'body' => (string) ($review['body'] ?? ''),
                'user' => ['login' => (string) data_get($review, 'user.login', ''), 'type' => (string) data_get($review, 'user.type', '')],
                'author_association' => (string) ($review['author_association'] ?? ''),
                'submitted_at' => $review['submitted_at'] ?? null,
            ])
            ->values()
            ->all();
    }

    /**
     * Every inline comment on a pull request's code, with the review each belongs to.
     *
     * @return list<array{id: int, review_id: ?int, path: string, line: ?int, body: string, user: array{login: string, type: string}, author_association: string, created_at: ?string}>
     */
    public function pullRequestCodeComments(int $installationId, string $fullName, int $number): array
    {
        return collect($this->repo($installationId)
            ->get("/repos/{$fullName}/pulls/{$number}/comments", ['per_page' => 100])
            ->throw()
            ->json() ?? [])
            ->filter(fn ($comment) => is_array($comment))
            ->map(fn (array $comment) => [
                'id' => (int) $comment['id'],
                'review_id' => isset($comment['pull_request_review_id']) ? (int) $comment['pull_request_review_id'] : null,
                'path' => (string) ($comment['path'] ?? ''),
                'line' => isset($comment['line']) ? (int) $comment['line'] : (isset($comment['original_line']) ? (int) $comment['original_line'] : null),
                'body' => (string) ($comment['body'] ?? ''),
                'user' => ['login' => (string) data_get($comment, 'user.login', ''), 'type' => (string) data_get($comment, 'user.type', '')],
                'author_association' => (string) ($comment['author_association'] ?? ''),
                'created_at' => $comment['created_at'] ?? null,
            ])
            ->values()
            ->all();
    }

    /**
     * The conversation comments on a pull request (GitHub keeps them as issue comments).
     *
     * @return list<array{id: int, body: string, user: array{login: string, type: string}, author_association: string, created_at: ?string}>
     */
    public function pullRequestConversation(int $installationId, string $fullName, int $number): array
    {
        return collect($this->repo($installationId)
            ->get("/repos/{$fullName}/issues/{$number}/comments", ['per_page' => 100])
            ->throw()
            ->json() ?? [])
            ->filter(fn ($comment) => is_array($comment))
            ->map(fn (array $comment) => [
                'id' => (int) $comment['id'],
                'body' => (string) ($comment['body'] ?? ''),
                'user' => ['login' => (string) data_get($comment, 'user.login', ''), 'type' => (string) data_get($comment, 'user.type', '')],
                'author_association' => (string) ($comment['author_association'] ?? ''),
                'created_at' => $comment['created_at'] ?? null,
            ])
            ->values()
            ->all();
    }

    /**
     * A person's access to a repository: admin, maintain, write, triage, read or none. Needs only
     * the Metadata permission every GitHub App has.
     */
    public function collaboratorPermission(int $installationId, string $fullName, string $login): ?string
    {
        $response = $this->repo($installationId)->get("/repos/{$fullName}/collaborators/".rawurlencode($login).'/permission');

        // GitHub answers 404 for someone who isn't a collaborator at all.
        return $response->successful() ? ($response->json('permission') ?: null) : null;
    }

    /**
     * Everyone GitHub lets into a repository, however they got there (direct, a team, or the
     * organisation's base permission), with the most they may do. Needs only Metadata. Throws
     * when GitHub can't be asked, so a caller never mistakes an outage for "nobody has access".
     *
     * @return list<array{id: int, login: string, permission: string}>
     */
    public function collaborators(int $installationId, string $fullName): array
    {
        $people = $this->paginate($this->repo($installationId)->withQueryParameters(['affiliation' => 'all']), "/repos/{$fullName}/collaborators", null);

        return array_map(fn (array $person) => [
            'id' => (int) $person['id'],
            'login' => (string) $person['login'],
            'permission' => match (true) {
                (bool) ($person['permissions']['admin'] ?? false) => 'admin',
                (bool) ($person['permissions']['maintain'] ?? false) => 'maintain',
                (bool) ($person['permissions']['push'] ?? false) => 'write',
                (bool) ($person['permissions']['triage'] ?? false) => 'triage',
                (bool) ($person['permissions']['pull'] ?? false) => 'read',
                default => 'none',
            },
        ], $people);
    }

    /**
     * One person's access, with the account id GitHub holds for that login so a recycled username
     * can't inherit someone else's access. Null when GitHub says they have none; throws when GitHub
     * can't be asked, so an outage is never read as a refusal.
     *
     * @return array{id: int, permission: string}|null
     */
    public function collaboratorAccess(int $installationId, string $fullName, string $login): ?array
    {
        $response = $this->repo($installationId)->get("/repos/{$fullName}/collaborators/".rawurlencode($login).'/permission');

        // GitHub answers 404 for someone who isn't a collaborator at all.
        if ($response->status() === 404) {
            return null;
        }

        $response->throw();

        if (! $response->json('user.id')) {
            return null;
        }

        return ['id' => (int) $response->json('user.id'), 'permission' => (string) ($response->json('permission') ?: 'none')];
    }

    /**
     * All of a repository's open Dependabot alerts, newest first. Needs the App's "Dependabot alerts" read
     * permission: throws a 403 RequestException without it, and a 404 when alerts are turned off for the repository.
     * Throws TooManyAlerts rather than return part of the list, because a missing alert is taken to be fixed.
     *
     * @return list<array{number: int, advisory_id: string, cve_id: ?string, package: string, ecosystem: ?string, manifest_path: ?string, severity: string, summary: string, patched_version: ?string, vulnerable_range: ?string, url: string}>
     */
    public function dependabotAlerts(int $installationId, string $fullName): array
    {
        $alerts = [];
        $after = null;

        for ($page = 1; $page === 1 || $after !== null; $page++) {
            // Capped so one repository can't hold a web request open.
            if ($page > self::ALERT_PAGES) {
                throw new TooManyAlerts;
            }

            $response = $this->repo($installationId)
                ->get("/repos/{$fullName}/dependabot/alerts", ['state' => 'open', 'per_page' => 100, ...($after !== null ? ['after' => $after] : [])])
                ->throw();
            array_push($alerts, ...($response->json() ?? []));
            $after = $this->nextCursor($response);
        }

        return array_values(array_filter(array_map(fn (array $alert) => [
            'number' => (int) ($alert['number'] ?? 0),
            'advisory_id' => (string) ($alert['security_advisory']['ghsa_id'] ?? ''),
            'cve_id' => $alert['security_advisory']['cve_id'] ?? null,
            'package' => (string) ($alert['dependency']['package']['name'] ?? ''),
            'ecosystem' => $alert['dependency']['package']['ecosystem'] ?? null,
            'manifest_path' => $alert['dependency']['manifest_path'] ?? null,
            'severity' => (string) ($alert['security_advisory']['severity'] ?? 'unknown'),
            'summary' => (string) ($alert['security_advisory']['summary'] ?? ''),
            'patched_version' => $alert['security_vulnerability']['first_patched_version']['identifier'] ?? null,
            'vulnerable_range' => $alert['security_vulnerability']['vulnerable_version_range'] ?? null,
            'url' => (string) ($alert['html_url'] ?? ''),
        ], $alerts), fn (array $alert) => $alert['advisory_id'] !== '' && $alert['package'] !== ''));
    }

    /**
     * Every check run on a commit (the latest run of each), with what each one reported. Throws
     * a 403 RequestException when the App can't read Checks.
     *
     * @return list<array{id: int, name: string, status: string, conclusion: ?string, app: string, title: string, summary: string, text: string}>
     */
    public function checkRuns(int $installationId, string $fullName, string $sha): array
    {
        return collect($this->repo($installationId)
            ->get("/repos/{$fullName}/commits/{$sha}/check-runs", ['filter' => 'latest', 'per_page' => 100])
            ->throw()
            ->json('check_runs', []))
            ->map(fn (array $run) => [
                'id' => (int) $run['id'],
                'name' => (string) ($run['name'] ?? 'Check'),
                'status' => (string) ($run['status'] ?? 'completed'),
                'conclusion' => $run['conclusion'] ?? null,
                'app' => (string) ($run['app']['slug'] ?? ''),
                'title' => (string) ($run['output']['title'] ?? ''),
                'summary' => (string) ($run['output']['summary'] ?? ''),
                'text' => (string) ($run['output']['text'] ?? ''),
            ])
            ->values()
            ->all();
    }

    /**
     * Why checks can't be read through an installation, and the GitHub page where that is put right. Adding a permission
     * to the App changes nothing for an account that already installed it until an owner there accepts it, so the two are
     * told apart: "app" when the App doesn't ask for Checks, "installation" when the account hasn't accepted it, and null
     * when both allow it.
     *
     * @return array{missing: 'app'|'installation'|null, url: ?string}
     */
    public function checksAccess(int $installationId): array
    {
        $api = $this->api()->withToken($this->jwt());
        $app = $api->get('/app')->throw()->json();

        if (! isset($app['permissions']['checks'])) {
            $owner = ($app['owner']['type'] ?? null) === 'Organization' ? '/organizations/'.$app['owner']['login'] : '';

            return ['missing' => 'app', 'url' => isset($app['slug']) ? $this->webUrl("{$owner}/settings/apps/{$app['slug']}/permissions") : null];
        }

        $installation = $api->get("/app/installations/{$installationId}")->throw()->json();

        return [
            'missing' => isset($installation['permissions']['checks']) ? null : 'installation',
            'url' => $installation['html_url'] ?? null,
        ];
    }

    /** GitHub answers 403 both for a missing permission and for asking too often; only the first needs anyone to act. */
    public static function isRateLimited(Response $response): bool
    {
        return $response->status() === 429 || ($response->status() === 403 && (
            $response->header('x-ratelimit-remaining') === '0'
            || $response->header('retry-after') !== ''
            || str_contains(strtolower((string) $response->json('message')), 'rate limit')
        ));
    }

    /** @return list<array{path: string, line: ?int, level: string, message: string}> */
    public function checkRunAnnotations(int $installationId, string $fullName, int $checkRunId): array
    {
        return collect($this->repo($installationId)
            ->get("/repos/{$fullName}/check-runs/{$checkRunId}/annotations", ['per_page' => 30])
            ->throw()
            ->json())
            ->map(fn (array $a) => [
                'path' => (string) ($a['path'] ?? ''),
                'line' => isset($a['start_line']) ? (int) $a['start_line'] : null,
                'level' => (string) ($a['annotation_level'] ?? ''),
                'message' => (string) ($a['message'] ?? ''),
            ])
            ->values()
            ->all();
    }

    /**
     * A GitHub Actions job's log (a check run's id is its job's id). GitHub answers with a redirect
     * to short-lived storage, which the HTTP client follows without the token. Null when the log
     * has expired or the App can't read Actions.
     */
    public function actionsJobLog(int $installationId, string $fullName, int $jobId): ?string
    {
        $response = $this->repo($installationId)->get("/repos/{$fullName}/actions/jobs/{$jobId}/logs");

        return $response->successful() ? $response->body() : null;
    }

    /**
     * Adds one commit on top of $parentSha to an existing branch. The ref only moves forward, so if
     * anyone pushed in the meantime GitHub refuses (422) rather than losing their work.
     *
     * @param  array<string, ?string>  $files  path => full new contents, or null to delete it
     */
    public function commitToBranch(int $installationId, string $fullName, string $branch, string $parentSha, array $files, string $message): string
    {
        $api = $this->repo($installationId);
        $parentTree = $api->get("/repos/{$fullName}/git/commits/{$parentSha}")->throw()->json('tree.sha');

        $tree = $api->post("/repos/{$fullName}/git/trees", [
            'base_tree' => $parentTree,
            'tree' => $this->treeOf($files),
        ])->throw()->json('sha');

        $commit = $api->post("/repos/{$fullName}/git/commits", [
            'message' => $message, 'tree' => $tree, 'parents' => [$parentSha],
        ])->throw()->json('sha');

        $api->patch("/repos/{$fullName}/git/refs/heads/".rawurlencode($branch), ['sha' => $commit, 'force' => false])->throw();

        return (string) $commit;
    }

    /**
     * @param  array<string, ?string>  $files
     * @return list<array<string, ?string>>
     */
    private function treeOf(array $files): array
    {
        // GitHub takes a null sha to mean the file is gone from the new tree.
        return collect($files)->map(fn (?string $content, string $path) => [
            'path' => $path, 'mode' => '100644', 'type' => 'blob', ...($content === null ? ['sha' => null] : ['content' => $content]),
        ])->values()->all();
    }

    public function commentOnPullRequest(int $installationId, string $fullName, int $number, string $body): void
    {
        $this->repo($installationId)->post("/repos/{$fullName}/issues/{$number}/comments", ['body' => $body])->throw();
    }

    /** @return array{number: int, url: string} */
    public function createIssue(int $installationId, string $fullName, string $title, string $body, array $labels = []): array
    {
        $response = $this->repo($installationId)->post("/repos/{$fullName}/issues", ['title' => $title, 'body' => $body, ...($labels ? ['labels' => $labels] : [])])->throw();

        return ['number' => (int) $response->json('number'), 'url' => (string) $response->json('html_url')];
    }

    /** @return array{number: int, url: string, draft: bool} */
    public function openPullRequest(int $installationId, string $fullName, string $head, string $base, string $title, string $body, bool $draft = true): array
    {
        $api = $this->repo($installationId);
        $payload = ['title' => $title, 'head' => $head, 'base' => $base, 'body' => $body, 'draft' => $draft];
        $response = $api->post("/repos/{$fullName}/pulls", $payload);

        // Some plans don't allow draft pull requests on private repositories; open a normal one instead.
        if ($draft && $response->status() === 422 && str_contains(strtolower($response->body()), 'draft')) {
            $response = $api->post("/repos/{$fullName}/pulls", $payload = [...$payload, 'draft' => false]);
        }

        $response->throw();

        return ['number' => (int) $response->json('number'), 'url' => (string) $response->json('html_url'), 'draft' => (bool) ($response->json('draft') ?? $payload['draft'])];
    }

    /** @return array{number: int, title: string, url: string, author: string, labels: list<string>, assignees: list<string>, comments: int, updated_at: string} */
    private function issueSummary(array $issue): array
    {
        return [
            'number' => (int) $issue['number'],
            'title' => (string) $issue['title'],
            'url' => (string) $issue['html_url'],
            'author' => (string) ($issue['user']['login'] ?? 'ghost'),
            'labels' => collect($issue['labels'] ?? [])->map(fn ($label) => (string) (is_array($label) ? $label['name'] : $label))->values()->all(),
            'assignees' => collect($issue['assignees'] ?? [])->map(fn ($user) => (string) ($user['login'] ?? ''))->filter()->values()->all(),
            'comments' => (int) ($issue['comments'] ?? 0),
            'updated_at' => (string) ($issue['updated_at'] ?? ''),
        ];
    }

    public function installationToken(int $installationId): string
    {
        return (string) $this->api()
            ->withToken($this->jwt())
            ->post("/app/installations/{$installationId}/access_tokens")
            ->throw()
            ->json('token');
    }

    public function jwt(): string
    {
        $key = openssl_pkey_get_private($this->privateKey());

        if ($key === false) {
            throw new RuntimeException('GITHUB_APP_PRIVATE_KEY is not a valid private key.');
        }

        // Backdated a minute to allow for clock drift, and under GitHub's ten-minute cap.
        $now = time();
        $segments = [
            $this->base64Url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])),
            $this->base64Url(json_encode(['iat' => $now - 60, 'exp' => $now + 540, 'iss' => (string) config('services.github.app_id')])),
        ];

        openssl_sign(implode('.', $segments), $signature, $key, OPENSSL_ALGO_SHA256);
        $segments[] = $this->base64Url($signature);

        return implode('.', $segments);
    }

    private function privateKey(): string
    {
        $key = trim((string) config('services.github.private_key'));

        if (! str_starts_with($key, '-----BEGIN')) {
            $key = (string) base64_decode($key, true);
        }

        return str_replace('\n', "\n", $key);
    }

    /** @return list<array<string, mixed>> */
    private function paginate(PendingRequest $request, string $path, ?string $key): array
    {
        $items = [];

        // Capped so a huge account can't hold a web request open; 1,000 is plenty for a picker.
        for ($page = 1; $page <= 10; $page++) {
            $batch = $request->get($path, ['per_page' => 100, 'page' => $page])->throw()->json($key, []);
            array_push($items, ...$batch);

            if (count($batch) < 100) {
                break;
            }
        }

        return $items;
    }

    /** Dependabot alerts have no page numbers: the Link header names the cursor to read on from. */
    private function nextCursor(Response $response): ?string
    {
        if (! preg_match('/<([^>]+)>;\s*rel="next"/', $response->header('Link'), $next)) {
            return null;
        }

        parse_str((string) parse_url($next[1], PHP_URL_QUERY), $query);

        return is_string($query['after'] ?? null) && $query['after'] !== '' ? $query['after'] : null;
    }

    /** @var array<int, array{token: string, expires: int}> */
    private array $tokens = [];

    private function repo(int $installationId): PendingRequest
    {
        // One token per installation for a few minutes, so a multi-step commit doesn't mint one per request.
        $cached = $this->tokens[$installationId] ?? null;

        if (! $cached || $cached['expires'] < time()) {
            $cached = $this->tokens[$installationId] = ['token' => $this->installationToken($installationId), 'expires' => time() + 300];
        }

        return $this->api()->withToken($cached['token']);
    }

    private function api(): PendingRequest
    {
        return Http::baseUrl(config('services.github.api_url'))
            ->acceptJson()
            ->withHeaders(['X-GitHub-Api-Version' => '2022-11-28'])
            ->timeout(15);
    }

    private function webUrl(string $path): string
    {
        return rtrim(config('services.github.web_url'), '/').$path;
    }

    private function base64Url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
