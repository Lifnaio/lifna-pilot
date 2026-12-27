<?php

namespace App\Services\Demo\Simulated;

use App\Models\User;
use App\Services\Demo\DemoStore;
use App\Services\Demo\DemoWorld;
use App\Services\GitHub\GitHubApp;
use Illuminate\Support\Str;

/**
 * GitHub, simulated for demonstration environments (decision A56). Every call Pilot makes to
 * GitHub is answered here from DemoWorld and DemoStore, and nothing leaves the server.
 *
 * Branches, commits, pull requests, reviews and check runs behave the way Pilot relies on: a push
 * moves a branch, a pull request has a head commit, checks run for a few seconds and then pass or
 * fail, and a merge closes the pull request. People drive the parts GitHub's users would (merge,
 * review, re-run checks) from the simulated pull request page.
 */
class DemoGitHubApp extends GitHubApp
{
    public function __construct(private readonly DemoStore $store) {}

    public function isConfigured(): bool
    {
        return true;
    }

    public function installUrl(string $state): string
    {
        return route('demo.github.install', ['state' => $state]);
    }

    public function authorizeUrl(string $redirectUri, string $state, string $codeChallenge): string
    {
        return route('demo.github.authorize', ['for' => $redirectUri === route('github.callback') ? 'team' : 'account', 'state' => $state]);
    }

    /** The code from the simulated GitHub's own page. Nothing is exchanged: the person is whoever is signed in to Pilot. */
    public function exchangeCode(string $code, string $redirectUri, string $codeVerifier): string
    {
        return 'demo-simulated-token';
    }

    public function authenticatedUser(string $userToken): array
    {
        return DemoWorld::identityOf($this->person());
    }

    public function userInstallations(string $userToken): array
    {
        return collect(DemoWorld::installationsOf($this->person()))
            ->map(fn (array $account, int $id) => ['id' => $id, 'account_id' => $id, 'account_login' => $account['login'], 'account_type' => $account['type']])
            ->values()->all();
    }

    public function userAdministers(string $userToken, array $installation): bool
    {
        return isset(DemoWorld::installationsOf($this->person())[$installation['id']]);
    }

    private function person(): User
    {
        return auth()->user() ?? throw new SimulatedIntegrationRefused('Nobody is signed in to the simulated GitHub.');
    }

    public function installationRepositories(int $installationId): array
    {
        return collect(DemoWorld::repositories())
            ->filter(fn (array $repo) => ($repo['installation'] ?? null) === $installationId)
            ->map(fn (array $repo, string $name) => ['id' => $repo['id'], 'full_name' => $name, 'default_branch' => $repo['default_branch'], 'private' => $repo['private']])
            ->values()->all();
    }

    public function repositoryTree(int $installationId, string $fullName, string $branch): array
    {
        $paths = DemoWorld::files($fullName);

        foreach ($this->branchCommits($fullName, $branch) as $commit) {
            $paths = [...$paths, ...$commit['files']];
        }

        return ['paths' => array_values(array_unique($paths)), 'truncated' => false];
    }

    public function readme(int $installationId, string $fullName): ?string
    {
        return DemoWorld::readme($fullName);
    }

    public function openIssues(int $installationId, string $fullName, int $page = 1, ?string $assignee = null, ?string $label = null): array
    {
        $issues = collect($this->issues($fullName))
            ->filter(fn (array $issue) => $assignee === null || ($assignee === 'none' ? $issue['assignees'] === [] : in_array($assignee, $issue['assignees'], true)))
            ->filter(fn (array $issue) => $label === null || in_array($label, $issue['labels'], true))
            ->map(fn (array $issue) => $this->issueSummary($fullName, $issue))
            ->values();

        return ['issues' => $page === 1 ? $issues->all() : [], 'more' => false];
    }

