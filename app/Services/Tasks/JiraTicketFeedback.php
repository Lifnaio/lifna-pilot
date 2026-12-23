<?php

namespace App\Services\Tasks;

use App\Models\JiraConnection;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Services\AuditLogger;
use App\Services\Jira\JiraApp;
use App\Services\Jira\JiraClient;
use App\Services\Jira\JiraConnectionService;
use App\Services\Jira\JiraNeedsReconnect;
use App\Services\Workflows\WorkflowService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Brings new comments on a task's Jira ticket into the task while its pull request is open, such as a tester's
 * notes after UAT, and asks the agent to answer, as GitHub reviews are (A17). Anyone who can comment in Jira writes
 * them, so they stay untrusted and any follow-up plan waits for a person's approval (O17). Comments Pilot posted
 * itself are left out. For 30 days after the merge, comments still come in and people are told, but Pilot starts nothing
 * on its own (A78). Read as the Pilot app, or as the person who picked the ticket up (A16).
 */
class JiraTicketFeedback
{
    /** Testers often come back to a ticket once the change is live. */
    public const DAYS_AFTER_MERGE = 30;

    /** Finished work is checked less often, so a month of it doesn't use up the team's Jira requests. */
    private const MINUTES_AFTER_MERGE = 60;

    private const MAX_COMMENTS = 10;

    private const MAX_COMMENT_CHARS = 4000;

    public function __construct(
        private readonly JiraClient $jira,
        private readonly JiraApp $app,
        private readonly TaskService $tasks,
        private readonly PullRequestFeedback $pullRequests,
        private readonly AuditLogger $audit,
        private readonly WorkflowService $workflows,
        private readonly JiraConnectionService $connections,
        private readonly JiraCommentAlerts $alerts,
    ) {}

    /** Checks every Jira task with an open or recently merged pull request. Returns how many were checked. */
    public function checkOpen(): int
    {
        $tasks = Task::query()
            ->where('source', Task::SOURCE_JIRA)
            // With several repositories, the main one may have no pull request while another's is open.
            ->where(fn ($q) => $q
                ->where(fn ($open) => $open->whereNotIn('status', Task::FINISHED)
                    ->where(fn ($q) => $q->where(fn ($q) => $q->whereNotNull('pull_request_number')->whereNotNull('branch'))->orWhere('open_pull_requests', '>', 0)))
                ->orWhere(fn ($merged) => $merged->where('status', Task::STATUS_MERGED)->where('merged_at', '>=', now()->subDays(self::DAYS_AFTER_MERGE))
                    ->where(fn ($q) => $q->whereNull('jira_comments_read_at')->orWhere('jira_comments_read_at', '<=', now()->subMinutes(self::MINUTES_AFTER_MERGE)))))
            ->whereHas('project.organisation', fn ($q) => $q->whereNotNull('jira_cloud_id'))
            ->with('project.organisation', 'creator', 'collaborators')
            ->get();

        $tasks->each(fn (Task $task) => $this->check($task));

        return $tasks->count();
    }

