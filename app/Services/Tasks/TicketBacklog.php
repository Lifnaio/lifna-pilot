<?php

namespace App\Services\Tasks;

use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Services\GitHub\GitHubApp;
use App\Services\Jira\JiraClient;
use App\Services\Jira\JiraConnectionService;
use App\Services\Jira\JiraNeedsReconnect;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Throwable;

/**
 * One list of tickets a project could pick up, from its linked Jira projects and its repositories' GitHub issues.
 * Each source is searched as the signed-in person, so nobody sees a ticket their own account can't.
 */
class TicketBacklog
{
    public const SOURCES = ['all' => 'Jira and GitHub', 'jira' => 'Jira', 'github' => 'GitHub'];

    public const STATUSES = ['open' => 'Not done', 'todo' => 'To do', 'in_progress' => 'In progress'];

    public const GITHUB_USERNAME_PATTERN = '/^[A-Za-z0-9](?:[A-Za-z0-9]|-(?=[A-Za-z0-9])){0,38}$/';

    /** A page with many repositories would otherwise make one GitHub call per repository on every load. */
    private const MAX_REPOSITORIES = 10;

    public function __construct(
        private readonly JiraClient $jira,
        private readonly JiraConnectionService $connections,
        private readonly GitHubApp $github,
        private readonly JiraIssueImporter $importer,
    ) {}

    /**
     * The workflow statuses of each linked Jira project, so the filter can match what people see in Jira.
     *
     * @return array<string, list<array{id: string, name: string, category: string}>>
     */
    public function jiraStatuses(Project $project, User $user): array
    {
        $organisation = $project->organisation;
        $connection = $this->jira->isConfigured() && $organisation->hasJiraSite() ? $this->connections->connectionFor($organisation, $user) : null;

        if (! $connection) {
            return [];
        }

        $options = [];

        foreach ($project->jiraLinks()->pluck('jira_project_key') as $key) {
            try {
                $options[$key] = $this->importer->jiraStatuses($project, $connection, $key);
            } catch (JiraNeedsReconnect|RequestException|ConnectionException) {
                // The list itself reports the problem; the filter just falls back to the general choices.
                return $options;
            }
        }

        return array_filter($options);
    }

    /**
     * @param  array{source: string, scope: string, status: string, label: string, hide_imported: bool, use_saved?: bool}  $filters
     * @return array{tickets: list<array<string, mixed>>, errors: array<string, string>, more: array<string, bool>, jira: ?string, github: ?string}
     */
    public function list(Project $project, User $user, array $filters): array
    {
        $result = ['tickets' => [], 'errors' => [], 'more' => [], 'jira' => null, 'github' => null];
        $tickets = collect();

        // Checked here rather than per source, so a bad label never reaches Jira's search or GitHub's.
        if ($filters['label'] !== '' && ! preg_match(JiraIssueImporter::LABEL_PATTERN, $filters['label'])) {
            $result['errors']['label'] = 'A label is letters, numbers, dots, dashes and underscores.';

            return $result;
        }

        if ($filters['source'] !== 'github') {
            $tickets = $tickets->merge($this->jiraTickets($project, $user, $filters, $result));
        }

        if ($filters['source'] !== 'jira') {
            $tickets = $tickets->merge($this->githubTickets($project, $user, $filters, $result));
        }

        $tickets = $this->markImported($project, $tickets);

        if ($filters['hide_imported']) {
            // A ticket planned ahead overnight hasn't been picked up yet, so it stays in the list.
            $tickets = $tickets->filter(fn (array $ticket) => $ticket['task'] === null || $ticket['task']->isWaitingForPickup());
        }

        $result['tickets'] = $tickets
            ->sortByDesc(fn (array $ticket) => $ticket['updated']?->getTimestamp() ?? 0)
            ->values()
            ->all();

        return $result;
    }