    public function searchIssues(int $installationId, string $fullName, string $text, ?string $assignee = null, array $labels = []): array
    {
        $words = array_filter(preg_split('/\s+/', strtolower($text)) ?: []);

        $issues = collect($this->issues($fullName))
            ->filter(fn (array $issue) => collect($words)->every(fn ($word) => str_contains(strtolower($issue['title'].' '.$issue['body']), $word)))
            ->filter(fn (array $issue) => $assignee === null || in_array($assignee, $issue['assignees'], true))
            ->filter(fn (array $issue) => array_diff($labels, $issue['labels']) === [])
            ->map(fn (array $issue) => $this->issueSummary($fullName, $issue))
            ->values()->all();

        return ['issues' => $issues, 'more' => false];
    }

    public function issue(int $installationId, string $fullName, int $number): ?array
    {
        $issue = collect($this->issues($fullName))->firstWhere('number', $number);

        return $issue ? [...$this->issueSummary($fullName, $issue), 'body' => $issue['body'], 'state' => 'open'] : null;
    }

    public function fileContent(int $installationId, string $fullName, string $path, string $ref): ?string
    {
        foreach (array_reverse($this->branchCommits($fullName, $ref)) as $commit) {
            if (in_array($path, $commit['files'], true)) {
                return "// {$path}, as changed on {$ref} in this demonstration environment.\n";
            }
        }

        if ($path === 'README.md') {
            return DemoWorld::readme($fullName);
        }

        return in_array($path, DemoWorld::files($fullName), true) ? "// {$path}\n// Simulated file in a demonstration environment.\n" : null;
    }

    public function directory(int $installationId, string $fullName, string $path, string $ref): ?array
    {
        $prefix = trim($path, '/') === '' ? '' : trim($path, '/').'/';
        $entries = [];

        foreach ($this->repositoryTree($installationId, $fullName, $ref)['paths'] as $file) {
            if ($prefix !== '' && ! str_starts_with($file, $prefix)) {
                continue;
            }
            $rest = substr($file, strlen($prefix));
            $name = Str::before($rest, '/');
            $entries[$name] = ['name' => $name, 'type' => str_contains($rest, '/') ? 'dir' : 'file', 'size' => str_contains($rest, '/') ? 0 : 1200];
        }

        return $entries === [] ? null : array_values($entries);
    }

    public function searchCode(int $installationId, string $fullName, string $query): array
    {
        $items = collect(DemoWorld::files($fullName))
            ->filter(fn (string $path) => str_contains(strtolower($path), strtolower(Str::before($query, ' '))))
            ->map(fn (string $path) => ['path' => $path, 'fragments' => []])
            ->values()->all();

        return ['total' => count($items), 'items' => $items];
    }

    public function branchHead(int $installationId, string $fullName, string $branch): string
    {
        return $this->store->get("gh:branch:{$fullName}:{$branch}") ?? $this->baseSha($fullName, $branch);
    }

    public function commitToNewBranch(int $installationId, string $fullName, string $baseSha, string $branch, array $files, string $message): string
    {
        return $this->recordCommit($fullName, $branch, $baseSha, array_keys($files), $message);
    }

    public function commitToBranch(int $installationId, string $fullName, string $branch, string $parentSha, array $files, string $message): string
    {
        return $this->recordCommit($fullName, $branch, $parentSha, array_keys($files), $message);
    }

    public function mergeCommit(int $installationId, string $fullName, string $branch, string $headSha, string $baseSha, array $tree, string $message): string
    {
        return $this->recordCommit($fullName, $branch, $headSha, array_values(array_filter(array_map(fn ($entry) => $entry['path'] ?? null, $tree))), $message);
    }

    public function updatePullRequestBranch(int $installationId, string $fullName, int $number, string $expectedHeadSha): void
    {
        $pr = $this->store->get("gh:pr:{$fullName}:{$number}");

        if ($pr) {
            $this->recordCommit($fullName, $pr['head'], $expectedHeadSha, [], 'Merge branch '.$pr['base'].' into '.$pr['head']);
        }
    }

