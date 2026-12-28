<?php

namespace App\Services\Tasks;

use App\Models\Task;
use App\Models\TaskMessage;
use App\Services\AuditLogger;
use App\Services\GitHub\ChecksAccess;
use App\Services\GitHub\GitHubApp;
use App\Services\Workflows\WorkflowService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Brings activity on Pilot's own pull requests into the task: reviews, comments and failed checks.
 * Each one becomes a chat message the agent answers, usually with a follow-up plan. A plan for a
 * review or comment waits for a person's approval; one that only fixes failed checks is approved
 * automatically (decision A17). The text is written on GitHub, outside
 * Pilot's approval rules, so it is kept marked as untrusted all the way to the model.
 */
class PullRequestFeedback
{
    /** People who can push to the repository. Anyone else's comments are ignored, so drive-by comments on public repositories can't spend the team's budget. */
    /** Failed CI runs Pilot will answer on its own per pull request before leaving it to people. */
    private const MAX_COMMENT_CHARS = 4000;

    /** Closes a report of failed checks that Pilot won't act on, in the workflow's case and for checks ignored before. */
    public const LEFT_TO_PEOPLE = '_Pilot leaves this to people: ';

    public function __construct(
        private readonly GitHubApp $github,
        private readonly TaskService $tasks,
        private readonly AuditLogger $audit,
        private readonly ConflictResolver $conflicts,
        private readonly WorkflowService $workflows,
        private readonly PullRequestAuthors $authors,
        private readonly PullRequestChecks $checks,
        private readonly ChecksAccess $access,
    ) {}

    /** @param array<string, mixed> $payload a pull_request_review webhook */
    public function review(array $payload): ?TaskMessage
    {
        $review = (array) ($payload['review'] ?? []);

        $action = $payload['action'] ?? null;

        if (! in_array($action, ['submitted', 'dismissed'], true)) {
            return null;
        }

        $task = $this->openTask((int) data_get($payload, 'repository.id'), (int) data_get($payload, 'pull_request.number'), data_get($payload, 'pull_request.head.ref'));

        if (! $task || ! $this->trusted($review, $task)) {
            return null;
        }

        $this->recordReviewState($task, $action, $review);

        if ($action === 'dismissed') {
            return null;
        }

        $comments = [];
        try {
            $comments = $this->github->reviewComments((int) $task->repository->installation->installation_id, $task->repository->full_name, $task->pull_request_number, (int) $review['id']);
        } catch (Throwable $e) {
            Log::info('Could not read review comments', ['task_id' => $task->id, 'error' => $e->getMessage()]);
        }

        $text = $this->reviewText($task, $review, $comments);

        return $text === null ? null : $this->record($task, 'review:'.$review['id'], $text, ask: $this->workflows->settingsFor($task)->answerReviews);
    }

    /**
     * A review as it reads in the chat, or null when there is nothing to act on.
     *
     * @param  array<string, mixed>  $review
     * @param  list<array{path: string, line: ?int, body: string}>  $comments
     */
    private function reviewText(Task $task, array $review, array $comments): ?string
    {
        $body = trim((string) ($review['body'] ?? ''));
        $state = strtolower((string) ($review['state'] ?? ''));

        // An approval or empty review with nothing to act on doesn't need the agent.
        if ($body === '' && $comments === []) {
            return null;
        }

        $who = '@'.(data_get($review, 'user.login') ?: 'someone');
        $heading = match ($state) {
            'changes_requested' => "{$who} requested changes",
            'approved' => "{$who} approved, with comments",
            default => "{$who} reviewed",
        };

        $text = "**{$heading}** on [pull request #{$task->pull_request_number}]({$task->pull_request_url})".$this->where($task).'.';

        if ($body !== '') {
            $text .= "\n\n".$this->quote($body);
        }

        foreach (array_slice($comments, 0, 30) as $comment) {
            $where = $comment['path'] !== '' ? '`'.$comment['path'].'`'.($comment['line'] ? " line {$comment['line']}" : '') : 'General';
            $text .= "\n\n**{$where}:**\n".$this->quote($comment['body']);
        }

        return $this->unanswered($text, $task);
    }

