<?php

namespace App\Services\Tasks;

use App\Models\JiraConnection;
use App\Models\JiraProjectLink;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Models\Workflow;
use App\Services\GitHub\GitHubApp;
use App\Services\GitLab\GitLabClient;
use App\Services\GitLab\GitLabProvider;
use App\Services\Jira\JiraClient;
use App\Services\Jira\JiraConnectionService;
use App\Services\Jira\JiraNeedsReconnect;
use App\Services\Repositories\RepositoryAccess;
use App\Services\Repositories\RepositoryUnavailable;
use App\Services\Workflows\WorkflowSettings;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Picking up a ticket from New task: finds one from a link, reference or number, says whether this person may pick it up,
 * suggests its repository and starts the task. Lists come from TicketBacklog, so both follow the same rules, and every
 * lookup runs as the signed-in person, limited to repositories they can open.
 */
class TicketPicker
{
    private const TASK_SOURCES = ['jira' => Task::SOURCE_JIRA, 'github' => Task::SOURCE_GITHUB_ISSUE, 'gitlab' => Task::SOURCE_GITLAB_ISSUE];

    /** A bare number is tried in this many Jira projects, one search each. */
    private const MAX_JIRA_PROJECTS = 5;

    public function __construct(
        private readonly TicketBacklog $backlog,
        private readonly JiraClient $jira,
        private readonly JiraConnectionService $connections,
        private readonly JiraIssueImporter $jiraIssues,
        private readonly GitHubApp $github,
        private readonly GitHubIssueImporter $githubIssues,
        private readonly GitLabClient $gitlab,
        private readonly GitLabProvider $gitlabRepositories,
        private readonly GitLabIssueImporter $gitlabIssues,
    ) {}

    /** Where a team's repositories, tickets and tasks are kept, or null before its first repository. */
    public function project(Organisation $organisation): ?Project
    {
        return $organisation->projects()->whereHas('repositories')->orderBy('id')->first()?->setRelation('organisation', $organisation);
    }

    /** @return array<string, string> the ticket sources this person can pick up from, by key; empty when there is nothing to offer */
    public function sources(Organisation $organisation): array
    {
        $project = $this->project($organisation);

        return $project ? $this->backlog->connectedSources($project) : [];
    }

    /** @return array<string, bool> for each source of the team's, whether this person's own account there is linked */
    public function accounts(Organisation $organisation, User $user): array
    {
        return collect($this->sources($organisation))->map(fn (string $name, string $source) => match ($source) {
            'jira' => $this->connections->connectionFor($organisation, $user) !== null,
            'github' => filled($user->github_username),
            'gitlab' => $organisation->gitlabConnections()->where('user_id', $user->id)->exists(),
        })->all();
    }

    /**
     * Tickets to choose from. With nothing typed these are the person's own; owners and admins search everyone's.
     *
     * @return array{tickets: list<array<string, mixed>>, errors: array<string, string>, more: array<string, bool>, jira: ?string, github: ?string, gitlab: ?string, scope: string, limited: bool}
     */
    public function list(Project $project, User $user, string $source, string $text = '', ?ProjectRepository $repository = null): array
    {
        $canSeeAll = $user->can('manageMembers', $project->organisation);
        $filters = [
            'source' => $source, 'scope' => $canSeeAll && $text !== '' ? 'all' : 'mine', 'status' => 'open', 'label' => '', 'text' => $text,
            'hide_imported' => false, 'use_saved' => true, 'can_see_all' => $canSeeAll, 'repository' => $repository?->id,
        ];
        $number = TicketReference::number($text);

        $result = $number === null
            ? $this->backlog->list($project, $user, $filters)
            : $this->numbered($project, $user, $source, $number, $repository);

        $searched = $repository || $source === 'jira' ? 0 : $project->repositories()->where('show_issues', true)
            ->selectRaw('provider, count(*) as total')->groupBy('provider')->pluck('total')->max();

        $result['tickets'] = $this->withRepositories($project, $result['tickets']);

        return [...$result, 'scope' => $filters['scope'], 'limited' => $searched > TicketBacklog::MAX_REPOSITORIES];
    }