    public function pullRequest(int $installationId, string $fullName, int $number): ?array
    {
        $pr = $this->store->get("gh:pr:{$fullName}:{$number}");

        if (! $pr) {
            return null;
        }

        return [
            'state' => $pr['state'],
            'merged' => $pr['merged'],
            'merged_at' => $pr['merged_at'],
            'merged_by' => $pr['merged_by'],
            'head_sha' => $this->branchHead($installationId, $fullName, $pr['head']),
            'head_ref' => $pr['head'],
            'base_ref' => $pr['base'],
            'draft' => $pr['draft'],
            'mergeable' => $pr['state'] === 'open' ? ! ($pr['conflicted'] ?? false) : null,
        ];
    }

    public function compare(int $installationId, string $fullName, string $base, string $head): array
    {
        $files = collect($this->branchCommits($fullName, $head))->flatMap(fn (array $commit) => $commit['files'])->unique()
            ->map(fn (string $path) => ['path' => $path, 'status' => in_array($path, DemoWorld::files($fullName), true) ? 'modified' : 'added', 'previous' => null, 'sha' => substr(sha1($path.$head), 0, 40)])
            ->values()->all();

        return ['merge_base' => $this->baseSha($fullName, $base), 'status' => 'ahead', 'files' => $files, 'complete' => true];
    }

    public function fileModes(int $installationId, string $fullName, string $sha): array
    {
        return collect(DemoWorld::files($fullName))->mapWithKeys(fn (string $path) => [$path => '100644'])->all();
    }

    public function reviewComments(int $installationId, string $fullName, int $number, int $reviewId): array
    {
        $review = collect($this->store->get("gh:pr:{$fullName}:{$number}")['reviews'] ?? [])->firstWhere('id', $reviewId);

        return $review['comments'] ?? [];
    }

    public function pullRequestReviews(int $installationId, string $fullName, int $number): array
    {
        return array_map(fn (array $review) => [
            'id' => $review['id'], 'state' => $review['state'], 'body' => $review['body'],
            'user' => ['login' => $review['login'], 'type' => 'User'], 'author_association' => 'MEMBER', 'submitted_at' => $review['submitted_at'],
        ], $this->store->get("gh:pr:{$fullName}:{$number}")['reviews'] ?? []);
    }

    public function pullRequestCodeComments(int $installationId, string $fullName, int $number): array
    {
        return [];
    }

    public function pullRequestConversation(int $installationId, string $fullName, int $number): array
    {
        return array_values(array_filter($this->store->get("gh:pr:{$fullName}:{$number}")['comments'] ?? [], fn (array $comment) => ($comment['from_pilot'] ?? false) === false));
    }

    public function collaboratorPermission(int $installationId, string $fullName, string $login): ?string
    {
        return $this->collaboratorAccess($installationId, $fullName, $login)['permission'] ?? null;
    }

    public function collaborators(int $installationId, string $fullName): array
    {
        if (DemoWorld::repositories()[$fullName]['newcomers'] ?? false) {
            return User::query()->whereNotNull('github_user_id')->get(['id', 'github_user_id', 'github_username'])
                ->map(fn (User $user) => ['id' => $user->github_user_id, 'login' => $user->github_username, 'permission' => 'admin'])->all();
        }

        return collect(DemoWorld::people())
            ->filter(fn (array $person) => $person['github'] !== null && isset($person['access'][$fullName]))
            ->map(fn (array $person) => ['id' => $person['github_id'], 'login' => $person['github'], 'permission' => $person['access'][$fullName]])
            ->values()->all();
    }

    public function collaboratorAccess(int $installationId, string $fullName, string $login): ?array
    {
        $person = collect($this->collaborators($installationId, $fullName))->firstWhere('login', $login);

        return $person ? ['id' => $person['id'], 'permission' => $person['permission']] : null;
    }