    /**
     * Brings in every review and comment on the pull request that hasn't reached the chat yet, for
     * when GitHub didn't send the webhook (events not subscribed, a lost delivery). Called with the
     * regular pull request check, so comments arrive within minutes either way. The agent is asked
     * once for the lot. Returns how many were brought in.
     */
    public function catchUp(Task $task): int
    {
        $task->loadMissing('repository.installation', 'project.organisation');
        $installationId = (int) $task->repository->installation->installation_id;
        $fullName = $task->repository->full_name;

        try {
            $reviews = $this->github->pullRequestReviews($installationId, $fullName, $task->pull_request_number);
            $code = collect($this->github->pullRequestCodeComments($installationId, $fullName, $task->pull_request_number));
            $conversation = $this->github->pullRequestConversation($installationId, $fullName, $task->pull_request_number);
        } catch (Throwable $e) {
            Log::info('Could not read pull request comments', ['task_id' => $task->id, 'error' => $e->getMessage()]);

            return 0;
        }

        // On a pull request somebody else opened, what was said before the task followed it was settled without Pilot.
        $since = $task->pull_request_followed_at;
        $old = fn (?string $at) => $since !== null && $at !== null && Carbon::parse($at)->lt($since);

        $known = $task->messages()->where('source', TaskMessage::SOURCE_GITHUB)->whereNotNull('external_id')->pluck('external_id')->flip();
        $new = collect();

        foreach ($reviews as $review) {
            if ($old($review['submitted_at']) || isset($known['review:'.$review['id']]) || ! in_array($review['state'], ['approved', 'changes_requested', 'commented'], true)) {
                continue;
            }

            $comments = $code->where('review_id', $review['id'])->values()->all();

            if (($text = $this->reviewText($task, $review, $comments)) !== null && $this->trusted($review, $task)) {
                $new->push(['at' => (string) $review['submitted_at'], 'id' => 'review:'.$review['id'], 'text' => $text]);
            }
        }

        foreach ($conversation as $comment) {
            if ($old($comment['created_at']) || isset($known['comment:'.$comment['id']]) || trim($comment['body']) === '') {
                continue;
            }

            if ($this->trusted($comment, $task)) {
                $new->push(['at' => (string) $comment['created_at'], 'id' => 'comment:'.$comment['id'], 'text' => $this->commentText($task, $comment)]);
            }
        }

        $recorded = $new->sortBy('at')->filter(fn (array $item) => $this->record($task, $item['id'], $item['text'], ask: false) !== null)->count();

        if ($recorded > 0 && $this->workflows->settingsFor($task)->answerReviews && ! $this->busy($task)) {
            $this->tasks->askAgent($task);
        }

        return $recorded;
    }

    /**
     * Where each reviewer stands, so the task can say the pull request is approved and ready for a
     * person to merge. Pilot only flags it; merging stays with people on GitHub.
     *
     * @param  array<string, mixed>  $review
     */
    private function recordReviewState(Task $task, string $action, array $review): void
    {
        $login = (string) data_get($review, 'user.login', '');
        $state = strtolower((string) ($review['state'] ?? ''));

        if ($login === '') {
            return;
        }

        if ($action === 'dismissed') {
            $task->forgetReview($login);
        } elseif (in_array($state, [Task::REVIEW_APPROVED, Task::REVIEW_CHANGES_REQUESTED], true)) {
            $task->recordReview($login, $state, $review['submitted_at'] ?? null);
        } else {
            return;
        }

        $this->audit->record($task->project->organisation, null, 'task.pull_request_review', $task, [
            'pull_request' => $task->pull_request_number,
            'reviewer' => $login,
            'state' => $action === 'dismissed' ? 'dismissed' : $state,
        ]);
    }

