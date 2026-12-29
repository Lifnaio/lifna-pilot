<?php

namespace App\Services\Tasks;

use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Services\GitHub\GitHubApp;
use App\Services\GitLab\GitLabClient;
use App\Services\GitLab\GitLabProvider;
use App\Services\Jira\JiraClient;
use App\Services\Jira\JiraConnectionService;
use App\Services\Jira\JiraNeedsReconnect;
use App\Services\Repositories\RepositoryAccess;
use App\Services\Repositories\RepositoryUnavailable;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Throwable;

/**
 * One list of tickets a project could pick up, from its linked Jira projects and its repositories' GitHub and GitLab issues.
 * Each source is searched as the signed-in person, so nobody sees a ticket their own account can't.
 */
class TicketBacklog
{
    public const SOURCES = ['jira' => 'Jira', 'github' => 'GitHub', 'gitlab' => 'GitLab'];

    public const STATUSES = ['open' => 'Not done', 'todo' => 'To do', 'in_progress' => 'In progress'];

    public const GITHUB_USERNAME_PATTERN = '/^[A-Za-z0-9](?:[A-Za-z0-9]|-(?=[A-Za-z0-9])){0,38}$/';

    /** A page with many repositories would otherwise make one GitHub call per repository on every load. */
    public const MAX_REPOSITORIES = 10;

    public function __construct(
        private readonly JiraClient $jira,
        private readonly JiraConnectionService $connections,
        private readonly GitHubApp $github,
        private readonly JiraIssueImporter $importer,
        private readonly GitLabClient $gitlab,
        private readonly GitLabProvider $gitlabRepositories,
    ) {}

    /**
     * The sources this page can list tickets from: the team's Jira site, and repositories that show their issues.
     *
     * @return array<string, string> key => name
     */
    public function connectedSources(Project $project): array
    {
        $repositories = $project->repositories()->where('show_issues', true)->get(['provider', 'gitlab_connection_id']);

        return array_intersect_key(self::SOURCES, array_filter([
            'jira' => $this->jira->isConfigured() && $project->organisation->hasJiraSite(),
            'github' => $repositories->contains(fn (ProjectRepository $repository) => ! $repository->isGitLab()),
            // Removing a GitLab token keeps the repository, but nothing can read its issues any more.
            'gitlab' => $repositories->contains(fn (ProjectRepository $repository) => $repository->isGitLab() && $repository->gitlab_connection_id !== null),
        ]));
    }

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
     * The Jira projects' statuses as one list by name, however many projects there are. Each keeps the ids it has and the
     * projects that have it, since two projects' "In Review" can be different statuses in Jira.
     *
     * @param  array<string, list<array{id: string, name: string, category: string}>>  $byProject
     * @return list<array{value: string, name: string, projects: array<string, list<string>>}>
     */
    public static function statusChoices(array $byProject): array
    {
        $choices = [];

        foreach ($byProject as $key => $statuses) {
            foreach ($statuses as $status) {
                $name = mb_strtolower(trim($status['name']));
                $choices[$name] ??= ['name' => $status['name'], 'projects' => []];
                $choices[$name]['projects'][$key][] = $status['id'];
            }
        }

        return array_values(array_map(fn (array $choice) => ['value' => self::statusFilter(array_merge(...array_values($choice['projects']))), ...$choice], $choices));
    }

    /** @param  list<string>  $ids */
    public static function statusFilter(array $ids): string
    {
        return 'status:'.implode(',', array_unique($ids));
    }

    /**
     * @param  array{source: string, scope: string, status: string, label: string, text?: string, hide_imported: bool, use_saved?: bool, can_see_all?: bool, repository?: ?int, jira_project?: ?string}  $filters
     * @return array{tickets: list<array<string, mixed>>, errors: array<string, string>, more: array<string, bool>, jira: ?string, github: ?string, gitlab: ?string}
     */
    public function list(Project $project, User $user, array $filters): array
    {
        $result = ['tickets' => [], 'errors' => [], 'more' => [], 'jira' => null, 'github' => null, 'gitlab' => null];
        $tickets = collect();

        // Checked here rather than per source, so a bad label never reaches Jira's search or GitHub's.
        if ($filters['label'] !== '' && ! preg_match(JiraIssueImporter::LABEL_PATTERN, $filters['label'])) {
            $result['errors']['label'] = 'A label is letters, numbers, dots, dashes and underscores.';

            return $result;
        }

        if (in_array($filters['source'], ['all', 'jira'], true)) {
            $tickets = $tickets->merge($this->jiraTickets($project, $user, $filters, $result));
        }

        if (in_array($filters['source'], ['all', 'github'], true)) {
            $tickets = $tickets->merge($this->githubTickets($project, $user, $filters, $result));
        }

        if (in_array($filters['source'], ['all', 'gitlab'], true)) {
            $tickets = $tickets->merge($this->gitlabTickets($project, $user, $filters, $result));
        }

        $tickets = $this->markImported($project, $tickets)
            ->map(fn (array $ticket) => [...$ticket, 'pickup_blocked' => $this->pickupBlocked($ticket, $user, $filters['scope'])]);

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
            return collect();
        }

