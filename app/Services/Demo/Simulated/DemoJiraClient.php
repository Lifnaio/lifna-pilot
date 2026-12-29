<?php

namespace App\Services\Demo\Simulated;

use App\Models\JiraAppInstallation;
use App\Models\JiraConnection;
use App\Services\Demo\DemoStore;
use App\Services\Demo\DemoWorld;
use App\Services\Jira\JiraClient;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Jira Cloud, simulated for demonstration environments (decision A56). Tickets come from DemoWorld;
 * moves, assignees, labels, comments and new tickets are kept in DemoStore, so accepting a ticket
 * suggestion in Pilot really changes the simulated ticket and the change is still there later.
 */
class DemoJiraClient extends JiraClient
{
    public function __construct(private readonly DemoStore $store) {}

    public function isConfigured(): bool
    {
        return true;
    }

    public function authorizeUrl(string $state): string
    {
        return DemoWorld::link('demo.external', ['kind' => 'jira-sign-in']);
    }

    public function exchangeCode(string $code): array
    {
        throw new SimulatedIntegrationRefused('Connecting a real Atlassian account is turned off in this demonstration environment.');
    }

    public function sites(string $accessToken): array
    {
        return [['id' => DemoWorld::JIRA_CLOUD_ID, 'url' => self::siteUrl(), 'name' => DemoWorld::JIRA_SITE_NAME]];
    }

    public function search(JiraConnection|JiraAppInstallation $connection, string $cloudId, string $jql, ?string $nextPageToken = null): array
    {
        $me = $this->personFor($connection);

        $issues = collect($this->tickets())
            ->filter(fn (array $ticket) => $this->matches($ticket, $jql, $me))
            ->sortByDesc('updated')
            ->map(fn (array $ticket) => $this->summary($ticket))
            ->values()->all();

        return ['issues' => $nextPageToken === null ? $issues : [], 'next' => null];
    }

    public function issue(JiraConnection|JiraAppInstallation $connection, string $cloudId, string $key): ?array
    {
        $ticket = $this->tickets()[strtoupper($key)] ?? null;

        return $ticket ? [...$this->summary($ticket), 'description' => $ticket['description'], 'attachments' => [], 'links' => []] : null;
    }

    public function attachmentContent(JiraConnection|JiraAppInstallation $connection, string $cloudId, string $id, int $maxBytes): ?string
    {
        return null;
    }

    public function projects(JiraConnection|JiraAppInstallation $connection, string $cloudId): array
    {
        return collect(DemoWorld::jiraProjects())->map(fn (string $name, string $key) => ['key' => $key, 'name' => $name])->values()->all();
    }

    public function statuses(JiraConnection|JiraAppInstallation $connection, string $cloudId, string $projectKey): array
    {
        return collect(DemoWorld::jiraStatuses())->map(fn (array $status, $id) => ['id' => (string) $id, 'name' => $status['name'], 'category' => $status['category']])->values()->all();
    }

    public function statusesOfEach(JiraConnection|JiraAppInstallation $connection, string $cloudId, array $projectKeys): array
    {
        return collect($projectKeys)->mapWithKeys(fn (string $key) => [$key => $this->statuses($connection, $cloudId, $key)])->all();
    }

    public function addComment(JiraConnection|JiraAppInstallation $connection, string $cloudId, string $key, string $text, ?string $token = null): string
    {
        $id = (string) $this->store->next('jira:comment-id', 50001);
        $this->change($key, function (array $state) use ($id, $text, $token) {
            $state['comments'][] = ['id' => $id, 'author' => 'Lifna Pilot', 'created' => now()->toIso8601String(), 'body' => $text, 'from_pilot' => true, 'delivery' => $token];

            return $state;
        });

        return $id;
    }

    public function findComment(JiraConnection|JiraAppInstallation $connection, string $cloudId, string $key, string $token, CarbonInterface $since): ?string
    {
        return collect($this->tickets()[strtoupper($key)]['comments'] ?? [])->firstWhere('delivery', $token)['id'] ?? null;
    }

    public function createIssue(JiraConnection|JiraAppInstallation $connection, string $cloudId, array $ticket): string
    {
        $project = strtoupper($ticket['project']);
        $key = $project.'-'.$this->store->next("jira:key:{$project}", 500);

        $this->store->put("jira:created:{$key}", [
            'summary' => Str::limit($ticket['summary'], 250, ''), 'type' => $ticket['issue_type'] ?? 'Task', 'status' => 'To Do', 'assignee' => null,
            'reporter' => 'chris', 'priority' => $ticket['priority'] ?? 'Medium', 'labels' => array_values($ticket['labels'] ?? []),
            'description' => $ticket['description'], 'repositories' => [],
        ]);
        $this->store->update('jira:created-keys', fn ($keys) => array_values(array_unique([...(array) $keys, $key])));

        return $key;
    }

