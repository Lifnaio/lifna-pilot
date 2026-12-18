<?php

namespace App\Services\Tasks;

use App\Models\AuditEvent;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Services\AuditLogger;
use App\Services\GitHub\GitHubApp;
use App\Services\GitLab\GitLabClient;
use App\Services\GitLab\GitLabProvider;
use App\Services\Jira\JiraApp;
use App\Services\Jira\JiraClient;
use App\Services\Jira\JiraNeedsReconnect;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Archives tasks whose ticket someone has finished elsewhere: a Jira ticket in a Done status, or a GitHub or
 * GitLab issue that was closed, even when the pull request never merged. Nothing on GitHub, GitLab or Jira
 * is changed, and each task is archived this way only once, so a restored task stays restored.
 */
class FinishedTicketSweep
{
    public const REASON = 'ticket_finished';

    public function __construct(
        private readonly JiraClient $jira,
        private readonly JiraApp $jiraApp,
        private readonly GitHubApp $github,
        private readonly GitLabClient $gitlab,
        private readonly GitLabProvider $gitlabRepositories,
        private readonly AuditLogger $audit,
    ) {}

    /** Returns how many tasks were archived. */
    public function run(): int
    {
        $archived = 0;

        Task::query()
            ->whereIn('source', [Task::SOURCE_JIRA, Task::SOURCE_GITHUB_ISSUE, Task::SOURCE_GITLAB_ISSUE])
            ->whereNotNull('external_id')
            ->notArchived()
            // Merged tasks archive themselves; an agent mid-change would carry on pushing to a hidden task.
            ->whereNotIn('status', [Task::STATUS_MERGED, Task::STATUS_IMPLEMENTING])
            ->whereNotExists(fn ($query) => $query->from('audit_events')
                ->whereColumn('audit_events.subject_id', 'tasks.id')
                ->where('audit_events.subject_type', (new Task)->getMorphClass())
                ->where('audit_events.action', 'task.archived')
                ->where('audit_events.metadata->reason', self::REASON))
            ->with('project.organisation', 'repository.installation', 'creator')
            ->chunkById(100, function ($tasks) use (&$archived) {
                foreach ($tasks as $task) {
                    $archived += (int) $this->check($task);
                }
            });

        return $archived;
    }

    public function check(Task $task): bool
    {
        try {
            $finished = match ($task->source) {
                Task::SOURCE_JIRA => $this->jiraDone($task),
                Task::SOURCE_GITHUB_ISSUE => $this->githubClosed($task),
                Task::SOURCE_GITLAB_ISSUE => $this->gitlabClosed($task),
                default => null,
            };
        } catch (JiraNeedsReconnect) {
            return false;
        } catch (Throwable $e) {
            Log::info('Could not check whether a ticket is finished', ['task_id' => $task->id, 'error' => $e->getMessage()]);

            return false;
        }

        return $finished !== null && $this->archive($task, $finished);
    }

    /** "marked done in Jira" when a person finished the ticket, otherwise null. */
    private function jiraDone(Task $task): ?string
    {
        $organisation = $task->project->organisation;

        if (! $organisation->hasJiraSite()) {
            return null;
        }

        $picker = $task->creator;
        $connection = $this->jiraApp->actor($organisation, $picker && $picker->can('view', $task->project) ? $picker : null);
        $status = $connection ? $this->jira->status($connection, $organisation->jira_cloud_id, $task->external_id) : null;

        if ($status === null || $status['category'] !== 'done') {
            return null;
        }

        // A team can have Pilot move the ticket to a Done status itself, such as when the pull request opens.
        $pilotMovedIt = AuditEvent::query()
            ->where('subject_type', $task->getMorphClass())->where('subject_id', $task->id)
            ->where('action', 'jira.status_moved')
            ->latest('id')->first()?->metadata['to'] ?? null;

        return $pilotMovedIt === $status['id'] ? null : 'was marked done in Jira';
    }

    private function githubClosed(Task $task): ?string
    {
        $repository = $task->repository;
        $number = $this->issueNumber($task);

        if (! $repository?->installation || $repository->isGitLab() || $number === null) {
            return null;
        }

        $issue = $this->github->issue((int) $repository->installation->installation_id, $repository->full_name, $number);

        return ($issue['state'] ?? null) === 'closed' ? 'was closed on GitHub' : null;
    }

    private function gitlabClosed(Task $task): ?string
    {
        $repository = $task->repository;
        $number = $this->issueNumber($task);

        if (! $repository?->isGitLab() || $number === null) {
            return null;
        }

        $issue = $this->gitlab->issue($this->gitlabRepositories->connection($repository), $repository->gitlab_project_id, $number);

        return ($issue['state'] ?? null) === 'closed' ? 'was closed on GitLab' : null;
    }

    /** Issue tasks are referenced as "owner/repo#12", and only for the task's own repository. */
    private function issueNumber(Task $task): ?int
    {
        $prefix = $task->repository?->full_name.'#';

        return str_starts_with((string) $task->external_id, $prefix) && ctype_digit($number = substr($task->external_id, strlen($prefix)))
            ? (int) $number
            : null;
    }

    private function archive(Task $task, string $what): bool
    {
        return DB::transaction(function () use ($task, $what): bool {
            $fresh = Task::query()->lockForUpdate()->find($task->id);

            if (! $fresh || $fresh->isArchived() || in_array($fresh->status, [Task::STATUS_MERGED, Task::STATUS_IMPLEMENTING], true)) {
                return false;
            }

            $fresh->update(['archived_at' => now()]);

            $pullRequest = $fresh->hasOpenPullRequest()
                ? ($fresh->repository?->isGitLab()
                    ? " Merge request !{$fresh->pull_request_number} is still open on GitLab; close or merge it there."
                    : " Pull request #{$fresh->pull_request_number} is still open on GitHub; close or merge it there.")
                : '';

            $fresh->messages()->create([
                'role' => TaskMessage::ROLE_ASSISTANT,
                'status' => TaskMessage::STATUS_COMPLETE,
                'body' => "{$fresh->external_id} {$what}, so Pilot has archived this task.{$pullRequest} You can restore it from this page.",
            ]);

            $this->audit->record($fresh->project->organisation, null, 'task.archived', $fresh, [
                'title' => $fresh->title,
                'automatic' => true,
                'reason' => self::REASON,
                'ticket' => $fresh->external_id,
            ]);

            return true;
        });
    }
}
