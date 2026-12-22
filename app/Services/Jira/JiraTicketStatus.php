<?php

namespace App\Services\Jira;

use App\Models\JiraProjectLink;
use App\Models\Task;
use App\Models\TicketSuggestion;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Keeps a copy of each Jira task's ticket status and assignee, so the task page and the sidebar can say when a
 * ticket is in UAT or assigned to someone else. Read-only: nothing in Jira changes, and it runs as whoever Jira
 * follow-through runs as (A16).
 */
class JiraTicketStatus
{
    public function __construct(private readonly JiraClient $jira, private readonly JiraApp $jiraApp, private readonly JiraFollowThrough $followThrough) {}

    /**
     * Reads the ticket and saves what it found. Returns the status, or null when the ticket can't be read (no Jira
     * site, nobody to read it as, or the ticket is gone). Jira errors are left to the caller.
     *
     * @return array{id: string, name: string, category: string, assignee: ?array{name: string, email: ?string}}|null
     */
    public function refresh(Task $task): ?array
    {
        $organisation = $task->project->organisation;

        if ($task->source !== Task::SOURCE_JIRA || ! $task->external_id || ! $organisation->hasJiraSite()) {
            return null;
        }

        $picker = $task->creator;
        $connection = $this->jiraApp->actor($organisation, $picker && $picker->can('view', $task->project) ? $picker : null);
        $status = $connection ? $this->jira->status($connection, $organisation->jira_cloud_id, $task->external_id) : null;

        if ($status === null) {
            return null;
        }

        // Saved quietly: a status read is not activity, and must not reorder the sidebar or count as an update.
        $task->forceFill([
            'ticket_status' => mb_substr($status['name'], 0, 255) ?: null,
            'ticket_in_uat' => $this->inUat($task, $status),
            'ticket_assignee' => $status['assignee'] ? mb_substr($status['assignee']['name'], 0, 255) : null,
            'ticket_assignee_user_id' => $status['assignee'] ? $this->member($task, $status['assignee'])?->id : null,
            'ticket_checked_at' => now(),
        ])->saveQuietly();
        $this->followThrough->reconcileSuggestions($task, $connection, $status['id'], $status['category']);

        return $status;
    }

    /**
     * For the task page while its pull request is open, which is when the ticket tends to change hands, or while an
     * update to the ticket is waiting to be answered, so nobody is asked about a move already made: at most every two minutes, and never stops the page loading if Jira is slow or down. The sweep keeps the rest current.
     */
    public function refreshForPage(Task $task): void
    {
        if ($task->source !== Task::SOURCE_JIRA || (! $task->hasOpenPullRequest() && ! $task->ticketSuggestions()->where('status', TicketSuggestion::STATUS_PENDING)->exists()) || ! Cache::add("pilot:ticket-status:{$task->id}", true, now()->addMinutes(2))) {
            return;
        }

        try {
            $this->refresh($task);
        } catch (Throwable $e) {
            Log::info('Ticket status check failed', ['task_id' => $task->id, 'error' => $e->getMessage()]);
        }
    }

    /** The status the Jira project chose for Move to UAT, or any status with UAT in its name for teams that move tickets by hand. */
    private function inUat(Task $task, array $status): bool
    {
        $link = $task->project->jiraLinks()->where('jira_project_key', strstr($task->external_id, '-', true))->first();

        return ($link && $link->statusFor(JiraProjectLink::STAGE_UAT) === $status['id'])
            || preg_match('/\bUAT\b/i', $status['name']) === 1;
    }

    /**
     * The team member the ticket is assigned to, by email where Jira shares it, otherwise by a name only one member
     * has. Pilot doesn't ask Atlassian for people's account ids, which would need another scope.
     *
     * @param  array{name: string, email: ?string}  $assignee
     */
    private function member(Task $task, array $assignee): ?User
    {
        $members = $task->project->organisation->members()->get(['users.id', 'users.name', 'users.email']);

        if ($assignee['email'] !== null && ($match = $members->first(fn (User $user) => strcasecmp((string) $user->email, $assignee['email']) === 0))) {
            return $match;
        }

        $named = $members->filter(fn (User $user) => mb_strtolower(trim((string) $user->name)) === mb_strtolower(trim($assignee['name'])));

        return $named->count() === 1 ? $named->first() : null;
    }
}