    /**
     * The Tickets page: the backlog with every filter. A bare number names a ticket, so it is looked up in each repository
     * and Jira project whatever the other filters say, as a typed Jira key already is.
     *
     * @param  array{source: string, scope: string, status: string, label: string, text: string, hide_imported: bool, use_saved: bool, can_see_all: bool, jira_project?: ?string}  $filters
     * @return array{tickets: list<array<string, mixed>>, errors: array<string, string>, more: array<string, bool>, jira: ?string, github: ?string, gitlab: ?string}
     */
    public function browse(Project $project, User $user, array $filters, ?ProjectRepository $repository = null): array
    {
        $number = TicketReference::number($filters['text']);
        $result = $number === null
            ? $this->backlog->list($project, $user, [...$filters, 'repository' => $repository?->id])
            : $this->numbered($project, $user, $filters['source'], $number, null);
        $tickets = $this->withRepositories($project, $result['tickets']);

        // A Jira ticket that nothing sends anywhere could still belong to the chosen repository, so it stays in the list.
        $result['tickets'] = array_values(array_filter($tickets, fn (array $ticket) => $number !== null || ! $repository
            || $ticket['repository'] === null || $ticket['repository'] === $repository->full_name));

        return $result;
    }

    /**
     * Adds the repository each Jira ticket would be suggested for. An issue already has its own.
     *
     * @param  list<array<string, mixed>>  $tickets
     * @return list<array<string, mixed>>
     */
    public function withRepositories(Project $project, array $tickets): array
    {
        // Tickets from one Jira project with the same labels go to the same repository, so each combination is worked out once.
        $suggested = [];

        return array_map(function (array $ticket) use ($project, &$suggested) {
            if ($ticket['source'] !== 'jira') {
                return $ticket;
            }

            $key = Str::before($ticket['reference'], '-').'|'.implode('|', $ticket['labels']);
            $suggested[$key] ??= $this->suggest($project, $ticket);

            return [...$ticket, 'repository' => $suggested[$key]['repository']?->full_name];
        }, $tickets);
    }

    /**
     * One ticket with everything needed to decide about it, or why it can't be shown. A repository that isn't connected and
     * one this person can't open get the same answer, so a link never reveals which it is.
     *
     * @return array{ticket: ?array<string, mixed>, error: ?string, jira: ?string}
     */
    public function find(Project $project, User $user, TicketReference $reference, ?string $source = null): array
    {
        if ($reference->pullRequest) {
            return $this->missing('That link is to a '.($reference->source === 'gitlab' ? 'merge' : 'pull').' request, not a ticket. Paste a link to an issue instead.');
        }

        try {
            $found = $reference->source === 'jira'
                ? $this->findJira($project, $user, $reference)
                : $this->findIssue($project, $user, $reference, $source);
        } catch (RepositoryUnavailable $e) {
            return $this->missing($e->getMessage());
        } catch (RequestException|ConnectionException) {
            return $this->missing(($reference->source === 'jira' ? 'Jira' : 'The issue\'s host').' could not be reached. Please try again.');
        }

        if ($found['ticket']) {
            $found['ticket'] = $this->withTask($project, $user, $found['ticket']);
        }

        return $found;
    }

    /**
     * Starts the task, or opens the one the ticket already has. The caller has just found the ticket, so the rules that
     * decide whether it may be picked up were checked against what its host says now.
     *
     * @param  array<string, mixed>  $ticket  from find()
     * @param  iterable<ProjectRepository>  $also
     *
     * @throws InvalidArgumentException
     */
    public function pickUp(Project $project, User $user, array $ticket, ?ProjectRepository $repository, iterable $also = [], ?Workflow $workflow = null, bool $overnight = false): Task
    {
        if ($ticket['task'] && ! $ticket['task']->isWaitingForPickup()) {
            return $ticket['task'];
        }

        if ($ticket['pickup_blocked']) {
            throw new InvalidArgumentException($ticket['pickup_blocked']['title']);
        }

        // An issue belongs to its repository, and a plan made ahead overnight was made for the repository it has.
        $repository = $ticket['task']?->repository ?? $ticket['repository_model'] ?? $repository
            ?? throw new InvalidArgumentException('Choose at least one repository.');

        $task = match ($ticket['source']) {
            'github' => $this->githubIssues->import($project, $user, $repository, $ticket['number'], $overnight, $also, $workflow),
            'gitlab' => $this->gitlabIssues->import($project, $user, $repository, $ticket['number'], $overnight, $also, $workflow),
            'jira' => $this->jiraIssues->import($project, $user, $this->connection($project, $user) ?? throw new InvalidArgumentException('Link your Atlassian account first.'),
                $repository, $ticket['reference'], $overnight, also: $also, workflow: $workflow, chosen: true),
        };

        return $task ?? throw new InvalidArgumentException("{$ticket['reference']} wasn't found, or your account can't see it.");
    }