        $connection = $this->connections->connectionFor($organisation, $user);

        if (! $connection) {
            $result['jira'] = 'link_account';

            return collect();
        }

        $linked = $project->jiraLinks()->pluck('jira_project_key')->all();
        $key = self::ticketKey($filters['text'] ?? '', $linked);

        try {
            $search = $this->jira->search($connection, $organisation->jira_cloud_id, $key !== null
                // Jira's text search doesn't match keys. A typed key finds that ticket whatever its status, label or saved
                // filters, so it never looks missing; only owners and admins see it when it's assigned to someone else.
                ? 'key = "'.$key.'"'.(($filters['can_see_all'] ?? false) ? '' : ' AND assignee = currentUser()')
                : JiraIssueImporter::jql([
                    'scope' => $filters['scope'],
                    'status' => $filters['status'],
                    'label' => $filters['label'],
                    'text' => $filters['text'] ?? '',
                    'jira_project' => $filters['jira_project'] ?? null,
                    'jira_projects' => $linked,
                    'saved' => ($filters['use_saved'] ?? true) ? JiraIssueImporter::savedFilters($project) : [],
                ]));
        } catch (JiraNeedsReconnect $e) {
            $this->connections->unlink($organisation, $user);
            $result['jira'] = 'link_account';
            $result['errors']['jira'] = $e->getMessage();

            return collect();
        } catch (RequestException $e) {
            // Jira refuses a key that doesn't exist, or that this person can't see, rather than finding nothing.
            if ($key !== null && $e->response->status() === 400) {
                return collect();
            }
            $result['errors']['jira'] = 'Jira could not be reached. Please try again.';

            return collect();
        } catch (InvalidArgumentException|ConnectionException) {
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
            'type' => $issue['type'],
            'priority' => $issue['priority'],
            'updated' => $this->date($issue['updated']),
            'key' => $issue['key'],
            'assignee' => $issue['assignee'] ?? null,
            'labels' => $issue['labels'] ?? [],
            'status_category' => $issue['status_category'] ?? '',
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

        $repositories = $project->repositories()->onGitHub()->where('show_issues', true)->when($filters['repository'] ?? null, fn ($query, $id) => $query->whereKey($id))->with('installation')->orderBy('full_name')->limit(self::MAX_REPOSITORIES)->get();

        // A project with only GitLab repositories shouldn't ask for a GitHub username.
        if ($repositories->isEmpty()) {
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

        return $repositories->flatMap(function (ProjectRepository $repository) use ($assignee, $filters, &$result) {
            $labels = $this->labels($repository, $filters);

            try {
                $page = ($filters['text'] ?? '') !== ''
                    ? $this->github->searchIssues((int) $repository->installation->installation_id, $repository->full_name, $filters['text'], $assignee, $labels)
                    : $this->github->openIssues((int) $repository->installation->installation_id, $repository->full_name, 1, $assignee, $labels === [] ? null : implode(',', $labels));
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
                'labels' => $issue['labels'],
                'updated' => $this->date($issue['updated_at']),
                'repository_id' => $repository->id,
                'repository' => $repository->full_name,
                'assignees' => $issue['assignees'],
                'number' => $issue['number'],
            ], $page['issues']);
        });
    }

    /** @param  array<string, mixed>  $result */
    private function gitlabTickets(Project $project, User $user, array $filters, array &$result): Collection
    {
        // GitLab issues are only open or closed, like GitHub's.
        if ($filters['status'] !== 'open') {
            $result['gitlab'] = 'status_unsupported';

            return collect();
        }

        $repositories = $project->repositories()->where('provider', ProjectRepository::PROVIDER_GITLAB)->where('show_issues', true)->when($filters['repository'] ?? null, fn ($query, $id) => $query->whereKey($id))
            ->with('gitlabConnection.organisation', 'gitlabConnection.user', 'project')->orderBy('full_name')->limit(self::MAX_REPOSITORIES)->get();

        return $repositories->flatMap(function (ProjectRepository $repository) use ($project, $user, $filters, &$result) {
            $assignee = null;

            // "Mine" means assigned to the viewer's own GitLab account on that site, known only from their own token.
            if ($filters['scope'] === 'mine') {
                $assignee = $project->organisation->gitlabConnections()->where('user_id', $user->id)->where('host', $repository->gitlab_host)->value('gitlab_username');

                if (! $assignee) {
                    $result['gitlab'] = 'needs_token';

                    return [];
                }
            }

            try {
                $page = $this->gitlab->openIssues($this->gitlabRepositories->connection($repository), $repository->gitlab_project_id, $this->labels($repository, $filters), $assignee, ($filters['text'] ?? '') ?: null);
            } catch (RepositoryUnavailable $e) {
                $result['errors']['gitlab'] = $e->getMessage();

                return [];
            } catch (RequestException $e) {
                $result['errors']['gitlab'] = in_array($e->response->status(), [401, 403], true)
                    ? "{$repository->gitlab_host} refused to list issues for {$repository->full_name}. The token that linked it may have expired."
                    : "{$repository->gitlab_host} could not be reached. Please try again.";

                return [];
            } catch (ConnectionException) {
                $result['errors']['gitlab'] = "{$repository->gitlab_host} could not be reached. Please try again.";

                return [];
            }

            $result['more']['gitlab'] = ($result['more']['gitlab'] ?? false) || $page['more'];

            return array_map(fn (array $issue) => [
                'source' => 'gitlab',
                'reference' => GitLabIssueImporter::reference($repository, $issue['number']),
                'title' => $issue['title'],
                'url' => $issue['url'],
                'status' => 'Open',
                'tone' => 'neutral',
                'labels' => $issue['labels'],
                'updated' => $this->date($issue['updated_at']),
                'repository_id' => $repository->id,
                'repository' => $repository->full_name,
                'assignees' => $issue['assignees'],
                'number' => $issue['number'],
            ], $page['issues']);
        });
    }

