<?php

namespace App\Services\Demo\Simulated;

use App\Models\GitLabConnection;
use App\Services\Demo\DemoStore;
use App\Services\Demo\DemoWorld;
use App\Services\GitLab\GitLabClient;
use App\Services\GitLab\GitLabTokenRejected;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;

/**
 * GitLab, simulated for demonstration environments (decision A56). Projects, issues, branches and
 * merge requests are answered from DemoWorld and DemoStore; nothing leaves the server.
 */
class DemoGitLabClient extends GitLabClient
{
    public function __construct(private readonly DemoStore $store) {}

    public function hosts(): array
    {
        return [DemoWorld::GITLAB_HOST];
    }

    public function verify(string $host, #[\SensitiveParameter] string $token): array
    {
        // Nothing checks this text, so a real token has no business here.
        if (str_starts_with($token, 'glpat-')) {
            throw new GitLabTokenRejected('That looks like a real GitLab token. GitLab is simulated here, so type any other text instead.');
        }

        $identity = DemoWorld::identityOf(auth()->user() ?? throw new SimulatedIntegrationRefused('Nobody is signed in to the simulated GitLab.'));

        return ['id' => $identity['id'], 'username' => $identity['login'], 'scopes' => ['api'], 'expires_at' => null];
    }

    public function projects(GitLabConnection $connection): array
    {
        return collect($this->repositories())->filter(fn (array $repo, string $name) => $this->accessFor($connection, $name) !== null)
            ->map(fn (array $repo, string $name) => ['id' => $repo['id'], 'full_name' => $name, 'default_branch' => $repo['default_branch'], 'private' => $repo['private']])
            ->values()->all();
    }

    public function project(GitLabConnection $connection, int $projectId): ?array
    {
        return collect($this->projects($connection))->firstWhere('id', $projectId);
    }

    public function tree(GitLabConnection $connection, int $projectId, string $ref): array
    {
        return ['paths' => DemoWorld::files((string) $this->nameOf($projectId)), 'truncated' => false];
    }

    public function directory(GitLabConnection $connection, int $projectId, string $path, string $ref): ?array
    {
        $prefix = trim($path, '/') === '' ? '' : trim($path, '/').'/';
        $entries = [];

        foreach (DemoWorld::files((string) $this->nameOf($projectId)) as $file) {
            if ($prefix === '' || str_starts_with($file, $prefix)) {
                $rest = substr($file, strlen($prefix));
                $entries[Str::before($rest, '/')] = ['name' => Str::before($rest, '/'), 'type' => str_contains($rest, '/') ? 'dir' : 'file', 'size' => 900];
            }
        }

        return $entries === [] ? null : array_values($entries);
    }

    public function fileContent(GitLabConnection $connection, int $projectId, string $path, string $ref): ?string
    {
        $name = (string) $this->nameOf($projectId);

        return in_array($path, DemoWorld::files($name), true) ? ($path === 'README.md' ? DemoWorld::readme($name) : "// {$path}\n// Simulated file in a demonstration environment.\n") : null;
    }

    public function readme(GitLabConnection $connection, int $projectId, string $ref): ?string
    {
        return DemoWorld::readme((string) $this->nameOf($projectId));
    }

    public function searchCode(GitLabConnection $connection, int $projectId, string $query): array
    {
        return ['total' => 0, 'items' => []];
    }

    public function openIssues(GitLabConnection $connection, int $projectId, array $labels = [], ?string $assignee = null, ?string $search = null): array
    {
        $issues = collect($this->issues())
            ->filter(fn (array $issue) => array_diff($labels, $issue['labels']) === [])
            ->filter(fn (array $issue) => $search === null || str_contains(strtolower($issue['title'].' '.$issue['description']), strtolower($search)))
            ->map(fn (array $issue) => $this->issueSummaryFor($projectId, $issue))->values()->all();

        return ['issues' => $issues, 'more' => false];
    }

    public function issue(GitLabConnection $connection, int $projectId, int $iid): ?array
    {
        $issue = collect($this->issues())->firstWhere('iid', $iid);

        return $issue ? [...$this->issueSummaryFor($projectId, $issue), 'body' => $issue['description'], 'state' => 'opened'] : null;
    }

    public function createIssue(GitLabConnection $connection, int $projectId, string $title, string $description): array
    {
        $iid = $this->store->next('gl:issue', 20);
        $this->store->push('gl:issues', ['iid' => $iid, 'title' => $title, 'description' => $description, 'author' => 'lifna-pilot', 'labels' => [], 'assignees' => []]);

        return ['number' => $iid, 'url' => DemoWorld::link('demo.external', ['kind' => 'gitlab-issue', 'ref' => $this->nameOf($projectId).'#'.$iid])];
    }

    public function branchHead(GitLabConnection $connection, int $projectId, string $branch): ?string
    {
        return $this->store->get("gl:branch:{$projectId}:{$branch}") ?? ($branch === 'main' ? sha1('demo-base:'.$projectId) : null);
    }

    public function commit(GitLabConnection $connection, int $projectId, string $branch, ?string $startSha, array $files, array $create, string $message): Response
    {
        $sha = sha1($projectId.$branch.$message.microtime());
        $this->store->put("gl:branch:{$projectId}:{$branch}", $sha);
        $this->store->put("gl:commit:{$sha}", ['files' => array_keys($files), 'message' => $message, 'at' => now()->timestamp]);

        return new Response(new Psr7Response(201, ['Content-Type' => 'application/json'], json_encode(['id' => $sha, 'short_id' => substr($sha, 0, 8)])));
    }

    public function openMergeRequest(GitLabConnection $connection, int $projectId, string $source, string $target, string $title, string $description, bool $draft): array
    {
        $iid = $this->store->next("gl:mr:{$projectId}", 30);
        $this->store->put("gl:mr:{$projectId}:{$iid}", ['iid' => $iid, 'title' => $title, 'source' => $source, 'target' => $target, 'draft' => $draft, 'state' => 'opened', 'merged_at' => null, 'merged_by' => null]);

        return ['number' => $iid, 'url' => DemoWorld::link('demo.external', ['kind' => 'gitlab-merge-request', 'ref' => $this->nameOf($projectId).'!'.$iid]), 'draft' => $draft];
    }

    public function mergeRequest(GitLabConnection $connection, int $projectId, int $iid): ?array
    {
        $mr = $this->store->get("gl:mr:{$projectId}:{$iid}");

        return $mr ? ['state' => $mr['state'], 'merged_at' => $mr['merged_at'], 'merged_by' => $mr['merged_by'], 'draft' => $mr['draft'],
            'head_sha' => $this->branchHead($connection, $projectId, $mr['source']), 'mergeable' => null, 'checks_failed' => false] : null;
    }

    public function access(GitLabConnection $connection, int $projectId): ?string
    {
        $name = $this->nameOf($projectId);

        return $name ? $this->accessFor($connection, $name) : null;
    }

    private function accessFor(GitLabConnection $connection, string $name): ?string
    {
        // Someone with repositories of their own on the simulated hosts isn't offered the newcomers' ones.
        if ((DemoWorld::repositories()[$name]['newcomers'] ?? false) && (DemoWorld::people()[DemoWorld::personOf($connection->user) ?? '']['access'] ?? []) !== []) {
            return null;
        }

        return DemoWorld::accessOf($connection->user, $name);
    }

    /** @return array<string, array<string, mixed>> */
    private function repositories(): array
    {
        return array_filter(DemoWorld::repositories(), fn (array $repo) => $repo['provider'] === 'gitlab');
    }

    private function nameOf(int $projectId): ?string
    {
        return collect($this->repositories())->search(fn (array $repo) => $repo['id'] === $projectId) ?: null;
    }

    private function issues(): array
    {
        return [...DemoWorld::gitlabIssues(), ...$this->store->get('gl:issues', [])];
    }

    private function issueSummaryFor(int $projectId, array $issue): array
    {
        return [
            'number' => $issue['iid'], 'title' => $issue['title'],
            'url' => DemoWorld::link('demo.external', ['kind' => 'gitlab-issue', 'ref' => $this->nameOf($projectId).'#'.$issue['iid']]),
            'author' => $issue['author'], 'labels' => $issue['labels'], 'assignees' => $issue['assignees'], 'comments' => 0,
            'updated_at' => now()->subDays(2)->toIso8601String(),
        ];
    }
}
