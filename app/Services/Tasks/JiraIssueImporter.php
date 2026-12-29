<?php

namespace App\Services\Tasks;

use App\Models\JiraAppInstallation;
use App\Models\JiraConnection;
use App\Models\JiraProjectLink;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Models\Workflow;
use App\Services\Jira\JiraClient;
use App\Services\Jira\JiraFollowThrough;
use App\Services\Repositories\RepositoryAccess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;

class JiraIssueImporter
{
    public const SCOPES = ['mine' => 'Assigned to me', 'all' => 'Everyone\'s tickets'];

    public const STATUSES = ['open' => 'Not done', 'todo' => 'To do', 'in_progress' => 'In progress', 'any' => 'Any status'];

    public const KEY_PATTERN = '/^[A-Z][A-Z0-9_]{0,49}-[1-9][0-9]{0,9}$/';

    public const PROJECT_PATTERN = '/^[A-Z][A-Z0-9_]{0,49}$/';

    /** A Jira status, chosen from the projects' own, is passed as "status:<id>", or with every id it has where several projects share its name. */
    public const STATUS_ID_PATTERN = '/^status:([1-9][0-9]{0,17}(?:,[1-9][0-9]{0,17}){0,99})$/';

    public const LABEL_PATTERN = '/^[A-Za-z0-9_.-]{1,100}$/';

    public const STATUS_NUMBER_PATTERN = '/^[1-9][0-9]{0,17}$/';

    private const MAX_BODY = 20000;

    public function __construct(
        private readonly JiraClient $jira,
        private readonly TaskService $tasks,
        private readonly JiraFollowThrough $followThrough,
    ) {}

    /**
     * Builds the JQL from fixed choices and validated values only, so a filter can never inject its own query.
     *
     * "saved" holds each linked Jira project's saved filters by key. They only narrow tickets from that Jira project.
     *
     * @param  array{scope?: string, status?: string, jira_project?: ?string, jira_projects?: list<string>, label?: ?string, sprint?: bool, text?: ?string, pickup?: array{label?: ?string, status_ids?: list<string>}, saved?: array<string, array{label?: ?string, hidden_status_ids?: list<string>}>}  $filters
     */
    public static function jql(array $filters): string
    {
        $clauses = [];

        if (($filters['scope'] ?? 'mine') !== 'all') {
            $clauses[] = 'assignee = currentUser()';
        }

        $status = (string) ($filters['status'] ?? 'open');
        $clauses[] = preg_match(self::STATUS_ID_PATTERN, $status, $match) ? (str_contains($match[1], ',') ? "status in ({$match[1]})" : "status = {$match[1]}") : match ($status) {
            'todo' => 'statusCategory = "To Do"',
            'in_progress' => 'statusCategory = "In Progress"',
            'any' => null,
            default => 'statusCategory != Done',
        };

        $project = strtoupper(trim((string) ($filters['jira_project'] ?? '')));

        if ($project !== '') {
            if (! preg_match(self::PROJECT_PATTERN, $project)) {
                throw new InvalidArgumentException('A Jira project key is letters and numbers, like SHOP.');
            }
            $clauses[] = "project = \"{$project}\"";
        }

        $projects = array_values(array_unique(array_map(fn ($key) => strtoupper(trim((string) $key)), $filters['jira_projects'] ?? [])));

        if ($projects !== []) {
            foreach ($projects as $key) {
                if (! preg_match(self::PROJECT_PATTERN, $key)) {
                    throw new InvalidArgumentException('A Jira project key is letters and numbers, like SHOP.');
                }
            }
            $clauses[] = 'project in ("'.implode('", "', $projects).'")';
        }

        $label = (string) ($filters['label'] ?? '');

        if ($label !== '') {
            if (! preg_match(self::LABEL_PATTERN, $label)) {
                throw new InvalidArgumentException('A Jira label is letters, numbers, dots, dashes and underscores.');
            }
            $clauses[] = "labels = \"{$label}\"";
        }

        if (isset($filters['pickup'])) {
            $clauses[] = self::pickupClause($filters['pickup']);
        }

        foreach ($filters['saved'] ?? [] as $key => $saved) {
            $clauses[] = self::savedClause((string) $key, $saved);
        }

        if (! empty($filters['sprint'])) {
            $clauses[] = 'sprint in openSprints()';
        }

        $text = Str::limit(Str::squish((string) ($filters['text'] ?? '')), 100, '');

        if ($text !== '') {
            $clauses[] = 'text ~ "'.addcslashes($text, '"\\').'"';
        }

        return implode(' AND ', array_filter($clauses)).' ORDER BY updated DESC';
    }