    public function comments(JiraConnection|JiraAppInstallation $connection, string $cloudId, string $key, int $max = 50): ?array
    {
        $ticket = $this->tickets()[strtoupper($key)] ?? null;

        return $ticket ? array_slice($ticket['comments'], -$max) : null;
    }

    public function addLabel(JiraConnection|JiraAppInstallation $connection, string $cloudId, string $key, string $label): void
    {
        $this->change($key, function (array $state) use ($key, $label) {
            $state['labels'] = array_values(array_unique([...($state['labels'] ?? $this->tickets()[strtoupper($key)]['labels'] ?? []), $label]));

            return $state;
        });
    }

    public function status(JiraConnection|JiraAppInstallation $connection, string $cloudId, string $key): ?array
    {
        $ticket = $this->tickets()[strtoupper($key)] ?? null;

        if (! $ticket) {
            return null;
        }

        $id = DemoWorld::jiraStatusId($ticket['status']);
        $person = $ticket['assignee'] ? DemoWorld::people()[$ticket['assignee']] ?? null : null;

        return [
            'id' => $id, 'name' => $ticket['status'], 'category' => DemoWorld::jiraStatuses()[$id]['category'],
            'assignee' => $person ? ['name' => $person['name'], 'email' => DemoWorld::email($ticket['assignee'])] : null,
        ];
    }

    public function transitions(JiraConnection|JiraAppInstallation $connection, string $cloudId, string $key): array
    {
        $ticket = $this->tickets()[strtoupper($key)] ?? null;
        $statuses = DemoWorld::jiraStatuses();

        if (! $ticket) {
            return [];
        }

        return array_map(fn (string $to) => ['id' => '7'.$to, 'to' => $to, 'to_name' => $statuses[$to]['name']], $statuses[DemoWorld::jiraStatusId($ticket['status'])]['to']);
    }

    public function transition(JiraConnection|JiraAppInstallation $connection, string $cloudId, string $key, string $transitionId): void
    {
        $to = substr($transitionId, 1);
        $status = DemoWorld::jiraStatuses()[$to]['name'] ?? null;

        if ($status === null) {
            throw new SimulatedIntegrationRefused('The simulated Jira site has no such transition.');
        }

        $this->moveTo($key, $status);
    }

    public function assignTo(JiraConnection|JiraAppInstallation $connection, string $cloudId, string $key, string $accountId): void
    {
        $this->assign($key, $accountId);
    }

    /** Demo people are their own account ids. */
    public function ownAccountId(JiraConnection $connection, string $cloudId): ?string
    {
        return $this->personFor($connection);
    }

    public function peopleOn(JiraConnection|JiraAppInstallation $connection, string $cloudId, string $projectKey): array
    {
        $people = [];

        foreach (collect($this->tickets())->where(fn (array $ticket) => Str::before($ticket['key'], '-') === $projectKey)->sortByDesc('updated') as $ticket) {
            foreach (['assignee', 'reporter'] as $as) {
                $id = $ticket[$as] ?? null;

                if (isset(DemoWorld::people()[$id])) {
                    // Priya hides their email, as many people do in Jira, so confirming an account by hand can be tried.
                    $people[$id] ??= ['id' => $id, 'name' => DemoWorld::people()[$id]['name'], 'email' => $id === 'priya' ? null : DemoWorld::email($id), 'on' => $ticket['key'], 'as' => $as, 'updated' => $ticket['updated']];
                }
            }
        }

        return array_values($people);
    }

    public function isAdmin(JiraConnection $connection, string $cloudId): bool
    {
        return true;
    }

    public function token(JiraConnection|JiraAppInstallation $connection): string
    {
        return 'simulated';
    }

    // The simulated site's own controls, used by the simulated ticket page and the seeder.

    public static function siteUrl(): string
    {
        return rtrim(DemoWorld::link('demo.jira.site'), '/');
    }

    public function moveTo(string $key, string $status, ?string $assignee = '__keep'): void
    {
        $this->change($key, function (array $state) use ($status, $assignee) {
            $state['status'] = $status;
            if ($assignee !== '__keep') {
                $state['assignee'] = $assignee;
            }

            return $state;
        });
    }

    /** A comment somebody writes on the simulated ticket page, rather than one Pilot posts. */
    public function commentAs(string $key, string $person, string $text): void
    {
        $id = (string) $this->store->next('jira:comment-id', 50001);
        $this->change($key, function (array $state) use ($id, $person, $text) {
            $state['comments'][] = ['id' => $id, 'author' => DemoWorld::people()[$person]['name'], 'author_id' => $person, 'created' => now()->toIso8601String(), 'body' => $text, 'from_pilot' => false];

            return $state;
        });
    }

    public function assign(string $key, ?string $person): void
    {
        $this->change($key, fn (array $state) => [...$state, 'assignee' => $person]);
    }

