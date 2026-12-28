<?php

namespace App\Services\Tasks;

use App\Models\ProjectRepository;
use App\Models\Task;
use App\Services\AI\PromptSecrets;
use App\Services\GitHub\GitHubApp;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Str;
use Throwable;

/**
 * Lets the agent read the reviews and comments on the task's open pull request while it replies,
 * so it never has to ask the team to paste them. Read-only. Ones people link in the chat are read through LinkedPullRequests.
 */
class PullRequestComments
{
    public const TOOL = 'read_pull_request_comments';

    private const MAX_CHARS = 30000;

    private const MAX_COMMENT_CHARS = 4000;

    private Task $task;

    private bool $read = false;

    public function __construct(private readonly GitHubApp $github, private readonly PullRequestAuthors $authors) {}

    /** Starts a fresh reply, or returns null when the task has no open GitHub pull request. */
    public function start(Task $task): ?static
    {
        if (! $task->hasOpenPullRequest() || ! $task->repository?->installation || $task->repository->isGitLab() || ! $this->github->isConfigured()) {
            return null;
        }

        $this->task = $task;
        $this->read = false;

        return $this;
    }

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => self::TOOL,
            'description' => 'Read every review, inline code comment (with its file and line) and conversation comment on this task\'s open pull request, oldest first, from people who can change the repository. Use it when the team mentions feedback on the pull request. Takes no input.',
            'inputSchema' => ['type' => 'object', 'properties' => new \stdClass],
        ];
    }

    /** @return array{content: string, error: bool} */
    public function run(): array
    {
        $this->read = true;
        $number = (int) $this->task->pull_request_number;

        try {
            return ['content' => Str::limit($this->on($this->task->repository, $number), self::MAX_CHARS, "\n…(cut short)"), 'error' => false];
        } catch (Throwable) {
            return ['content' => "Pilot couldn't read the comments on pull request #{$number} from GitHub just now.", 'error' => true];
        }
    }

    /**
     * Every review and comment on one GitHub pull request, oldest first, from people who can change the repository.
     *
     * @throws RequestException|ConnectionException when GitHub can't be read
     */
    public function on(ProjectRepository $repository, int $number): string
    {
        $installationId = (int) $repository->installation->installation_id;
        $reviews = collect($this->github->pullRequestReviews($installationId, $repository->full_name, $number));
        $code = collect($this->github->pullRequestCodeComments($installationId, $repository->full_name, $number));
        $conversation = collect($this->github->pullRequestConversation($installationId, $repository->full_name, $number));

        $entries = collect();
        $left = 0;

        foreach ($reviews as $review) {
            if (! $this->authors->trusted($review, $repository)) {
                $left++;

                continue;
            }

            if (trim($review['body']) !== '' || $review['state'] !== 'commented') {
                $entries->push([(string) $review['submitted_at'], "Review by @{$review['user']['login']} ({$review['state']}):".$this->body($review['body'])]);
            }
        }

        foreach ($code as $comment) {
            if (! $this->authors->trusted($comment, $repository)) {
                $left++;

                continue;
            }

            $where = $comment['path'].($comment['line'] ? " line {$comment['line']}" : '');
            $entries->push([(string) $comment['created_at'], "Code comment by @{$comment['user']['login']} on {$where}:".$this->body($comment['body'])]);
        }

        foreach ($conversation as $comment) {
            if (! $this->authors->trusted($comment, $repository)) {
                $left++;

                continue;
            }

            $entries->push([(string) $comment['created_at'], "Comment by @{$comment['user']['login']}:".$this->body($comment['body'])]);
        }

        $lines = $entries->sortBy(0)->pluck(1);
        $content = $lines->isEmpty() ? "No reviews or comments on pull request #{$number} yet." : "Pull request #{$number}:\n\n".$lines->implode("\n\n");

        if ($left > 0) {
            $content .= "\n\n({$left} from bots, including Pilot itself, or from people outside the repository left out.)";
        }

        return $content;
    }

    /** Short summary of what this reply read, for the team to see. */
    public function summary(): ?string
    {
        return $this->read ? 'read the pull request comments' : null;
    }

    private function body(string $body): string
    {
        $body = PromptSecrets::mask(trim($body));

        return $body === '' ? ' (no text)' : "\n".Str::limit($body, self::MAX_COMMENT_CHARS);
    }
}