    public function check(Task $task): ?TaskMessage
    {
        $organisation = $task->project->organisation;

        if ($task->source !== Task::SOURCE_JIRA || ! $task->external_id || ! ($task->hasOpenPullRequest() || $this->recentlyMerged($task)) || ! $organisation->hasJiraSite()) {
            return null;
        }

        // A pull request opened before Pilot read ticket comments starts from the first check.
        if ($task->jira_comments_since === null) {
            $task->update(['jira_comments_since' => now()]);

            return null;
        }

        $picker = $task->creator;
        $connection = $this->app->actor($organisation, $picker && $picker->can('view', $task->project) ? $picker : null);

        if (! $connection) {
            $this->alerts->readable($task, $this->alerts->nobody($task));

            return null;
        }

        try {
            $comments = $this->jira->comments($connection, $organisation->jira_cloud_id, $task->external_id);
        } catch (JiraNeedsReconnect) {
            if ($connection instanceof JiraConnection && $picker) {
                $this->connections->unlink($organisation, $picker);
            }
            $this->alerts->readable($task, $this->alerts->nobody($task));

            return null;
        } catch (Throwable $e) {
            // Anything else, such as Jira being down, passes on its own and the next check catches up.
            if ($e instanceof RequestException && in_array($e->response->status(), [401, 403], true)) {
                $this->alerts->readable($task, JiraCommentAlerts::REFUSED);
            }

            Log::info('Could not read Jira comments', ['task_id' => $task->id, 'error' => $e->getMessage()]);

            return null;
        }

        $this->alerts->readable($task, $comments === null ? JiraCommentAlerts::REFUSED : null);

        $since = $task->jira_comments_since;
        $new = array_values(array_filter($comments ?? [], fn (array $comment) => ! $comment['from_pilot'] && ($at = $this->createdAt($comment)) && $at->greaterThan($since)));

        if ($new === []) {
            return null;
        }

        $task->update(['jira_comments_since' => collect($new)->map(fn ($comment) => $this->createdAt($comment))->max()]);

        return $this->record($task, $new);
    }

    /** @param  non-empty-list<array{id: string, author: string, author_id?: ?string, author_email?: ?string, created: string, body: string, from_pilot: bool}>  $comments */
    private function record(Task $task, array $comments): ?TaskMessage
    {
        $ticket = "[{$task->external_id}]({$task->external_url})";
        $shown = array_slice($comments, -self::MAX_COMMENTS);
        $parts = [];

        foreach ($shown as $comment) {
            $quote = collect(explode("\n", Str::limit(trim($comment['body']), self::MAX_COMMENT_CHARS)))->map(fn ($line) => '> '.$line)->implode("\n");
            $parts[] = '**'.str_replace(['*', '[', ']'], '', $comment['author'])."** commented on {$ticket}.\n\n{$quote}";
        }

        $body = implode("\n\n", $parts);

        // The workflow's Code review switch covers ticket comments as it covers GitHub comments. Once merged there is no pull
        // request to follow up on, so Pilot leaves what happens next to people.
        $merged = $task->status === Task::STATUS_MERGED;
        $answers = ! $merged && $this->workflows->settingsFor($task)->answerReviews;

        if (! $answers && ! $merged) {
            $body .= "\n\n_This task's workflow doesn't let Pilot answer reviews and comments on its own. Ask in the chat if you want a follow-up._";
        }

        if (count($comments) > count($shown)) {
            $body = '_'.(count($comments) - count($shown))." earlier new comments are left out; the agent can read the ticket._\n\n".$body;
        }

        try {
            $message = $task->messages()->create([
                'role' => TaskMessage::ROLE_USER,
                'source' => TaskMessage::SOURCE_JIRA,
                'external_id' => 'jira-comment:'.end($comments)['id'],
                'body' => $body,
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        $this->audit->record($task->project->organisation, null, 'task.jira_feedback', $task, ['key' => $task->external_id, 'comments' => count($comments)]);
        $task->touch();
        $this->alerts->raise($task, $message, $comments);

        // A reply already under way is followed by another once it finishes (PullRequestFeedback::answerWaiting).
        if ($answers && ! $this->pullRequests->busy($task)) {
            $this->tasks->askAgent($task);
        }

        return $message;
    }

    private function recentlyMerged(Task $task): bool
    {
        return $task->status === Task::STATUS_MERGED && $task->merged_at !== null && $task->merged_at->gte(now()->subDays(self::DAYS_AFTER_MERGE));
    }

    /** Jira times have milliseconds; the watermark is kept to the second, so compare at that precision. */
    private function createdAt(array $comment): ?Carbon
    {
        try {
            return Carbon::parse($comment['created'])->startOfSecond();
        } catch (Throwable) {
            return null;
        }
    }
}