    /** @param array<string, mixed> $payload an issue_comment webhook */
    public function comment(array $payload): ?TaskMessage
    {
        $comment = (array) ($payload['comment'] ?? []);

        // Issue comments arrive for issues too; only those on a pull request matter here.
        if (($payload['action'] ?? null) !== 'created' || ! data_get($payload, 'issue.pull_request')) {
            return null;
        }

        $task = $this->openTask((int) data_get($payload, 'repository.id'), (int) data_get($payload, 'issue.number'));

        if (! $task || trim((string) ($comment['body'] ?? '')) === '' || ! $this->trusted($comment, $task)) {
            return null;
        }

        return $this->record($task, 'comment:'.$comment['id'], $this->commentText($task, $comment), ask: $this->workflows->settingsFor($task)->answerReviews);
    }

    /** @param array<string, mixed> $comment */
    private function commentText(Task $task, array $comment): string
    {
        $who = '@'.(data_get($comment, 'user.login') ?: 'someone');

        return $this->unanswered("**{$who} commented** on [pull request #{$task->pull_request_number}]({$task->pull_request_url}).\n\n".$this->quote(trim((string) $comment['body'])), $task);
    }

    /** @param array<string, mixed> $payload a check_suite webhook */
    public function checkSuite(array $payload): ?TaskMessage
    {
        return ($payload['action'] ?? null) === 'completed'
            ? $this->checksFinished($payload, (array) ($payload['check_suite'] ?? []))
            : null;
    }

    /**
     * GitHub Actions also reports each finished workflow run. Apps aren't always sent other apps'
     * check suites, so this is a second route to the same check.
     *
     * @param  array<string, mixed>  $payload  a workflow_run webhook
     */
    public function workflowRun(array $payload): ?TaskMessage
    {
        return ($payload['action'] ?? null) === 'completed'
            ? $this->checksFinished($payload, (array) ($payload['workflow_run'] ?? []))
            : null;
    }

