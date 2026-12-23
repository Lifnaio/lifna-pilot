<?php

namespace App\Services\Tasks;

use App\Models\Task;
use App\Models\TaskMessage;
use App\Services\AuditLogger;
use App\Services\Jira\JiraApp;
use App\Services\Jira\JiraClient;
use App\Services\Jira\JiraNeedsReconnect;
use App\Services\Workflows\WorkflowService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Brings new comments on a task's Jira ticket into the task while its pull request is open, such as a tester's
 * notes after UAT, and asks the agent to answer, as GitHub reviews are (A17). Anyone who can comment in Jira writes
 * them, so they stay untrusted and any follow-up plan waits for a person's approval (O17). Comments Pilot posted
 * itself are left out. Read as the Pilot app, or as the person who picked the ticket up (A16).
 */
class JiraTicketFeedback
{
    private const MAX_COMMENTS = 10;

    private const MAX_COMMENT_CHARS = 4000;

    public function __construct(
        private readonly JiraClient $jira,
        private readonly JiraApp $app,
        private readonly TaskService $tasks,
        private readonly PullRequestFeedback $pullRequests,
        private readonly AuditLogger $audit,
        private readonly WorkflowService $workflows,
    ) {}

    /** Checks every Jira task with an open pull request. Returns how many were checked. */
    public function checkOpen(): int
    {
        $tasks = Task::query()
            ->where('source', Task::SOURCE_JIRA)
            // With several repositories, the main one may have no pull request while another's is open.
            ->where(fn ($q) => $q->where(fn ($q) => $q->whereNotNull('pull_request_number')->whereNotNull('branch'))->orWhere('open_pull_requests', '>', 0))
            ->whereNotIn('status', Task::FINISHED)
            ->whereHas('project.organisation', fn ($q) => $q->whereNotNull('jira_cloud_id'))
            ->with('project.organisation', 'creator')
            ->get();

        $tasks->each(fn (Task $task) => $this->check($task));

        return $tasks->count();
    }

    public function check(Task $task): ?TaskMessage
    {
        $organisation = $task->project->organisation;

        if ($task->source !== Task::SOURCE_JIRA || ! $task->external_id || ! $task->hasOpenPullRequest() || ! $organisation->hasJiraSite()) {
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
            return null;
        }

        try {
            $comments = $this->jira->comments($connection, $organisation->jira_cloud_id, $task->external_id);
        } catch (JiraNeedsReconnect) {
            return null;
        } catch (Throwable $e) {
            Log::info('Could not read Jira comments', ['task_id' => $task->id, 'error' => $e->getMessage()]);

            return null;
        }

        $since = $task->jira_comments_since;
        $new = array_values(array_filter($comments ?? [], fn (array $comment) => ! $comment['from_pilot'] && ($at = $this->createdAt($comment)) && $at->greaterThan($since)));

        if ($new === []) {
            return null;
        }

        $task->update(['jira_comments_since' => collect($new)->map(fn ($comment) => $this->createdAt($comment))->max()]);

        return $this->record($task, $new);
    }

    /** @param  non-empty-list<array{id: string, author: string, created: string, body: string, from_pilot: bool}>  $comments */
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

        // The workflow's Code review switch covers ticket comments as it covers GitHub comments.
        $answers = $this->workflows->settingsFor($task)->answerReviews;

        if (! $answers) {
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

        // A reply already under way is followed by another once it finishes (PullRequestFeedback::answerWaiting).
        if ($answers && ! $this->pullRequests->busy($task)) {
            $this->tasks->askAgent($task);
        }

        return $message;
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