    public function dependabotAlerts(int $installationId, string $fullName): array
    {
        $fixed = $this->store->get("gh:alerts-fixed:{$fullName}", []);

        return collect(DemoWorld::alerts()[$fullName] ?? [])
            ->reject(fn (array $alert) => in_array($alert['number'], $fixed, true))
            ->map(fn (array $alert) => [...$alert, 'url' => DemoWorld::link('demo.external', ['kind' => 'github-alert', 'ref' => $fullName.'#'.$alert['number']])])
            ->values()->all();
    }

    public function checkRuns(int $installationId, string $fullName, string $sha): array
    {
        $commit = $this->store->get("gh:commit:{$sha}");

        // Commits Pilot didn't make (the default branch) have passed long ago.
        $finished = ! $commit || now()->timestamp - $commit['at'] >= $this->checkSeconds();
        $failing = $commit['failing'] ?? [];

        $runs = collect(DemoWorld::checks($fullName))->values()->map(fn (string $name, int $i) => [
            'id' => (int) (hexdec(substr(sha1($sha.$name), 0, 7)) + $i),
            'name' => $name,
            'status' => $finished ? 'completed' : ($i === 0 ? 'in_progress' : 'queued'),
            'conclusion' => $finished ? (in_array($name, $failing, true) ? 'failure' : 'success') : null,
            'app' => 'github-actions',
            'title' => $finished && in_array($name, $failing, true) ? $this->failureTitle($name) : '',
            'summary' => $finished && in_array($name, $failing, true) ? $this->failureSummary($name, $commit) : '',
            'text' => '',
        ]);

        // Remembered so the job's log can be written when someone opens it in Pilot's log viewer.
        foreach ($runs->where('conclusion', 'failure') as $run) {
            $this->store->put("gh:job:{$run['id']}", ['name' => $run['name'], 'summary' => $run['summary'], 'sha' => $sha]);
        }

        return $runs->all();
    }

    public function checkRunAnnotations(int $installationId, string $fullName, int $checkRunId): array
    {
        return [];
    }