    /** @param  array<string, mixed>  $result */
    private function jiraTickets(Project $project, User $user, array $filters, array &$result): Collection
    {
        $organisation = $project->organisation;

        if (! $this->jira->isConfigured() || ! $organisation->hasJiraSite()) {
            // Only worth mentioning when someone asked for Jira by name.
            $result['jira'] = $filters['source'] === 'jira' ? 'not_connected' : null;

            return collect();
        }

        $connection = $this->connections->connectionFor($organisation, $user);

        if (! $connection) {
            $result['jira'] = 'link_account';

            return collect();
        }

        try {
            $search = $this->jira->search($connection, $organisation->jira_cloud_id, JiraIssueImporter::jql([
                'scope' => $filters['scope'],
                'status' => $filters['status'],
                'label' => $filters['label'],
                'jira_projects' => $project->jiraLinks()->pluck('jira_project_key')->all(),
                'saved' => ($filters['use_saved'] ?? true) ? JiraIssueImporter::savedFilters($project) : [],
            ]));
        } catch (JiraNeedsReconnect $e) {
            $this->connections->unlink($organisation, $user);
            $result['jira'] = 'link_account';
            $result['errors']['jira'] = $e->getMessage();

            return collect();
        } catch (InvalidArgumentException|RequestException|ConnectionException) {
            $result['errors']['jira'] = 'Jira could not be reached. Please try again.';

            return collect();
        }

        $result['more']['jira'] = $search['next'] !== null;

        return collect($search['issues'])->map(fn (array $issue) => [
            'source' => 'jira',
            'reference' => $issue['key'],
            'title' => $issue['summary'] ?: $issue['key'],
            'url' => $organisation->jira_site_url.'/browse/'.$issue['key'],
            'status' => $issue['status'] ?: 'Unknown',
            'tone' => match ($issue['status_category']) {
                'done' => 'success', 'indeterminate' => 'info', default => 'neutral'
            },
            'details' => array_values(array_filter([$issue['type'], $issue['assignee'] ?? 'Unassigned', $issue['priority']])),
            'updated' => $this->date($issue['updated']),
            'key' => $issue['key'],
        ]);
    }

    /** @param  array<string, mixed>  $result */
    private function githubTickets(Project $project, User $user, array $filters, array &$result): Collection
    {
        // GitHub issues are only open or closed, so the finer Jira statuses have no GitHub match.
        if ($filters['status'] !== 'open') {
            $result['github'] = 'status_unsupported';

            return collect();
        }

        $assignee = null;

        if ($filters['scope'] === 'mine') {
            if (! $user->github_username) {
                $result['github'] = 'needs_username';

                return collect();
            }
            $assignee = $user->github_username;
        }

        $repositories = $project->repositories()->onGitHub()->with('installation')->orderBy('full_name')->limit(self::MAX_REPOSITORIES)->get();

        $label = $filters['label'] !== '' ? $filters['label'] : null;

        return $repositories->flatMap(function (ProjectRepository $repository) use ($assignee, $label, &$result) {
            try {
                $page = $this->github->openIssues((int) $repository->installation->installation_id, $repository->full_name, 1, $assignee, $label);
            } catch (RequestException $e) {
                $result['errors']['github'] = in_array($e->response->status(), [403, 404], true)
                    ? "GitHub refused to list issues for {$repository->full_name}. The Pilot GitHub App needs read access to Issues."
                    : 'GitHub could not be reached. Please try again.';

                return [];
            } catch (ConnectionException) {
                $result['errors']['github'] = 'GitHub could not be reached. Please try again.';

                return [];
            }

            $result['more']['github'] = ($result['more']['github'] ?? false) || $page['more'];

            return array_map(fn (array $issue) => [
                'source' => 'github',
                'reference' => GitHubIssueImporter::reference($repository, $issue['number']),
                'title' => $issue['title'],
                'url' => $issue['url'],
                'status' => 'Open',
                'tone' => 'neutral',
                'details' => array_values(array_filter([
                    $repository->full_name,
                    $issue['assignees'] !== [] ? implode(', ', array_map(fn ($login) => '@'.$login, $issue['assignees'])) : 'Unassigned',
                    $issue['labels'] !== [] ? implode(', ', array_slice($issue['labels'], 0, 3)) : null,
                ])),
                'updated' => $this->date($issue['updated_at']),
                'repository_id' => $repository->id,
                'number' => $issue['number'],
            ], $page['issues']);
        });
    }

    private function markImported(Project $project, Collection $tickets): Collection
    {
        $tasks = $project->tasks()
            ->whereIn('source', [Task::SOURCE_JIRA, Task::SOURCE_GITHUB_ISSUE])
            ->whereIn('external_id', $tickets->pluck('reference')->all())
            ->get(['id', 'source', 'external_id', 'status', 'planned_ahead_at', 'picked_up_at', 'needs_design'])
            ->keyBy(fn (Task $task) => $task->source.'|'.$task->external_id);

        return $tickets->map(function (array $ticket) use ($tasks) {
            $task = $tasks[($ticket['source'] === 'jira' ? Task::SOURCE_JIRA : Task::SOURCE_GITHUB_ISSUE).'|'.$ticket['reference']] ?? null;

            return [...$ticket, 'task_id' => $task?->id, 'task' => $task];
        });
    }

    private function date(?string $value): ?CarbonImmutable
    {
        try {
            return $value ? CarbonImmutable::parse($value) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
