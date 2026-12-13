<?php

namespace App\Services\Tasks;

use App\Models\JiraConnection;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Services\Jira\JiraClient;
use Illuminate\Support\Str;
use InvalidArgumentException;

class JiraIssueImporter
{
    public const SCOPES = ['mine' => 'Assigned to me', 'all' => 'Everyone\'s tickets'];

    public const STATUSES = ['open' => 'Not done', 'todo' => 'To do', 'in_progress' => 'In progress', 'any' => 'Any status'];

    public const KEY_PATTERN = '/^[A-Z][A-Z0-9_]{0,49}-[1-9][0-9]{0,9}$/';

    public const PROJECT_PATTERN = '/^[A-Z][A-Z0-9_]{0,49}$/';

    private const MAX_BODY = 20000;

    public function __construct(
        private readonly JiraClient $jira,
        private readonly TaskService $tasks,
    ) {}

    /**
     * Builds the JQL from fixed choices and validated values only, so a filter can never inject its own query.
     *
     * @param  array{scope?: string, status?: string, jira_project?: ?string, sprint?: bool, text?: ?string}  $filters
     */
    public static function jql(array $filters): string
    {
        $clauses = [];

        if (($filters['scope'] ?? 'mine') !== 'all') {
            $clauses[] = 'assignee = currentUser()';
        }

        $clauses[] = match ($filters['status'] ?? 'open') {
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

        if (! empty($filters['sprint'])) {
            $clauses[] = 'sprint in openSprints()';
        }

        $text = Str::limit(Str::squish((string) ($filters['text'] ?? '')), 100, '');

        if ($text !== '') {
            $clauses[] = 'text ~ "'.addcslashes($text, '"\\').'"';
        }

        return implode(' AND ', array_filter($clauses)).' ORDER BY updated DESC';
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
            ->pluck('id', 'external_id');

        $result['issues'] = array_map(fn ($issue) => [...$issue, 'task_id' => $imported[$issue['key']] ?? null], $result['issues']);

        return $result;
    }

    /** Returns null when the ticket doesn't exist or this person can't see it. */
    public function import(Project $project, User $actor, JiraConnection $connection, ProjectRepository $repository, string $key, bool $overnight = false): ?Task
    {
        $existing = $project->tasks()->where('source', Task::SOURCE_JIRA)->where('external_id', $key)->first();

        if ($existing) {
            return $existing;
        }

        $organisation = $project->organisation;
        $issue = $this->jira->issue($connection, $organisation->jira_cloud_id, $key);

        // Jira can answer for a moved ticket under its new key; store the key it actually has.
        if (! $issue || ! preg_match(self::KEY_PATTERN, $issue['key'])) {
            return null;
        }

        return $this->tasks->import(
            $project,
            $actor,
            $repository,
            Task::SOURCE_JIRA,
            $issue['key'],
            $organisation->jira_site_url.'/browse/'.$issue['key'],
            $issue['summary'] ?: $issue['key'],
            $this->describe($issue),
            $overnight,
        );
    }

    /** @param  array<string, mixed>  $issue */
    private function describe(array $issue): string
    {
        $about = array_filter([$issue['type'], $issue['status'] !== '' ? 'status '.$issue['status'] : null, $issue['priority'] ? 'priority '.$issue['priority'] : null]);
        $lines = ["Imported from Jira {$issue['key']}".($about ? ' ('.implode(', ', $about).')' : '').($issue['reporter'] ? ", reported by {$issue['reporter']}." : '.')];

        if ($issue['labels'] !== []) {
            $lines[] = 'Labels: '.implode(', ', $issue['labels']);
        }

        $body = trim($issue['description']);
        $lines[] = '';
        $lines[] = $body === '' ? '(The ticket has no description.)' : Str::limit($body, self::MAX_BODY, "\n\n(Cut short; the full ticket is in Jira.)");

        return implode("\n", $lines);
    }
}