    /** A short simulated job log for a failed check, shaped like a GitHub Actions log so the viewer shows real structure. */
    public function actionsJobLog(int $installationId, string $fullName, int $jobId): ?string
    {
        $job = $this->store->get("gh:job:{$jobId}");

        if (! $job) {
            return null;
        }

        $at = now()->subMinutes(3);
        $stamp = fn (int $seconds) => $at->copy()->addSeconds($seconds)->format('Y-m-d\TH:i:s.v\Z');
        $command = match (true) {
            str_contains($job['name'], 'Pint'), str_contains($job['name'], 'standards') => './vendor/bin/pint --test',
            str_contains($job['name'], 'PHPStan') => './vendor/bin/phpstan analyse --no-progress',
            str_contains($job['name'], 'Build') => 'npm run build',
            default => './vendor/bin/pest --parallel',
        };

        $lines = [
            $stamp(0).' Demo: simulated GitHub Actions log. Nothing ran.',
            $stamp(1).' Run actions/checkout@v4',
            $stamp(4).' HEAD is now at '.substr($job['sha'], 0, 7),
            $stamp(5).' Run composer install --no-interaction --prefer-dist',
            $stamp(31).' Generating optimized autoload files',
            $stamp(32).' $ '.$command,
            ...array_map(fn (string $line, int $i) => $stamp(40 + $i).' '.$line, explode('
', $job['summary']), array_keys(explode('
', $job['summary']))),
            $stamp(58).' Error: Process completed with exit code 1.',
        ];

        return implode('
', $lines);
    }

    public function commentOnPullRequest(int $installationId, string $fullName, int $number, string $body): void
    {
        $this->store->update("gh:pr:{$fullName}:{$number}", function ($pr) use ($body) {
            if (is_array($pr)) {
                $pr['comments'][] = ['id' => random_int(100000, 999999), 'body' => $body, 'user' => ['login' => 'lifna-pilot[bot]', 'type' => 'Bot'], 'author_association' => 'NONE', 'created_at' => now()->toIso8601String(), 'from_pilot' => true];
            }

            return $pr;
        }, null);
    }

    public function createIssue(int $installationId, string $fullName, string $title, string $body, array $labels = []): array
    {
        $number = $this->store->next("gh:issue:{$fullName}", 200);
        $this->store->push("gh:issues:{$fullName}", ['number' => $number, 'title' => $title, 'body' => $body, 'author' => 'lifna-pilot[bot]', 'labels' => [], 'assignees' => [], 'comments' => 0]);

        return ['number' => $number, 'url' => DemoWorld::link('demo.external', ['kind' => 'github-issue', 'ref' => $fullName.'#'.$number])];
    }

    public function openPullRequest(int $installationId, string $fullName, string $head, string $base, string $title, string $body, bool $draft = true): array
    {
        $number = $this->store->next("gh:pr-number:{$fullName}", $this->firstPullRequestNumber($fullName));

        $this->store->put("gh:pr:{$fullName}:{$number}", [
            'number' => $number, 'title' => $title, 'body' => $body, 'head' => $head, 'base' => $base, 'draft' => $draft,
            'state' => 'open', 'merged' => false, 'merged_at' => null, 'merged_by' => null, 'reviews' => [], 'comments' => [], 'opened_at' => now()->toIso8601String(),
        ]);

        return ['number' => $number, 'url' => self::pullRequestUrl($fullName, $number), 'draft' => $draft];
    }

    public function installationToken(int $installationId): string
    {
        throw new SimulatedIntegrationRefused('There are no GitHub tokens in a demonstration environment.');
    }

    public function jwt(): string
    {
        throw new SimulatedIntegrationRefused('There are no GitHub tokens in a demonstration environment.');
    }

    // The simulated host's own controls, used by the simulated pull request page and the seeder.

    public static function pullRequestUrl(string $fullName, int $number): string
    {
        return DemoWorld::link('demo.github.pull', ['owner' => Str::before($fullName, '/'), 'repo' => Str::after($fullName, '/'), 'number' => $number]);
    }

    /** The next $times pushes to this branch fail these checks (a person asked for it, or the scenario needs it). */
    public function failNextPush(string $fullName, string $branch, array $checks, int $times = 1): void
    {
        $this->store->put("gh:fail-next:{$fullName}:{$branch}", ['checks' => array_values($checks), 'times' => $times]);
    }

    /** Re-runs the checks on a branch's head commit, failing the given ones (none for a clean run). */
    public function rerunChecks(string $fullName, string $branch, array $failing = []): string
    {
        $sha = $this->branchHead(0, $fullName, $branch);
        $this->store->update("gh:commit:{$sha}", fn ($commit) => is_array($commit) ? [...$commit, 'failing' => array_values($failing), 'at' => now()->timestamp] : $commit, null);

        return $sha;
    }

    /** @return array<string, mixed>|null */
    public function storedPullRequest(string $fullName, int $number): ?array
    {
        return $this->store->get("gh:pr:{$fullName}:{$number}");
    }

    public function changePullRequest(string $fullName, int $number, callable $change): ?array
    {
        return $this->store->update("gh:pr:{$fullName}:{$number}", fn ($pr) => is_array($pr) ? $change($pr) : $pr, null);
    }

    /** @return array<string, mixed>|null */
    public function commit(string $sha): ?array
    {
        return $this->store->get("gh:commit:{$sha}");
    }

    /** @return list<array<string, mixed>> oldest first */
    public function branchCommits(string $fullName, string $branch): array
    {
        $commits = [];
        $sha = $this->store->get("gh:branch:{$fullName}:{$branch}");

        while ($sha && ($commit = $this->store->get("gh:commit:{$sha}")) && count($commits) < 50) {
            array_unshift($commits, [...$commit, 'sha' => $sha]);
            $sha = $commit['parent'] ?? null;
        }

        return $commits;
    }

    public function markAlertFixed(string $fullName, int $number): void
    {
        $this->store->update("gh:alerts-fixed:{$fullName}", fn ($fixed) => array_values(array_unique([...(array) $fixed, $number])));
    }

    public function checkSeconds(): int
    {
        return (int) max(3, round(3 * (float) config('pilot.demo.step_seconds')));
    }

    /** @param  list<string>  $files */
    public function recordCommit(string $fullName, string $branch, string $parent, array $files, string $message, ?int $at = null): string
    {
        $sha = sha1($fullName.$branch.$parent.$message.microtime().random_int(0, PHP_INT_MAX));
        // A branch Pilot hasn't named yet is set up as "*": the next pushes to any branch of the repository.
        $failKey = $this->store->get("gh:fail-next:{$fullName}:{$branch}") ? "gh:fail-next:{$fullName}:{$branch}" : "gh:fail-next:{$fullName}:*";
        $failNext = $this->store->get($failKey);
        $failing = $failNext['checks'] ?? [];
        if ($failNext && $failNext['times'] > 1) {
            $this->store->put($failKey, [...$failNext, 'times' => $failNext['times'] - 1]);
        } else {
            $this->store->forget($failKey);
        }

        $this->store->put("gh:commit:{$sha}", [
            'repo' => $fullName, 'branch' => $branch, 'parent' => $this->store->get("gh:commit:{$parent}") ? $parent : null,
            'message' => $message, 'files' => array_values($files), 'at' => $at ?? now()->timestamp, 'failing' => $failing,
        ]);
        $this->store->put("gh:branch:{$fullName}:{$branch}", $sha);

        return $sha;
    }

    private function baseSha(string $fullName, string $branch): string
    {
        return sha1('demo-base:'.$fullName.':'.$branch);
    }

    private function firstPullRequestNumber(string $fullName): int
    {
        return match ($fullName) {
            'Lifnaio/lifna-pilot' => 180,
            'Lifnaio/lifna-ui' => 44,
            'Lifnaio/lifna-core' => 610,
            default => 20,
        };
    }

    /** @return list<array<string, mixed>> */
    private function issues(string $fullName): array
    {
        return [...(DemoWorld::githubIssues()[$fullName] ?? []), ...$this->store->get("gh:issues:{$fullName}", [])];
    }

    private function issueSummary(string $fullName, array $issue): array
    {
        return [
            'number' => $issue['number'], 'title' => $issue['title'],
            'url' => DemoWorld::link('demo.external', ['kind' => 'github-issue', 'ref' => $fullName.'#'.$issue['number']]),
            'author' => $issue['author'], 'labels' => $issue['labels'], 'assignees' => $issue['assignees'], 'comments' => $issue['comments'],
            'updated_at' => now()->subHours(($issue['number'] % 9) + 1)->toIso8601String(),
        ];
    }

    private function failureTitle(string $check): string
    {
        return match (true) {
            str_contains($check, 'Pint'), str_contains($check, 'standards') => '2 files need formatting',
            str_contains($check, 'PHPStan') => '1 error',
            str_contains($check, 'Build') => 'Build failed',
            default => '1 test failed',
        };
    }

    private function failureSummary(string $check, ?array $commit): string
    {
        $file = collect($commit['files'] ?? [])->first(fn ($path) => str_ends_with($path, '.php')) ?? 'app/Services/Tasks/TaskTesting.php';

        return match (true) {
            str_contains($check, 'Pint'), str_contains($check, 'standards') => "{$file}: unary_operator_spaces, ordered_imports.\nRun ./vendor/bin/pint to fix.",
            str_contains($check, 'PHPStan') => "{$file}:42 Call to an undefined method App\\Models\\Task::latestTestRun().",
            str_contains($check, 'Build') => 'resources/views/components/side-panel.blade.php: unknown component <x-lifna::rail-item>.',
            default => "FAILED Tests\\Feature\\TaskTestingTest > a fail returns the task to Implement\nExpected status [implementing] but got [pr_open].",
        };
    }
}
