<?php

namespace App\Http\Controllers\Demo;

use App\Http\Controllers\Controller;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Services\Demo\DemoClock;
use App\Services\Demo\DemoStore;
use App\Services\Demo\DemoWorld;
use App\Services\Demo\Simulated\DemoGitHubApp;
use App\Services\Repositories\RepositoryAccess;
use App\Services\Tasks\PullRequestFeedback;
use App\Services\Tasks\PullRequestSync;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Throwable;

/**
 * The simulated pull request page of a demonstration environment (decision A56). Merging, reviews
 * and check results happen here, as they would on GitHub, and reach Pilot through the same code
 * that handles GitHub's webhooks, so what follows in the task is the real behaviour.
 */
class SimulatedGitHubController extends Controller
{
    public const ACTIONS = ['merge', 'close', 'ready', 'approve', 'request-changes', 'checks-pass', 'checks-fail'];

    public function __construct(
        private readonly DemoGitHubApp $github,
        private readonly DemoStore $store,
        private readonly RepositoryAccess $access,
    ) {}

    public function show(Request $request, string $owner, string $repo, int $number): View
    {
        [$fullName, $pr, $task] = $this->find($request, $owner, $repo, $number);
        $commits = $this->github->branchCommits($fullName, $pr['head']);
        $head = end($commits) ?: null;

        return view('demo.github-pull', [
            'fullName' => $fullName,
            'number' => $number,
            'pr' => $pr,
            'task' => $task,
            'commits' => $commits,
            'checks' => $head ? $this->github->checkRuns(0, $fullName, $head['sha']) : [],
            'files' => $this->github->compare(0, $fullName, $pr['base'], $pr['head'])['files'],
            'myAccess' => DemoWorld::accessOf($request->user(), $fullName),
        ]);
    }

    public function act(Request $request, string $owner, string $repo, int $number, string $action): RedirectResponse
    {
        [$fullName, $pr, $task] = $this->find($request, $owner, $repo, $number);
        $access = DemoWorld::accessOf($request->user(), $fullName);
        $canWrite = in_array($access, ['write', 'admin'], true);

        // The simulated host keeps GitHub's own rules: reviewers need read access, everything else write access.
        abort_unless(in_array($action, ['approve', 'request-changes'], true) ? $access !== null : $canWrite, 403);
        abort_if($pr['state'] !== 'open' && $action !== 'checks-pass' && $action !== 'checks-fail', 422, 'This pull request is closed.');

        $repositoryId = (int) DemoWorld::repositories()[$fullName]['id'];
        $login = DemoWorld::people()[DemoWorld::personOf($request->user())]['github'] ?? 'someone';

        $message = match ($action) {
            'merge' => $this->close($fullName, $number, $repositoryId, $login, merged: true),
            'close' => $this->close($fullName, $number, $repositoryId, $login, merged: false),
            'ready' => $this->ready($fullName, $number, $repositoryId),
            'approve', 'request-changes' => $this->review($request, $fullName, $pr, $number, $repositoryId, $login, $action),
            'checks-pass', 'checks-fail' => $this->checks($fullName, $pr, $task, $action === 'checks-fail'),
        };

        return back()->with('status', $message);
    }

    private function close(string $fullName, int $number, int $repositoryId, string $login, bool $merged): string
    {
        $at = now()->toIso8601String();
        $this->github->changePullRequest($fullName, $number, fn (array $pr) => [...$pr, 'state' => 'closed', 'merged' => $merged, 'merged_at' => $merged ? $at : null, 'merged_by' => $merged ? $login : null]);
        app(PullRequestSync::class)->closed($repositoryId, $number, $merged, $merged ? $at : null, $login);

        return $merged ? 'Merged. The task has been told.' : 'Closed without merging. The task has been told.';
    }