    /**
     * What picking up a Jira ticket does to it in Jira, in words, under each of these workflows' settings. The page shows the one
     * for the workflow the task would follow, which changes with the repository.
     *
     * @param  array<int|string, WorkflowSettings>  $settings
     * @param  array<string, mixed>  $ticket  from find()
     * @return array<int|string, string>
     */
    public function pickupEffects(Project $project, User $user, array $ticket, array $settings): array
    {
        $prefix = Str::before($ticket['reference'], '-');
        $link = $project->jiraLinks()->where('jira_project_key', $prefix)->first();
        $connection = $link ? $this->connection($project, $user) : null;
        $names = [];

        if ($connection) {
            try {
                $names = array_column($this->jiraIssues->jiraStatuses($project, $connection, $prefix), 'name', 'id');
            } catch (JiraNeedsReconnect|RequestException|ConnectionException) {
                // The move is still described, only without the status's name.
            }
        }

        return array_map(function (WorkflowSettings $chosen) use ($link, $ticket, $names): string {
            $rules = $link?->following($chosen);
            $target = $rules?->statusFor(JiraProjectLink::STAGE_PICKED_UP);
            $move = $target === null ? null : ($names[$target] ?? 'the status your team chose');
            // A ticket that already has the status it would move to stays where it is.
            $move = $move !== null && strcasecmp($move, $ticket['status']) === 0 ? null : $move;
            $assigns = (bool) $rules?->assignsAt(JiraProjectLink::STAGE_PICKED_UP);
            $key = $ticket['reference'];

            if ($move === null && ! $assigns) {
                return 'Its status and assignee in Jira stay as they are.';
            }

            if ($rules->movesAutomatically(JiraProjectLink::STAGE_PICKED_UP)) {
                $does = implode(' and ', array_filter([$move !== null ? "moves {$key} to {$move}" : null, $assigns ? ($move !== null ? 'assigns it to you' : "assigns {$key} to you") : null]));

                return "Pilot {$does} in Jira by itself, and asks you first if the ticket is somewhere unexpected.";
            }

            $does = implode(' and ', array_filter([$move !== null ? "moving {$key} to {$move}" : null, $assigns ? ($move !== null ? 'assigning it to you' : "assigning {$key} to you") : null]));

            return "Pilot suggests {$does} in Jira, and waits for you to accept.".($assigns ? '' : ' Its assignee doesn\'t change.');
        }, $settings);
    }

