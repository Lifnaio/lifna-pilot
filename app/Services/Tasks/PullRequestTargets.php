<?php

namespace App\Services\Tasks;

use App\Models\ProjectRepository;
use App\Models\Scopes\RepositoryAccessScope;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\TaskRepository;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Repositories\GitProviders;
use App\Services\Repositories\RepositoryUnavailable;
use App\Services\Workflows\WorkflowService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Lets a plan add its commits to a pull request somebody else opened (A75). The agent only proposes it: Pilot looks the
 * pull request up itself, a person approves the plan by confirming that pull request and branch, and from then on the
 * task follows it as it would its own.
 */
class PullRequestTargets
{
    public function __construct(
        private readonly LinkedPullRequests $linked,
        private readonly GitProviders $providers,
        private readonly WorkflowService $workflows,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * What the agent's <add_to> names, as Pilot finds it, or null when the plan is for the task's own pull request.
     *
     * @return array<string, mixed>|null
     */
    public function propose(Task $task, string $named): ?array
    {
        [$leg, $number, $refused] = $this->find($task, $named);

        if ($refused) {
            return $refused;
        }

        return $leg->hasOpenPullRequest() && $leg->pull_request_number === $number ? null : $this->look($task, $leg, $number);
    }

    /**
     * The pull request whose code the plan needs, as the agent's <builds_on> names it (A77), or null when the code is
     * already where Pilot starts from: that pull request has merged, or the task's own is open and holds the work so far.
     *
     * @return array<string, mixed>|null
     */
    public function foundation(Task $task, string $named): ?array
    {
        [$leg, $number, $refused] = $this->find($task, $named);

        return $refused ?? ($leg->hasOpenPullRequest() ? null : $this->lookBeneath($task, $leg->repository, $number));
    }

    /**
     * The same for a plan written earlier, as it is now, or null once its code has merged.
     *
     * @return array<string, mixed>|null
     */
    public function foundationNow(TaskPlan $plan): ?array
    {
        $repository = $plan->task->legs()->first(fn (Task $each) => $each->project_repository_id === ($plan->builds_on['repository_id'] ?? null))?->repository;

        return $repository && $plan->builds_on['number'] ? $this->lookBeneath($plan->task, $repository, (int) $plan->builds_on['number']) : $plan->builds_on;
    }

    /**
     * @return array{0: ?Task, 1: ?int, 2: array<string, mixed>|null} the task in that repository, the number, and why not if it can't be used
     */
    private function find(Task $task, string $named): array
    {
        // The number on its own, after the repository's name, or as a link: agents write all three.
        $found = preg_match('~^[\s`]*(?:https?://[^/\s]+/)?(?:([\w.-]+(?:/[\w.-]+)+?)\s*)?(?:[#!]|/pull/|/-/merge_requests/)([1-9][0-9]{0,8})[\s`]*$~', $named, $match) === 1;
        $number = $found ? (int) $match[2] : null;
        $legs = $task->legs();
        $leg = match (true) {
            ! $found => null,
            $match[1] === '' => $legs->first(fn (Task $each) => $each->project_repository_id === $task->project_repository_id),
            default => $legs->first(fn (Task $each) => strcasecmp((string) $each->repository?->full_name, $match[1]) === 0),
        };

        // Kept as a refusal: dropping it would quietly start from, or send the work to, somewhere other than the plan says.
        return [$leg, $number, $leg?->repository ? null
            : $this->refused(null, $number, $found ? 'It isn\'t in one of this task\'s repositories.' : 'The plan doesn\'t say clearly which one it means.')];
    }

    /** The target as it is now, since a pull request can close or move while a plan waits. */
    public function again(TaskPlan $plan): array
    {
        $leg = $plan->task->legs()->first(fn (Task $each) => $each->project_repository_id === ($plan->target['repository_id'] ?? null));

        return $leg && $plan->target['number'] ? $this->look($plan->task, $leg, (int) $plan->target['number']) : $plan->target;
    }

    /**
     * The task follows this pull request from now on. Called with the plan's approval, in the same transaction.
     *
     * @throws InvalidArgumentException
     */
    public function follow(TaskPlan $plan, User $actor): void
    {
        $task = $plan->task;
        $target = $plan->target;
        $leg = $task->legs()->first(fn (Task $each) => $each->project_repository_id === $target['repository_id'])
            ?? throw new InvalidArgumentException('That repository is no longer on this task.');

        // Locked here, so two tasks approved at the same moment can't both take the pull request.
        ProjectRepository::query()->whereKey($leg->project_repository_id)->lockForUpdate()->first();

        if ($this->followedElsewhere($task, $leg->repository, $target['number'])) {
            throw new InvalidArgumentException('Another Pilot task already works on that pull request.');
        }

        $before = $leg->hasOpenPullRequest() ? $leg->pull_request_number : null;
        // The task moves on once every repository has been written, as when Pilot opens pull requests itself.
        $leg->buildingAcross = true;
        $leg->update([
            'status' => Task::STATUS_PR_OPEN, 'branch' => $target['branch'], 'pull_request_number' => $target['number'], 'pull_request_url' => $target['url'],
            'pull_request_draft' => $target['draft'], 'pull_request_author' => $target['author'], 'pull_request_followed_at' => now(),
            'pull_request_reviews' => null, 'checks_state' => null, 'checks_sha' => null, 'checks_failing' => null, 'checks_ignored' => null,
            // As when Pilot opens one: ticket comments from now on are feedback on this pull request.
            ...($before === null && ! $task->hasOpenPullRequest() && $task->source === Task::SOURCE_JIRA ? ['jira_comments_since' => now()] : []),
        ]);

        $sign = $leg->repository->isGitLab() ? '!' : '#';
        $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE,
            'body' => "This task now follows [{$sign}{$target['number']}]({$target['url']}), which {$target['author']} opened. Pilot adds its commits to `{$target['branch']}`."
                .($before ? " {$sign}{$before} stays open and Pilot no longer follows it. Close it when you no longer need it." : '')]);
        $this->audit->record($task->project->organisation, $actor, 'task.pull_request_followed', $task, array_filter([
            'pull_request' => $target['number'], 'branch' => $target['branch'], 'repository_id' => $target['repository_id'], 'instead_of' => $before,
        ]));
    }

    /** @return array<string, mixed> */
    private function look(Task $task, Task $leg, int $number): array
    {
        $repository = $leg->repository;

        if (! $this->linked->start($task)?->names($repository, $number)) {
            return $this->refused($repository, $number, 'Nobody has linked or named it in the chat.');
        }

        try {
            $provider = $this->providers->for($repository);
            $pr = $provider->pullRequest($repository, $number);
            // Only a branch in this repository has protection here to ask about.
            $protected = $pr !== null && ! $pr['fork'] && $pr['state'] === 'open' && $provider->isProtected($repository, $pr['head_ref']);
        } catch (RepositoryUnavailable|RequestException|ConnectionException $e) {
            Log::info('Could not look up the pull request a plan adds to', ['task_id' => $task->id, 'error' => $e->getMessage()]);

            return $this->refused($repository, $number, 'Pilot couldn\'t look it up just now. Try again in a moment.', temporary: true);
        }

        if ($pr === null) {
            return $this->refused($repository, $number, "It doesn't exist in {$repository->full_name}.");
        }

        return [
            'repository_id' => $repository->id, 'number' => $number, 'title' => $pr['title'], 'author' => $pr['author'], 'url' => $pr['url'], 'draft' => $pr['draft'],
            'branch' => $pr['head_ref'], 'base' => $pr['base_ref'],
            'temporary' => false,
            'blocked' => match (true) {
                $pr['state'] !== 'open' => "It is {$pr['state']}.",
                $pr['fork'] => 'Its branch is in a fork, where Pilot can\'t push.',
                in_array($pr['head_ref'], [$repository->default_branch, $repository->pullRequestBase()], true) => "Its branch, {$pr['head_ref']}, is one other work is based on, so Pilot never pushes to it.",
                $protected => "Its branch, {$pr['head_ref']}, is protected.",
                $repository->isGitLab() && (bool) $repository->gitlabConnection?->onlyReads() => 'The GitLab token linked to this repository can only read.',
                ! $this->workflows->settingsFor($task)->build => 'This task\'s workflow is investigation only.',
                $leg->leg?->status === Task::STATUS_MERGED => 'This task\'s work in that repository has already merged.',
                $this->followedElsewhere($task, $repository, $number) => 'Another Pilot task already works on it.',
                default => null,
            },
        ];
    }

    /** @return array<string, mixed>|null */
    private function lookBeneath(Task $task, ProjectRepository $repository, int $number): ?array
    {
        if (! $this->linked->start($task)?->names($repository, $number)) {
            return [...$this->refused($repository, $number, 'Nobody has named it in the chat, so Pilot hasn\'t read it.'), 'unnamed' => true];
        }

        try {
            $pr = $this->providers->for($repository)->pullRequest($repository, $number);
        } catch (RepositoryUnavailable|RequestException|ConnectionException $e) {
            Log::info('Could not look up the pull request a plan builds on', ['task_id' => $task->id, 'error' => $e->getMessage()]);

            return $this->refused($repository, $number, 'Pilot couldn\'t look it up just now. Try again in a moment.', temporary: true);
        }

        if ($pr === null) {
            return $this->refused($repository, $number, "It doesn't exist in {$repository->full_name}.");
        }

        return $pr['state'] === 'merged' ? null : [
            'repository_id' => $repository->id, 'number' => $number, 'title' => $pr['title'], 'author' => $pr['author'], 'url' => $pr['url'], 'branch' => $pr['head_ref'],
            'base' => $repository->pullRequestBase(), 'temporary' => false,
            'blocked' => match (true) {
                $pr['state'] !== 'open' => 'It was closed without merging.',
                $pr['fork'] => 'Its branch is in a fork, so Pilot can start from it only once it has merged.',
                default => null,
            },
        ];
    }

    private function followedElsewhere(Task $task, ProjectRepository $repository, int $number): bool
    {
        $open = fn ($query) => $query->whereNotIn('status', Task::FINISHED);

        return $open(Task::query()->withoutGlobalScopes([RepositoryAccessScope::class])
            ->where('project_repository_id', $repository->id)->where('pull_request_number', $number)->whereKeyNot($task->id))->exists()
            || TaskRepository::query()->where('project_repository_id', $repository->id)->where('pull_request_number', $number)->where('task_id', '!=', $task->id)
                ->whereIn('task_id', $open(Task::query()->withoutGlobalScopes([RepositoryAccessScope::class]))->select('id'))->exists();
    }

    /** @return array<string, mixed> */
    private function refused(?ProjectRepository $repository, ?int $number, string $why, bool $temporary = false): array
    {
        return ['repository_id' => $repository?->id, 'number' => $number, 'title' => null, 'author' => null, 'url' => null, 'draft' => false, 'branch' => null, 'base' => null, 'temporary' => $temporary, 'blocked' => $why];
    }
}