    /** @param  array{label?: ?string, hidden_status_ids?: list<string>}  $saved */
    private static function savedClause(string $key, array $saved): ?string
    {
        $key = strtoupper(trim($key));

        if (! preg_match(self::PROJECT_PATTERN, $key)) {
            throw new InvalidArgumentException('A Jira project key is letters and numbers, like SHOP.');
        }

        $conditions = [];
        $label = (string) ($saved['label'] ?? '');

        if ($label !== '') {
            if (! preg_match(self::LABEL_PATTERN, $label)) {
                throw new InvalidArgumentException('A Jira label is letters, numbers, dots, dashes and underscores.');
            }
            $conditions[] = "labels = \"{$label}\"";
        }

        $ids = self::statusIds($saved['hidden_status_ids'] ?? []);

        if ($ids !== []) {
            $conditions[] = 'status not in ('.implode(', ', $ids).')';
        }

        // Tickets from other Jira projects pass straight through, so one project's filters never hide another's tickets.
        return $conditions === [] ? null : "(project != \"{$key}\" OR (".implode(' AND ', $conditions).'))';
    }

    /**
     * @param  list<mixed>  $ids
     * @return list<string>
     */
    private static function statusIds(array $ids): array
    {
        $ids = array_values(array_unique(array_map('strval', $ids)));

        foreach ($ids as $id) {
            if (! preg_match(self::STATUS_NUMBER_PATTERN, $id)) {
                throw new InvalidArgumentException('A Jira status id is a number.');
            }
        }

        return $ids;
    }

    /**
     * What starts a ticket under automatic pickup: the pickup label on a ticket that isn't done, or reaching a chosen status.
     *
     * @param  array{label?: ?string, status_ids?: list<string>}  $pickup
     */
    private static function pickupClause(array $pickup): string
    {
        $label = (string) ($pickup['label'] ?? '');
        $ids = self::statusIds($pickup['status_ids'] ?? []);

        if ($label !== '' && ! preg_match(self::LABEL_PATTERN, $label)) {
            throw new InvalidArgumentException('A Jira label is letters, numbers, dots, dashes and underscores.');
        }

        if ($ids === [] && $label === '') {
            throw new InvalidArgumentException('Pickup needs a label or at least one status.');
        }

        $byLabel = "labels = \"{$label}\" AND statusCategory != Done";
        $byStatus = 'status in ('.implode(', ', $ids).')';

        return match (true) {
            $ids === [] => $byLabel,
            $label === '' => $byStatus,
            default => "(({$byLabel}) OR {$byStatus})",
        };
    }

    /**
     * The saved filters of a Pilot project's linked Jira projects, ready for jql().
     *
     * @return array<string, array{label: string, hidden_status_ids: list<string>}>
     */
    public static function savedFilters(Project $project): array
    {
        return $project->jiraLinks()->get()
            ->filter->hasSavedFilters()
            ->mapWithKeys(fn (JiraProjectLink $link) => [$link->jira_project_key => $link->savedFilters()])
            ->all();
    }

    /** @return list<array{key: string, name: string}> */
    public function jiraProjects(Organisation $organisation, JiraConnection $connection): array
    {
        $cloudId = $organisation->jira_cloud_id;

        // Cached per person, because Jira shows each account a different set of projects.
        return Cache::remember("pilot:jira-projects:{$connection->id}:{$cloudId}", 600, fn () => $this->jira->projects($connection, $cloudId));
    }

    /** @return list<array{id: string, name: string, category: string}> */
    public function jiraStatuses(Project $project, JiraConnection $connection, string $jiraProject): array
    {
        if (! preg_match(self::PROJECT_PATTERN, $jiraProject)) {
            return [];
        }
        $cloudId = $project->organisation->jira_cloud_id;

        return Cache::remember($this->statusesKey($connection, $cloudId, $jiraProject), 600, fn () => $this->jira->statuses($connection, $cloudId, $jiraProject));
    }

    /**
     * The same for many Jira projects at once, kept as long. One that can't be read just now is left out.
     *
     * @param  list<string>  $jiraProjects
     * @return array<string, list<array{id: string, name: string, category: string}>>
     */
    public function jiraStatusesOfEach(Organisation $organisation, JiraConnection $connection, array $jiraProjects): array
    {
        $cloudId = $organisation->jira_cloud_id;
        $jiraProjects = array_values(array_filter($jiraProjects, fn (string $key) => preg_match(self::PROJECT_PATTERN, $key) === 1));
        $kept = array_filter(array_combine($jiraProjects, array_map(fn (string $key) => Cache::get($this->statusesKey($connection, $cloudId, $key)), $jiraProjects)), is_array(...));
        $missing = array_values(array_diff($jiraProjects, array_keys($kept)));
        $read = $missing === [] ? [] : $this->jira->statusesOfEach($connection, $cloudId, $missing);

        foreach ($read as $key => $statuses) {
            Cache::put($this->statusesKey($connection, $cloudId, $key), $statuses, 600);
        }

        return [...$kept, ...$read];
    }