    /** @return array{ticket: ?array<string, mixed>, error: ?string, jira: ?string} */
    private function findJira(Project $project, User $user, TicketReference $reference): array
    {
        $organisation = $project->organisation;

        if (! $this->jira->isConfigured() || ! $organisation->hasJiraSite()) {
            return $this->missing('Jira isn\'t connected to this team. An owner or admin can connect it in Jira settings.');
        }

        if ($reference->host !== null && $reference->host !== strtolower((string) parse_url((string) $organisation->jira_site_url, PHP_URL_HOST))) {
            return $this->missing("That link isn't to a ticket on your team's Jira site, {$organisation->jira_site_name}, or to one of its repositories.");
        }

        $connection = $this->connection($project, $user);

        if (! $connection) {
            return [...$this->missing('Link your Atlassian account to pick up Jira tickets.'), 'jira' => 'link_account'];
        }

        try {
            $issue = $this->jiraIssues->preview($project, $connection, $reference->key);

            if (! $issue) {
                return $this->missing("{$reference->key} wasn't found. It may not exist, your Jira account may not see it, or its Jira project isn't linked to Pilot.");
            }

            $mine = $this->isMine($connection, $organisation, $issue['key']);
        } catch (JiraNeedsReconnect $e) {
            $this->connections->unlink($organisation, $user);

            return [...$this->missing($e->getMessage()), 'jira' => 'link_account'];
        }

        $ticket = [
            'source' => 'jira', 'reference' => $issue['key'], 'key' => $issue['key'], 'title' => $issue['summary'] ?: $issue['key'], 'url' => $issue['url'],
            'status' => $issue['status'] ?: 'Unknown', 'status_category' => $issue['status_category'] ?? '',
            'tone' => match ($issue['status_category']) {
                'done' => 'success', 'indeterminate' => 'info', default => 'neutral'
            },
            'assignee' => $issue['assignee'] ?? null, 'type' => $issue['type'], 'priority' => $issue['priority'], 'labels' => $issue['labels'],
            'updated' => self::date($issue['updated']), 'description' => $issue['description'], 'mine' => $mine, 'repository_model' => null,
        ];

        return ['ticket' => [...$ticket, 'suggested' => $this->suggest($project, $ticket)], 'error' => null, 'jira' => null];
    }

    /** @return array{ticket: ?array<string, mixed>, error: ?string, jira: ?string} */
    private function findIssue(Project $project, User $user, TicketReference $reference, ?string $source): array
    {
        $name = mb_strtolower((string) $reference->repository);
        $provider = $reference->source ?? $source;
        $repositories = $project->repositories()->with('installation', 'project', 'gitlabConnection.organisation', 'gitlabConnection.user')->orderBy('full_name')->get()
            ->filter(fn (ProjectRepository $repository) => mb_strtolower($repository->full_name) === $name
                || ($reference->host === null && ! str_contains($name, '/') && mb_strtolower($repository->shortName()) === $name))
            ->filter(fn (ProjectRepository $repository) => ! in_array($provider, ['github', 'gitlab'], true) || $repository->isGitLab() === ($provider === 'gitlab'))
            ->filter(fn (ProjectRepository $repository) => $reference->host === null || ! $repository->isGitLab() || strtolower((string) $repository->gitlab_host) === $reference->host)
            ->values();

        if ($repositories->isEmpty()) {
            return $this->missing("{$reference->repository} isn't one of the repositories you can open in Pilot. It may not be connected, or your account may not have access to it.");
        }

        if ($repositories->count() > 1) {
            return $this->missing("More than one repository is called {$reference->repository}. Paste a link to the issue, or include its owner, such as {$repositories->first()->full_name}#{$reference->number}.");
        }

        $repository = $repositories->first();
        $issue = $this->issue($repository, (int) $reference->number);

        return $issue
            ? ['ticket' => $issue, 'error' => null, 'jira' => null]
            : $this->missing("Issue #{$reference->number} wasn't found in {$repository->full_name}, or it's a ".($repository->isGitLab() ? 'merge' : 'pull').' request.');
    }