    private function ready(string $fullName, int $number, int $repositoryId): string
    {
        $this->github->changePullRequest($fullName, $number, fn (array $pr) => [...$pr, 'draft' => false]);
        app(PullRequestSync::class)->draftChanged($repositoryId, $number, false);

        return 'Marked ready for review.';
    }

    /** @param  array<string, mixed>  $pr */
    private function review(Request $request, string $fullName, array $pr, int $number, int $repositoryId, string $login, string $action): string
    {
        $validated = $request->validate(['body' => [$action === 'request-changes' ? 'required' : 'nullable', 'string', 'max:2000']]);
        $review = [
            'id' => $this->store->next('gh:review-id', 5_000_001),
            'state' => $action === 'approve' ? 'APPROVED' : 'CHANGES_REQUESTED',
            'body' => trim((string) ($validated['body'] ?? '')),
            'login' => $login,
            'comments' => [],
            'submitted_at' => now()->toIso8601String(),
        ];
        $this->github->changePullRequest($fullName, $number, fn (array $stored) => [...$stored, 'reviews' => [...($stored['reviews'] ?? []), $review]]);

        app(PullRequestFeedback::class)->review([
            'action' => 'submitted',
            'review' => ['id' => $review['id'], 'state' => strtolower($review['state']), 'body' => $review['body'], 'user' => ['login' => $login, 'type' => 'User'], 'author_association' => 'MEMBER'],
            'repository' => ['id' => $repositoryId, 'full_name' => $fullName],
            'pull_request' => ['number' => $number, 'head' => ['ref' => $pr['head']]],
        ]);

        return $action === 'approve' ? 'Review submitted: approved.' : 'Review submitted: changes requested.';
    }

    /** @param  array<string, mixed>  $pr */
    private function checks(string $fullName, array $pr, ?Task $task, bool $fail): string
    {
        $failing = $fail ? [DemoWorld::checks($fullName)[1] ?? DemoWorld::checks($fullName)[0]] : [];
        $sha = $this->github->rerunChecks($fullName, $pr['head'], $failing);

        // As GitHub would send check_suite completed once the run finishes, in the background after this page has answered.
        if ($task) {
            $taskId = $task->id;
            $repositoryId = $task->project_repository_id;
            app()->terminating(function () use ($taskId, $repositoryId, $sha) {
                DemoClock::wait($this->github->checkSeconds() + 0.5);
                try {
                    $task = RepositoryAccess::unrestricted(fn () => Task::find($taskId));
                    $task = $task?->legIn($repositoryId) ?? $task;
                    $task && app(PullRequestFeedback::class)->checkHead($task, $sha);
                } catch (Throwable $e) {
                    Log::warning('Simulated check result was not delivered', ['task_id' => $taskId, 'error' => $e->getMessage()]);
                }
            });
        }

        return $fail ? 'Checks re-run. One will fail.' : 'Checks re-run. They will pass.';
    }

    /**
     * The pull request, and the task it belongs to. Only someone who can see that task (every
     * repository it works on) may open the page, so the simulated host leaks no more than Pilot.
     *
     * @return array{0: string, 1: array<string, mixed>, 2: ?Task}
     */
    private function find(Request $request, string $owner, string $repo, int $number): array
    {
        $fullName = $owner.'/'.$repo;
        $pr = $this->github->storedPullRequest($fullName, $number);
        $info = DemoWorld::repositories()[$fullName] ?? null;
        abort_unless($pr && $info, 404);

        $task = RepositoryAccess::unrestricted(fn () => Task::forGitHubPullRequest((int) $info['id'], $number)->first());

        if ($task) {
            abort_unless($this->access->canSeeTask($request->user(), $task), 404);
        } else {
            $repository = RepositoryAccess::unrestricted(fn () => ProjectRepository::query()->where('github_repository_id', $info['id'])->with('project.organisation')->first());
            abort_unless($repository && $repository->project->organisation->roleOf($request->user()) && DemoWorld::accessOf($request->user(), $fullName), 404);
        }

        return [$fullName, $pr, $task];
    }
}
