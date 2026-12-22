<?php

namespace App\Services\Tasks;

use App\Models\Task;
use App\Services\GitHub\GitHubApp;
use App\Services\Repositories\ComposerLocks;
use App\Services\Workflows\WorkflowService;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Lets the agent see whether the task's open pull request still merges into its base branch and
 * which files both sides changed, and ask Pilot to bring the base branch in (decision A17). The
 * agent only asks: Pilot does the merge after the reply, under the same workflow option and
 * approver rule as when it notices conflicts by itself, so nothing a model writes pushes alone.
 */
class PullRequestConflicts
{
    public const STATUS_TOOL = 'read_merge_status';

    public const RESOLVE_TOOL = 'resolve_conflicts';

    private Task $task;

    private bool $read = false;

    /** @var array{head_sha: string, base: string, base_sha: string}|null */
    private ?array $asked = null;

    public function __construct(
        private readonly GitHubApp $github,
        private readonly ConflictResolver $resolver,
        private readonly WorkflowService $workflows,
    ) {}

    /** Starts a fresh reply, or returns null when the task has no open GitHub pull request. */
    public function start(Task $task): ?static
    {
        $this->asked = null;
        $task = $task->conflictedLeg();

        if (! $task->hasOpenPullRequest() || ! $task->repository?->installation || $task->repository->isGitLab() || ! $this->github->isConfigured()) {
            return null;
        }

        $this->task = $task;
        $this->read = false;

        return $this;
    }

    /** @return list<array<string, mixed>> */
    public function definitions(): array
    {
        return [
            [
                'name' => self::STATUS_TOOL,
                'description' => 'See whether this task\'s open pull request still merges into its base branch: what GitHub says, the files both branches changed since they split (where conflicts are), and whether Pilot can resolve them. Use it whenever the team mentions merge conflicts, rebasing or a branch being out of date, rather than guessing or asking which files conflict. Takes no input.',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass],
            ],
            [
                'name' => self::RESOLVE_TOOL,
                'description' => 'Ask Pilot to resolve this pull request\'s merge conflicts: after your reply it merges the base branch into the pull request\'s branch as one merge commit, writing the files both sides changed and regenerating composer.lock with Composer. It never rebases, force-pushes or merges into the base branch. Use it when the team asks for conflicts to be resolved or the base branch to be brought in. Takes no input. Don\'t write a plan in the same reply.',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass],
            ],
        ];
    }

    public function handles(string $tool): bool
    {
        return in_array($tool, [self::STATUS_TOOL, self::RESOLVE_TOOL], true);
    }

    /** @return array{content: string, error: bool} */
    public function run(string $tool): array
    {
        $this->read = true;
        $number = (int) $this->task->pull_request_number;

        try {
            $survey = $this->resolver->survey($this->task);
        } catch (PlanImplementationFailed $e) {
            return ['content' => $e->getMessage(), 'error' => true];
        } catch (Throwable $e) {
            Log::info('Could not read merge status', ['task_id' => $this->task->id, 'error' => $e->getMessage()]);

            return ['content' => "Pilot couldn't read how pull request #{$number} stands against its base branch from GitHub just now.", 'error' => true];
        }

        return $tool === self::RESOLVE_TOOL ? $this->resolve($survey) : ['content' => $this->describe($survey), 'error' => false];
    }

    /** What the agent asked for in this reply, for Pilot to act on once the reply is saved. */
    public function asked(): ?array
    {
        return $this->asked;
    }

    /** Short summary of what this reply read, for the team to see. */
    public function summary(): ?string
    {
        return $this->read ? 'read the merge status' : null;
    }

    /** @param array<string, mixed> $survey */
    private function describe(array $survey): string
    {
        $number = (int) $this->task->pull_request_number;
        $base = $survey['base'];

        $text = "Pull request #{$number} ({$this->task->branch} into {$base}): ".match ($survey['mergeable']) {
            true => 'GitHub says it merges cleanly.',
            false => 'GitHub says it has merge conflicts.',
            default => 'GitHub is still working out whether it merges.',
        };

        if ($survey['state'] === 'up_to_date') {
            return $text."\nThe branch already holds everything on {$base}.";
        }

        $text .= "\n{$base} has ".count($survey['base_changes']).' changed '.(count($survey['base_changes']) === 1 ? 'file' : 'files').' this branch doesn\'t have yet.';

        if ($survey['both'] === []) {
            return $text.($survey['blocker'] !== null
                ? "\nPilot can't bring {$base} in: {$survey['blocker']}"
                : "\nNo file was changed on both sides, so there is nothing to resolve by hand. ".self::RESOLVE_TOOL." brings {$base} in with GitHub's Update branch.");
        }

        $text .= "\nChanged on both sides since the branches split, so these are where any conflicts are:\n"
            .collect($survey['both'])->map(fn ($path) => "- {$path}".(ComposerLocks::isLock($path) ? ' (never merged by hand: Pilot takes '.$base.'\'s copy and has Composer update the packages this pull request changed)' : ''))->implode("\n");

        return $text."\n".($survey['blocker'] !== null
            ? "Pilot can't resolve these: {$survey['blocker']}"
            : 'Pilot can resolve these. Call '.self::RESOLVE_TOOL.' when the team wants it done.');
    }

    /**
     * @param  array<string, mixed>  $survey
     * @return array{content: string, error: bool}
     */
    private function resolve(array $survey): array
    {
        $base = $survey['base'];

        if ($survey['state'] === 'up_to_date') {
            return ['content' => "The branch already holds everything on {$base}, so there is nothing to resolve.", 'error' => false];
        }

        if ($survey['blocker'] !== null) {
            return ['content' => "Pilot can't do this, so tell the team why and what a person needs to do: {$survey['blocker']}", 'error' => true];
        }

        $this->asked = ['head_sha' => $survey['head_sha'], 'base' => $base, 'base_sha' => $survey['base_sha']];

        return ['content' => $this->workflows->settingsFor($this->task)->resolveConflicts
            ? "Pilot will merge {$base} into {$this->task->branch} as soon as this reply is sent, and report in this chat when the commit is pushed or why it couldn't. Tell the team that briefly, and don't describe manual steps."
            : "This task's workflow leaves merge conflicts to people, so Pilot won't start by itself. It shows a Resolve conflicts button on the merge conflicts notice in this chat, for someone who can approve plans to press. Tell the team that briefly.", 'error' => false];
    }
}