    /**
     * Every ticket with this number: the issue in each repository, and the ticket in each linked Jira project.
     *
     * @return array{tickets: list<array<string, mixed>>, errors: array<string, string>, more: array<string, bool>, jira: ?string, github: ?string, gitlab: ?string}
     */
    private function numbered(Project $project, User $user, string $source, int $number, ?ProjectRepository $only): array
    {
        $result = ['tickets' => [], 'errors' => [], 'more' => [], 'jira' => null, 'github' => null, 'gitlab' => null];
        $tickets = collect();

        if (in_array($source, ['all', 'jira'], true) && ! $only) {
            foreach ($project->jiraLinks()->orderBy('jira_project_key')->limit(self::MAX_JIRA_PROJECTS)->pluck('jira_project_key') as $prefix) {
                // The backlog already finds a typed key, with the rule about who may see other people's tickets.
                $found = $this->backlog->list($project, $user, [
                    'source' => 'jira', 'scope' => 'mine', 'status' => 'open', 'label' => '', 'text' => "{$prefix}-{$number}", 'hide_imported' => false,
                    'can_see_all' => $user->can('manageMembers', $project->organisation),
                ]);
                $tickets = $tickets->merge($found['tickets']);
                $result['jira'] = $found['jira'];
                $result['errors'] = [...$result['errors'], ...$found['errors']];

                if ($found['jira'] !== null || $found['errors'] !== []) {
                    break;
                }
            }
        }

        $repositories = $project->repositories()->where('show_issues', true)
            ->when($only, fn ($query) => $query->whereKey($only->id))
            ->when($source === 'github', fn ($query) => $query->onGitHub())
            ->when($source === 'gitlab', fn ($query) => $query->where('provider', ProjectRepository::PROVIDER_GITLAB))
            ->with('installation', 'project', 'gitlabConnection.organisation', 'gitlabConnection.user')->orderBy('full_name')->limit(TicketBacklog::MAX_REPOSITORIES)->get();

        foreach ($source === 'jira' ? [] : $repositories as $repository) {
            try {
                $issue = $this->issue($repository, $number);
            } catch (RepositoryUnavailable $e) {
                $result['errors'][$repository->full_name] = $e->getMessage();

                continue;
            } catch (RequestException|ConnectionException) {
                $result['errors'][$repository->full_name] = "Issues in {$repository->full_name} could not be read. Please try again.";

                continue;
            }

            if ($issue) {
                $tickets->push($this->withTask($project, $user, $issue));
            }
        }

        return [...$result, 'tickets' => $tickets->values()->all()];
    }

    /** @return array<string, mixed>|null */
    private function issue(ProjectRepository $repository, int $number): ?array
    {
        if (! $repository->isGitLab() && ! $repository->installation) {
            throw new RepositoryUnavailable("GitHub isn't connected for {$repository->full_name}.");
        }

        $issue = $repository->isGitLab()
            ? $this->gitlab->issue($this->gitlabRepositories->connection($repository), (int) $repository->gitlab_project_id, $number)
            : $this->github->issue((int) $repository->installation->installation_id, $repository->full_name, $number);

        if (! $issue) {
            return null;
        }

        $closed = $issue['state'] === 'closed';

        return [
            'source' => $repository->isGitLab() ? 'gitlab' : 'github',
            'reference' => GitHubIssueImporter::reference($repository, $issue['number']),
            'number' => $issue['number'], 'title' => $issue['title'], 'url' => $issue['url'],
            'status' => $closed ? 'Closed' : 'Open', 'tone' => $closed ? 'success' : 'neutral', 'closed' => $closed,
            'assignees' => $issue['assignees'], 'type' => null, 'priority' => null, 'labels' => $issue['labels'],
            'updated' => self::date($issue['updated_at']), 'description' => Str::limit(trim($issue['body']), 20000),
            'repository_id' => $repository->id, 'repository' => $repository->full_name, 'repository_model' => $repository,
            'suggested' => ['repository' => $repository, 'reason' => 'This issue belongs to '.$repository->full_name.'.'],
        ];
    }

    /**
     * Adds the ticket's task and whether it may be picked up. Same answers as the backlog, plus the repository's own rules
     * about issues, which a list applies by leaving the issue out.
     *
     * @param  array<string, mixed>  $ticket
     * @return array<string, mixed>
     */
    private function withTask(Project $project, User $user, array $ticket): array
    {
        $source = self::TASK_SOURCES[$ticket['source']];
        // A deleted task comes back when its ticket is picked up again (TaskService::import), so it counts as free.
        $task = $project->tasks()->withTrashed()->with('repository', 'repositories', 'creator')->where('source', $source)->where('external_id', $ticket['reference'])->first();
        $hidden = $task === null && TaskService::ticketTaskHiddenFrom($project, $source, $ticket['reference']);
        $task = $task?->trashed() ? null : $task;

        $ticket = [...$ticket, 'task' => $task, 'task_id' => $task?->id, 'hidden_task' => $hidden];
        $blocked = $this->backlog->pickupBlocked($ticket, $user, ($ticket['mine'] ?? false) ? 'mine' : 'all');

        if ($blocked === null && $task === null) {
            $blocked = $this->repositoryRule($ticket) ?? $this->ownershipRule($project, $user, $ticket);
        }

        return [...$ticket, 'pickup_blocked' => $blocked];
    }

