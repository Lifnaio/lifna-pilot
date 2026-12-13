<?php

namespace App\Services\Jira;

use App\Jobs\MoveJiraTicket;
use App\Models\JiraConnection;
use App\Models\JiraProjectLink;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;

/**
 * Keeps a Jira ticket in step with its task: moves it to the status its Jira project chose for each stage, and can
 * comment with the pull request link. Runs as the person who picked the ticket up, so Jira's own workflow and
 * permissions for that person decide what is allowed. Nothing here can stop the task itself: a move that fails is
 * audited and noted in the task chat.
 */
class JiraFollowThrough
{
    public function __construct(
        private readonly JiraClient $jira,
        private readonly JiraConnectionService $connections,
        private readonly AuditLogger $audit,
    ) {}

    /** Called as a task reaches a stage. Does nothing unless the ticket's Jira project asked for something at it. */
    public function reached(Task $task, string $stage): void
    {
        $link = $this->linkFor($task);

        if ($link && ($link->statusFor($stage) !== null || ($stage === JiraProjectLink::STAGE_PR_OPENED && $link->commentsOnPullRequest()))) {
            MoveJiraTicket::dispatchAfterResponse($task, $stage);
        }
    }

    public function move(Task $task, string $stage): void
    {
        $task = $task->fresh(['project.organisation', 'creator']);
        $link = $task ? $this->linkFor($task) : null;

        if (! $link) {
            return;
        }

        $target = $link->statusFor($stage);
        $comment = $stage === JiraProjectLink::STAGE_PR_OPENED && $link->commentsOnPullRequest() && $task->pull_request_url;

        if ($target === null && ! $comment) {
            return;
        }

        $organisation = $task->project->organisation;
        $user = $task->creator;
        $connection = $user && $user->can('view', $task->project) ? $this->connections->connectionFor($organisation, $user) : null;

        if (! $connection) {
            $this->failed($task, $user, $stage, $user && $user->can('view', $task->project)
                ? "{$user->name} needs to link their Atlassian account again."
                : 'The person who picked it up is no longer in this team.');

            return;
        }

        try {
            if ($target !== null) {
                $this->moveTo($task, $link, $user, $connection, $stage, $target);
            }

            if ($comment) {
                $id = $this->jira->addComment($connection, $organisation->jira_cloud_id, $task->external_id, "Pilot opened a pull request for this ticket: {$task->pull_request_url}");
                $this->audit->record($organisation, $user, 'jira.pull_request_commented', $task, ['key' => $task->external_id, 'jira_comment_id' => $id]);
            }
        } catch (JiraNeedsReconnect) {
            $this->connections->unlink($organisation, $user);
            $this->failed($task, $user, $stage, "{$user->name} needs to link their Atlassian account again.");
        } catch (RequestException $e) {
            $this->failed($task, $user, $stage, match ($e->response->status()) {
                401, 403 => "{$user->name}'s Atlassian link isn't allowed to change this ticket. Linking again may help if it was linked before Pilot could write to Jira.",
                404 => "{$user->name} can't see this ticket in Jira any more.",
                default => 'Jira did not accept the change.',
            });
        } catch (ConnectionException) {
            $this->failed($task, $user, $stage, 'Jira could not be reached.');
        }
    }

    private function moveTo(Task $task, JiraProjectLink $link, User $user, JiraConnection $connection, string $stage, string $target): void
    {
        $organisation = $task->project->organisation;
        $current = $this->jira->statusOf($connection, $organisation->jira_cloud_id, $task->external_id);

        if ($current === null) {
            $this->failed($task, $user, $stage, "{$user->name} can't see this ticket in Jira any more.");

            return;
        }

        if ($current === $target || $this->isFurtherOn($link, $stage, $current)) {
            return;
        }

        $transition = collect($this->jira->transitions($connection, $organisation->jira_cloud_id, $task->external_id))->firstWhere('to', $target);

        if (! $transition) {
            $this->failed($task, $user, $stage, 'Jira\'s workflow has no move to that status from where the ticket is now.');

            return;
        }

        $this->jira->transition($connection, $organisation->jira_cloud_id, $task->external_id, $transition['id']);
        $this->audit->record($organisation, $user, 'jira.status_moved', $task, [
            'key' => $task->external_id,
            'stage' => $stage,
            'from' => $current,
            'to' => $target,
        ]);
    }

    /** True when the ticket already sits in a status chosen for a later stage, so a late or repeated event never drags it back. */
    private function isFurtherOn(JiraProjectLink $link, string $stage, string $current): bool
    {
        $stages = $link->stages();
        $later = array_slice($stages, array_search($stage, $stages, true) + 1);

        return in_array($current, array_map(fn ($later) => $link->statusFor($later), $later), true);
    }

    private function failed(Task $task, ?User $user, string $stage, string $reason): void
    {
        Log::info('Jira ticket not updated.', ['task_id' => $task->id, 'stage' => $stage]);

        $this->audit->record($task->project->organisation, $user, 'jira.status_move_failed', $task, ['key' => $task->external_id, 'stage' => $stage, 'reason' => $reason]);

        $task->messages()->create([
            'role' => TaskMessage::ROLE_ASSISTANT,
            'status' => TaskMessage::STATUS_COMPLETE,
            'body' => "I couldn't update {$task->external_id} in Jira for \"".mb_strtolower(JiraProjectLink::STAGES[$stage])."\". {$reason} The task carries on as normal; move the ticket in Jira yourself if you need to.",
        ]);
    }

    private function linkFor(Task $task): ?JiraProjectLink
    {
        if ($task->source !== Task::SOURCE_JIRA || ! $task->external_id || ! $task->project->organisation->hasJiraSite()) {
            return null;
        }

        return $task->project->jiraLinks()->where('jira_project_key', strstr($task->external_id, '-', true))->first();
    }
}