    /**
     * Reads the checks on the pull request's latest commit, keeps the task's checks state up to
     * date, and once every check has finished with a failure, brings the failures into the chat.
     * The agent answers, and a plan that only fixes them is approved automatically (A17), every time
     * until the checks pass. Called from webhooks and from the regular check, so
     * a missed or never-sent webhook can't hide a failure.
     */
    public function checkHead(Task $task, string $sha): ?TaskMessage
    {
        $task->loadMissing('repository.installation', 'project.organisation');
        $repository = $task->repository;
        $installationId = (int) $repository->installation->installation_id;

        try {
            $runs = collect($this->github->checkRuns($installationId, $repository->full_name, $sha));
        } catch (RequestException $e) {
            if (in_array($e->response->status(), [403, 404], true) && ! GitHubApp::isRateLimited($e->response)) {
                $this->access->look($repository->installation);
                $task->update(['checks_state' => Task::CHECKS_UNREADABLE, 'checks_sha' => $sha, 'checks_failing' => null]);
            }
            Log::info('Could not read checks', ['task_id' => $task->id, 'status' => $e->response->status()]);

            return null;
        } catch (Throwable $e) {
            Log::info('Could not read checks', ['task_id' => $task->id, 'error' => $e->getMessage()]);

            return null;
        }

        $failed = $runs->filter(fn ($run) => in_array($run['conclusion'], PullRequestChecks::FAILED_CONCLUSIONS, true))->values();
        $running = $runs->contains(fn ($run) => $run['status'] !== 'completed');
        $names = PullRequestChecks::failedNames($runs);
        $ignored = $task->hasIgnored($names, $sha);

        $task->update([
            'checks_state' => match (true) {
                $failed->isNotEmpty() && ! $ignored => Task::CHECKS_FAILING,
                $running => Task::CHECKS_PENDING,
                $ignored => Task::CHECKS_IGNORED,
                $runs->isEmpty() => null,
                default => Task::CHECKS_PASSING,
            },
            'checks_sha' => $sha,
            'checks_failing' => Task::failingLabel($names),
        ]);

        // Wait for every check, so the agent fixes all of the failures in one go.
        $externalId = 'checks:'.$sha;
        if ($failed->isEmpty() || $ignored || $running || $task->messages()->where('external_id', $externalId)->exists()) {
            return null;
        }

        $text = '**Checks failed** on the latest commit (`'.substr($sha, 0, 7)."`) of [pull request #{$task->pull_request_number}]({$task->pull_request_url})".$this->where($task).'.';

        $text .= $this->checks->describeAll($installationId, $repository->full_name, $failed);

        if (! $this->workflows->settingsFor($task)->fixFailedChecks) {
            return $this->record($task, $externalId, $text."\n\n".self::LEFT_TO_PEOPLE."this task's workflow doesn't let Pilot fix failed checks on its own. Ask in the chat if you want it to try._", ask: false);
        }

        // Someone already said this failure isn't this task's to fix, so a new commit doesn't set Pilot on it again.
        if ($task->hasIgnored($names)) {
            return $this->record($task, $externalId, $text."\n\n".self::LEFT_TO_PEOPLE."{$task->checksIgnoredBy()} ignored the same failure on an earlier commit. Ignore it again for this one, or ask Pilot to fix it._", ask: false);
        }

        return $this->record($task, $externalId, $text);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $run  the check suite or workflow run
     */
    private function checksFinished(array $payload, array $run): ?TaskMessage
    {
        $repositoryId = (int) data_get($payload, 'repository.id');
        $sha = (string) ($run['head_sha'] ?? '');
        $branch = $run['head_branch'] ?? null;

        // GitHub leaves pull_requests empty for some runs (pushes, for one), so the branch also finds the task.
        $number = (int) data_get($run, 'pull_requests.0.number');
        $task = $number ? $this->openTask($repositoryId, $number, $branch) : ($branch ? $this->openTaskForBranch($repositoryId, $branch) : null);

        if (! $task || $sha === '') {
            return null;
        }

        try {
            // Results for an older commit are already out of date; only the latest one counts.
            $pr = $this->github->pullRequest((int) $task->repository->installation->installation_id, $task->repository->full_name, $task->pull_request_number);
        } catch (Throwable $e) {
            Log::info('Could not read the pull request', ['task_id' => $task->id, 'error' => $e->getMessage()]);

            return null;
        }

        return $pr && $pr['head_sha'] === $sha ? $this->checkHead($task, $sha) : null;
    }

    /**
     * The pull request can't merge cleanly any more. The team lets Pilot resolve conflicts without
     * approval (A17), so it starts straight away when nothing else is running; otherwise, or if it
     * fails, the notice offers a Resolve conflicts button. Once for each pair of head and base
     * commits, so a failed attempt isn't repeated on its own until either branch moves. When the
     * team asked for it in the chat ($asked), an earlier failed attempt doesn't stand in the way.
     */
    public function conflicts(Task $task, string $headSha, string $base, ?string $baseSha = null, bool $asked = false): ?TaskMessage
    {
        $task->loadMissing('project.organisation');
        $automatic = $this->workflows->settingsFor($task)->resolveConflicts;

        $notice = $this->record($task, 'conflicts:'.$headSha.($baseSha ? ':'.$baseSha : '').($task->leg ? '#'.$task->project_repository_id : ''), '**Pull request #'.$task->pull_request_number.$this->where($task)." has merge conflicts** with `{$base}`. ".($automatic
            ? 'Pilot brings the latest changes into the branch and resolves them, or you can resolve them on GitHub.'
            : 'Resolve them on GitHub, or ask Pilot to resolve them here.'), ask: false);

        if (($notice || $asked) && $automatic && ! $this->busy($task->fresh())) {
            try {
                $this->conflicts->start($task->fresh(), null);
            } catch (InvalidArgumentException) {
                // Something else started in the meantime; the notice's button is still there.
            }
        }

        return $notice;
    }

    /**
     * Feedback from GitHub or Jira that arrived while the agent was busy wasn't in what it read. Once it has finished,
     * ask it again so nothing from GitHub is left unanswered.
     */
    public function answerWaiting(Task $task): void
    {
        $task->refresh();
        $last = $task->messages()->reorder('id', 'desc')->first();

        if (! $task->hasOpenPullRequest() || ! $last?->isExternal() || $this->busy($task)) {
            return;
        }

        if (str_starts_with((string) $last->external_id, 'conflicts:')) {
            return;
        }

        $workflow = $this->workflows->settingsFor($task);
        $answers = str_starts_with((string) $last->external_id, 'checks:') ? $workflow->fixFailedChecks && ! $task->hasChecksLeftToPeople() : $workflow->answerReviews;

        if (! $answers) {
            return;
        }

        $this->tasks->askAgent($task);
    }

    private function record(Task $task, string $externalId, string $body, bool $ask = true): ?TaskMessage
    {
        try {
            $message = $task->messages()->create([
                'role' => TaskMessage::ROLE_USER,
                'source' => TaskMessage::SOURCE_GITHUB,
                'external_id' => $externalId,
                'body' => $body,
            ]);
        } catch (UniqueConstraintViolationException) {
            // GitHub redelivered a webhook Pilot has already recorded.
            return null;
        }

        $this->audit->record($task->project->organisation, null, 'task.pull_request_feedback', $task, [
            'pull_request' => $task->pull_request_number,
            'kind' => Str::before($externalId, ':'),
        ]);

        $task->touch();

        // A reply already under way will be followed by another once it finishes (answerWaiting).
        if ($ask && ! $this->busy($task)) {
            $this->tasks->askAgent($task);
        }

        return $message;
    }

    /** When the workflow says people answer reviews themselves, the chat says so under the review. */
    private function unanswered(string $text, Task $task): string
    {
        return $this->workflows->settingsFor($task)->answerReviews
            ? $text
            : $text."\n\n_This task's workflow doesn't let Pilot answer reviews and comments on its own. Ask in the chat if you want a follow-up._";
    }

    /** Which repository a notice is about, said only when the task has more than one. */
    private function where(Task $task): string
    {
        return $task->leg ? " in {$task->repository->full_name}" : '';
    }

    public function busy(Task $task): bool
    {
        return $task->status === Task::STATUS_IMPLEMENTING
            || $task->messages()->whereIn('status', [TaskMessage::STATUS_PENDING, TaskMessage::STATUS_QUEUED])->exists();
    }

    /**
     * Pilot only follows up on pull requests it opened, or that a person told it to add to: those are
     * the ones recorded on a task in a project that still exists. The head branch, when GitHub sends it, must still be the task's own.
     */
    private function openTask(int $githubRepositoryId, int $number, ?string $headRef = null): ?Task
    {
        // One repository of a task that works on several is found here as that repository's leg.
        $task = Task::forGitHubPullRequest($githubRepositoryId, $number)
            ->first(fn (Task $task) => $task->branch !== null && $task->project !== null)
            ?->loadMissing('repository.installation', 'project.organisation');

        if (! $task || ! $task->repository?->installation || ($headRef !== null && $headRef !== $task->branch)) {
            return null;
        }

        return $task;
    }

    private function openTaskForBranch(int $githubRepositoryId, string $branch): ?Task
    {
        $number = Task::forGitHubBranch($githubRepositoryId, $branch)->first()?->pull_request_number;

        return $number ? $this->openTask($githubRepositoryId, (int) $number, $branch) : null;
    }

    /** @param array<string, mixed> $author a review or comment */
    private function trusted(array $author, Task $task): bool
    {
        return $this->authors->trusted($author, $task->repository);
    }

    private function quote(string $text): string
    {
        return collect(explode("\n", Str::limit(trim($text), self::MAX_COMMENT_CHARS)))->map(fn ($line) => '> '.$line)->implode("\n");
    }
}