    /**
     * @param  array<string, mixed>  $ticket
     * @return array{label: string, title: string}|null
     */
    private function repositoryRule(array $ticket): ?array
    {
        $repository = $ticket['repository_model'];

        if (! $repository) {
            return null;
        }

        $needed = array_diff(array_map('mb_strtolower', $repository->issueLabels()), array_map('mb_strtolower', $ticket['labels']));

        return match (true) {
            $ticket['closed'] => ['label' => 'Closed', 'title' => "This issue is closed on {$repository->providerName()}. Reopen it there to pick it up."],
            ! $repository->show_issues => ['label' => 'Issues turned off', 'title' => "Picking up issues is turned off for {$repository->full_name}. An owner or admin can turn it on in the repository's settings."],
            $needed !== [] => ['label' => 'Label missing', 'title' => "{$repository->full_name} only takes issues labelled ".implode(', ', $repository->issueLabels()).'. Add the label on '.$repository->providerName().' to pick it up.'],
            default => null,
        };
    }

    /**
     * Only owners and admins may pick up Jira tickets that aren't assigned to them, as in every ticket list.
     *
     * @param  array<string, mixed>  $ticket
     * @return array{label: string, title: string}|null
     */
    private function ownershipRule(Project $project, User $user, array $ticket): ?array
    {
        return $ticket['source'] === 'jira' && ! $ticket['mine'] && ! $user->can('manageMembers', $project->organisation)
            ? ['label' => 'Not assigned to you', 'title' => 'This ticket isn\'t assigned to you. Assign it to yourself in Jira to pick it up, or ask an owner or admin.']
            : null;
    }

    /**
     * The repository a Jira ticket most likely belongs to, by the same rules that send tickets there automatically. When
     * they point at a repository this person can't open, nothing is suggested and nothing says why.
     *
     * @param  array<string, mixed>  $ticket
     * @return array{repository: ?ProjectRepository, reason: ?string}
     */
    private function suggest(Project $project, array $ticket): array
    {
        $visible = $project->repositories()->orderBy('full_name')->get();
        [$id, $reason] = RepositoryAccess::unrestricted(function () use ($project, $ticket) {
            if ($routed = $this->jiraIssues->routedRepository($project, $ticket['labels'])) {
                return [$routed->id, 'Suggested by the ticket\'s labels.'];
            }

            $link = $project->jiraLinks()->where('jira_project_key', Str::before($ticket['reference'], '-'))->first();

            if ($link?->default_repository_id) {
                return [$link->default_repository_id, "Suggested because {$link->jira_project_key} tickets go there."];
            }

            return [$project->repositories()->where('jira_default', true)->value('id'), 'Suggested because it is your team\'s default for Jira tickets.'];
        });

        if ($id === null && $visible->count() === 1 && RepositoryAccess::unrestricted(fn () => $project->repositories()->count()) === 1) {
            return ['repository' => $visible->first(), 'reason' => null];
        }

        $repository = $visible->firstWhere('id', $id);

        return ['repository' => $repository, 'reason' => $repository ? $reason : null];
    }

    /** Jira says whether the ticket is assigned to this person: their name in Pilot may not match the one in Jira. */
    private function isMine(JiraConnection $connection, Organisation $organisation, string $key): bool
    {
        return $this->jira->search($connection, $organisation->jira_cloud_id, 'key = "'.$key.'" AND assignee = currentUser()')['issues'] !== [];
    }

    private function connection(Project $project, User $user): ?JiraConnection
    {
        return $this->jira->isConfigured() && $project->organisation->hasJiraSite() ? $this->connections->connectionFor($project->organisation, $user) : null;
    }

    /** @return array{ticket: null, error: string, jira: null} */
    private function missing(string $error): array
    {
        return ['ticket' => null, 'error' => $error, 'jira' => null];
    }

    private static function date(?string $value): ?CarbonImmutable
    {
        try {
            return $value ? CarbonImmutable::parse($value) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