    /**
     * The repository's own label rule plus any label typed in the filter; an issue must have all of them.
     *
     * @return list<string>
     */
    private function labels(ProjectRepository $repository, array $filters): array
    {
        return array_values(array_unique([...$repository->issueLabels(), ...($filters['label'] !== '' ? [$filters['label']] : [])]));
    }

    /**
     * The search text as a ticket key, such as WEB-5388, when it belongs to one of the project's linked Jira projects.
     *
     * @param  list<string>  $linked
     */
    private static function ticketKey(string $text, array $linked): ?string
    {
        if (! preg_match('/^([A-Z][A-Z0-9_]{0,49})-([1-9][0-9]{0,17})$/', strtoupper(trim($text)), $match)) {
            return null;
        }

        return in_array($match[1], array_map('strtoupper', $linked), true) ? $match[0] : null;
    }

    /**
     * Why a ticket isn't offered for pick-up, or null when it is. A ticket that is already a task opens that task
     * instead. Someone else's Jira ticket stays theirs until it is reassigned in Jira, and one already in review,
     * testing or done has moved past the work Pilot would start. Only an assignee Pilot can match is treated as mine:
     * the "mine" search proves it, otherwise the Jira name has to match the person's name in Pilot.
     *
     * @param  array<string, mixed>  $ticket
     * @return array{label: string, title: string}|null
     */
    public function pickupBlocked(array $ticket, User $user, string $scope): ?array
    {
        if ($ticket['hidden_task'] ?? false) {
            return ['label' => 'Already a task', 'title' => TaskService::HIDDEN_TICKET_TASK];
        }

        if ($ticket['task'] !== null || $ticket['source'] !== 'jira') {
            return null;
        }

        $category = (string) ($ticket['status_category'] ?? '');
        $assignee = $ticket['assignee'] ?? null;

        return match (true) {
            $category === 'done' => ['label' => 'Done in Jira', 'title' => 'This ticket is done in Jira. Reopen it there to pick it up.'],
            $category === 'indeterminate' && (bool) preg_match('/review|uat|test|qa|verif|staging|release|deploy/i', (string) $ticket['status']) => ['label' => 'Already '.mb_strtolower((string) $ticket['status']), 'title' => 'This ticket has moved past development in Jira. Move it back to To Do or In Progress there to pick it up in Pilot.'],
            $assignee !== null && $scope !== 'mine' && mb_strtolower(trim($assignee)) !== mb_strtolower(trim($user->name)) => ['label' => $assignee.'\'s ticket', 'title' => "Assigned to {$assignee} in Jira. Reassign it there to pick it up."],
            default => null,
        };
    }

    private function markImported(Project $project, Collection $tickets): Collection
    {
        $sources = ['jira' => Task::SOURCE_JIRA, 'github' => Task::SOURCE_GITHUB_ISSUE, 'gitlab' => Task::SOURCE_GITLAB_ISSUE];
        $tasks = $project->tasks()
            ->whereIn('source', array_values($sources))
            ->whereIn('external_id', $tickets->pluck('reference')->all())
            ->get(['id', 'source', 'external_id', 'status', 'planned_ahead_at', 'picked_up_at', 'needs_design'])
            ->keyBy(fn (Task $task) => $task->source.'|'.$task->external_id);

        // A ticket that is already a task on a repository this person can't read must not look free to pick up.
        $hidden = RepositoryAccess::unrestricted(fn () => $project->tasks()
            ->whereIn('source', array_values($sources))
            ->whereIn('external_id', $tickets->pluck('reference')->all())
            ->whereNotIn('id', $tasks->pluck('id'))
            ->get(['source', 'external_id'])
            ->map(fn (Task $task) => $task->source.'|'.$task->external_id)->flip());

        return $tickets->map(function (array $ticket) use ($tasks, $sources, $hidden) {
            $key = $sources[$ticket['source']].'|'.$ticket['reference'];
            $task = $tasks[$key] ?? null;

            return [...$ticket, 'task_id' => $task?->id, 'task' => $task, 'hidden_task' => $task === null && isset($hidden[$key])];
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