    private function statusesKey(JiraConnection $connection, string $cloudId, string $jiraProject): string
    {
        return "pilot:jira-statuses:{$connection->id}:{$cloudId}:{$jiraProject}";
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{issues: list<array<string, mixed>>, next: ?string}
     */
    public function list(Project $project, JiraConnection $connection, array $filters, ?string $page = null): array
    {
        $result = $this->jira->search($connection, $project->organisation->jira_cloud_id, self::jql($filters), $page);

        $imported = $project->tasks()->where('source', Task::SOURCE_JIRA)
            ->whereIn('external_id', array_column($result['issues'], 'key'))
            ->get(['id', 'external_id', 'status', 'planned_ahead_at', 'picked_up_at', 'needs_design'])
            ->keyBy('external_id');

        $result['issues'] = array_map(function (array $issue) use ($imported) {
            $task = $imported->get($issue['key']);

            // Planned overnight and waiting: the ticket can still be picked up, and the plan comes with it.
            return [...$issue, 'task_id' => $task?->id, 'planned_ahead' => $task?->isWaitingForPickup() ? $task : null];
        }, $result['issues']);

        return $result;
    }

    /**
     * A ticket to preview before picking it up. Only tickets from Jira projects linked to this Pilot project, the same
     * ones the Tickets tab lists, so the preview can't be used to read the rest of the Jira site. Returns null when the
     * ticket isn't one of those, doesn't exist, or this person can't see it. A team that has linked no Jira project lists
     * every ticket the person can see, so there it previews them too.
     *
     * @return array<string, mixed>|null
     */
    public function preview(Project $project, JiraConnection $connection, string $key): ?array
    {
        $linked = $project->jiraLinks()->pluck('jira_project_key')->all();

        if (! preg_match(self::KEY_PATTERN, $key) || ($linked !== [] && ! in_array(explode('-', $key)[0], $linked, true))) {
            return null;
        }

        $issue = $this->jira->issue($connection, $project->organisation->jira_cloud_id, $key);

        // A moved ticket answers under its new key, which may belong to a project that isn't linked.
        if (! $issue || ! preg_match(self::KEY_PATTERN, $issue['key']) || ($linked !== [] && ! in_array($issue['project'], $linked, true))) {
            return null;
        }

        return [
            ...$issue,
            'url' => $project->organisation->jira_site_url.'/browse/'.$issue['key'],
            'description' => Str::limit(trim($issue['description']), self::MAX_BODY, "\n\n(Cut short; the full ticket is in Jira.)"),
            'task' => $project->tasks()->where('source', Task::SOURCE_JIRA)->where('external_id', $issue['key'])->first(),
            'routed' => $this->routedRepository($project, $issue['labels']),
        ];
    }

    /**
     * Returns null when the ticket doesn't exist or this person can't see it.
     *
     * @param  bool  $plannedAhead  started by the nightly plan-ahead run: nobody owns it until someone picks it up
     * @param  iterable<ProjectRepository>  $also
     * @param  bool  $chosen  a person chose the repository for this ticket, so its labels don't send it elsewhere
     */
    public function import(Project $project, User $actor, JiraConnection|JiraAppInstallation $connection, ProjectRepository $repository, string $key, bool $overnight = false, bool $plannedAhead = false, iterable $also = [], ?Workflow $workflow = null, bool $chosen = false): ?Task
    {
        $existing = $project->tasks()->where('source', Task::SOURCE_JIRA)->where('external_id', $key)->first();

        if ($existing) {
            // Picking up a ticket Pilot already planned overnight hands that plan to whoever picks it up.
            if (! $plannedAhead && $existing->isWaitingForPickup()) {
                $this->tasks->pickUp($existing, $actor);
            }

            return $existing->fresh();
        }

        $organisation = $project->organisation;
        $issue = $this->jira->issue($connection, $organisation->jira_cloud_id, $key);

        // Jira can answer for a moved ticket under its new key; store the key it actually has.
        if (! $issue || ! preg_match(self::KEY_PATTERN, $issue['key'])) {
            return null;
        }

        $task = $this->tasks->import(
            $project,
            $actor,
            $chosen ? $repository : ($this->routedRepository($project, $issue['labels']) ?? $repository),
            Task::SOURCE_JIRA,
            $issue['key'],
            $organisation->jira_site_url.'/browse/'.$issue['key'],
            $issue['summary'] ?: $issue['key'],
            $this->describe($issue),
            $overnight,
            $this->isSupport($project, $issue['project']) ? Task::MODE_TRIAGE : Task::MODE_CHANGE,
            ['ticket_files' => self::files($issue), 'ticket_files_checked_at' => now()],
            $plannedAhead,
            $also,
            $workflow,
        );

        if ($task->wasRecentlyCreated && ! $plannedAhead) {
            $this->followThrough->reached($task, JiraProjectLink::STAGE_PICKED_UP);
        }

        return $task;
    }

    /**
     * Checks the ticket again for files added since it was picked up. Runs as the person asking,
     * so Jira's permissions decide; returns false when they can no longer see the ticket.
     */
    public function refreshFiles(Task $task, JiraConnection $connection): bool
    {
        $issue = $this->jira->issue($connection, $task->project->organisation->jira_cloud_id, $task->external_id);

        if (! $issue) {
            return false;
        }

        $task->update(['ticket_files' => self::files($issue), 'ticket_files_checked_at' => now()]);

        return true;
    }

    /**
     * @param  array<string, mixed>  $issue
     * @return array{attachments: list<array<string, mixed>>}
     */
    private static function files(array $issue): array
    {
        return ['attachments' => $issue['attachments'] ?? []];
    }

    /**
     * The repository a team sends tickets with these labels to. Jira labels are matched ignoring case, and when a
     * ticket matches more than one repository, the first by name wins so the choice never depends on save order.
     *
     * @param  list<string>  $labels
     */
    public function routedRepository(Project $project, array $labels): ?ProjectRepository
    {
        $labels = array_map('mb_strtolower', $labels);

        return $labels === [] ? null : $project->repositories()->whereNotNull('jira_labels')->orderBy('full_name')->get()
            ->first(fn (ProjectRepository $repository) => array_intersect(array_map('mb_strtolower', $repository->jiraLabels()), $labels) !== []);
    }

    /**
     * The repository a ticket belongs to by the team's own settings: its labels, its Jira project's repository, the team's
     * default, or the only one there is. Null when nothing says, so the person is asked instead of being given the first by name.
     */
    public function repositoryFor(Project $project, JiraConnection $connection, string $key): ?ProjectRepository
    {
        // Already a task: picking it up opens that one, whichever repository it is on.
        if ($task = $project->tasks()->where('source', Task::SOURCE_JIRA)->where('external_id', $key)->first()) {
            return $task->repository;
        }

        // import() still lets the ticket's labels send it elsewhere.
        if ($default = $this->defaultRepositoryFor($project, $key)) {
            return $default;
        }

        $issue = $project->repositories()->whereNotNull('jira_labels')->exists() ? $this->jira->issue($connection, $project->organisation->jira_cloud_id, $key) : null;

        return $issue ? $this->routedRepository($project, $issue['labels']) : null;
    }

    /** Where this Jira project's tickets go when no label says otherwise, or null when the team hasn't said. */
    public function defaultRepositoryFor(Project $project, string $key): ?ProjectRepository
    {
        $link = $project->jiraLinks()->where('jira_project_key', explode('-', $key)[0])->first();

        return $link?->defaultRepository
            ?? $project->repositories()->where('jira_default', true)->first()
            ?? (RepositoryAccess::unrestricted(fn () => $project->repositories()->count()) === 1 ? $project->repositories()->first() : null);
    }

    /** @param  array<string, mixed>  $issue */
    private function describe(array $issue): string
    {
        $about = array_filter([$issue['type'], $issue['status'] !== '' ? 'status '.$issue['status'] : null, $issue['priority'] ? 'priority '.$issue['priority'] : null]);
        $lines = ["Picked up from Jira {$issue['key']}".($about ? ' ('.implode(', ', $about).')' : '').($issue['reporter'] ? ", reported by {$issue['reporter']}." : '.')];

        if ($issue['labels'] !== []) {
            $lines[] = 'Labels: '.implode(', ', $issue['labels']);
        }

        $body = trim($issue['description']);
        $lines[] = '';
        $lines[] = $body === '' ? '(The ticket has no description.)' : Str::limit($body, self::MAX_BODY, "\n\n(Cut short; the full ticket is in Jira.)");

        return implode("\n", $lines);
    }

    private function isSupport(Project $project, string $jiraProject): bool
    {
        return $project->jiraLinks()->where('jira_project_key', $jiraProject)->where('purpose', JiraProjectLink::PURPOSE_SUPPORT)->exists();
    }
}