    /** @return array<string, array<string, mixed>> every ticket as it stands now, by key */
    public function tickets(): array
    {
        $tickets = DemoWorld::jiraTickets();

        foreach ((array) $this->store->get('jira:created-keys', []) as $key) {
            if ($created = $this->store->get("jira:created:{$key}")) {
                $tickets[$key] = $created;
            }
        }

        foreach ($tickets as $key => $ticket) {
            $state = $this->store->get("jira:ticket:{$key}", []);
            $tickets[$key] = [...$ticket, ...$state, 'key' => $key, 'comments' => $state['comments'] ?? [], 'updated' => $state['updated'] ?? now()->subDays(abs(crc32($key)) % 6)->subHours(abs(crc32($key)) % 20)->toIso8601String()];
        }

        return $tickets;
    }

    private function change(string $key, callable $change): void
    {
        $key = strtoupper($key);
        $this->store->update("jira:ticket:{$key}", fn ($state) => [...$change(is_array($state) ? $state : []), 'updated' => now()->toIso8601String()]);
    }

    private function summary(array $ticket): array
    {
        $person = $ticket['assignee'] ? DemoWorld::people()[$ticket['assignee']]['name'] ?? $ticket['assignee'] : null;

        return [
            'key' => $ticket['key'], 'summary' => $ticket['summary'], 'status' => $ticket['status'],
            'status_category' => DemoWorld::jiraStatuses()[DemoWorld::jiraStatusId($ticket['status'])]['category'],
            'type' => $ticket['type'], 'project' => Str::before($ticket['key'], '-'), 'assignee' => $person,
            'reporter' => DemoWorld::people()[$ticket['reporter']]['name'] ?? null, 'priority' => $ticket['priority'],
            'labels' => $ticket['labels'], 'updated' => $ticket['updated'],
        ];
    }

    /** The demo person whose Atlassian sign-in this is, for "assignee = currentUser()". */
    private function personFor(JiraConnection|JiraAppInstallation $connection): ?string
    {
        if (! $connection instanceof JiraConnection) {
            return null;
        }

        $email = (string) $connection->user?->email;

        return Str::before($email, '@') ?: null;
    }

    /** Understands the JQL Pilot writes (JiraIssueImporter::jql and the pickup and plan-ahead filters). Anything else is ignored. */
    private function matches(array $ticket, string $jql, ?string $me): bool
    {
        $category = DemoWorld::jiraStatuses()[DemoWorld::jiraStatusId($ticket['status'])]['category'];
        $project = Str::before($ticket['key'], '-');

        foreach (preg_split('/\s+AND\s+/i', $jql) ?: [] as $clause) {
            $clause = trim($clause, ' ()');

            $ok = match (true) {
                (bool) preg_match('/^assignee\s*=\s*currentUser\b/i', $clause) => $ticket['assignee'] !== null && $ticket['assignee'] === $me,
                (bool) preg_match('/^assignee\s+is\s+EMPTY/i', $clause) => $ticket['assignee'] === null,
                (bool) preg_match('/^statusCategory\s*!=\s*Done/i', $clause) => $category !== 'done',
                (bool) preg_match('/^statusCategory\s*=\s*"To Do"/i', $clause) => $category === 'new',
                (bool) preg_match('/^statusCategory\s*=\s*"In Progress"/i', $clause) => $category === 'indeterminate',
                (bool) preg_match('/^status\s*=\s*(\d+)/i', $clause, $m) => DemoWorld::jiraStatusId($ticket['status']) === $m[1],
                (bool) preg_match('/^status\s+in\s*\(([^)]*)/i', $clause, $m) => in_array(DemoWorld::jiraStatusId($ticket['status']), array_map(fn ($id) => trim($id, ' "'), explode(',', $m[1])), true),
                (bool) preg_match('/^project\s*=\s*"?([A-Z0-9]+)"?/i', $clause, $m) => strcasecmp($project, $m[1]) === 0,
                (bool) preg_match('/^project\s+in\s*\(([^)]*)/i', $clause, $m) => in_array($project, array_map(fn ($key) => strtoupper(trim($key, ' "')), explode(',', $m[1])), true),
                (bool) preg_match('/^labels\s*=\s*"([^"]+)"/i', $clause, $m) => in_array($m[1], $ticket['labels'], true),
                (bool) preg_match('/^labels\s*!=\s*"([^"]+)"/i', $clause, $m) => ! in_array($m[1], $ticket['labels'], true),
                (bool) preg_match('/^text\s*~\s*"([^"]*)"/i', $clause, $m) => str_contains(strtolower($ticket['summary'].' '.$ticket['description'].' '.$ticket['key']), strtolower(trim($m[1], '*'))),
                (bool) preg_match('/^key\s*=\s*"?([A-Z0-9-]+)"?/i', $clause, $m) => strcasecmp($ticket['key'], $m[1]) === 0,
                default => true,
            };

            if (! $ok) {
                return false;
            }
        }

        return true;
    }
}
