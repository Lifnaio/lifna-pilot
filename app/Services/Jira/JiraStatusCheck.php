<?php

namespace App\Services\Jira;

use App\Models\JiraConnection;
use App\Models\JiraProjectLink;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Tasks\JiraIssueImporter;
use App\Services\Workflows\JiraSteps;
use App\Services\Workflows\WorkflowSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Compares the statuses a workflow names with the ones each Jira project really has, and the moves Jira's own workflow allows
 * between them. Reads Jira as the person looking and never writes to it.
 */
class JiraStatusCheck
{
    public const ALLOWED = 'allowed';

    public const REFUSED = 'refused';

    public const UNKNOWN = 'unknown';

    private const SAMPLES = 3;

    public function __construct(
        private readonly JiraClient $jira,
        private readonly JiraConnectionService $connections,
        private readonly JiraIssueImporter $importer,
    ) {}

    /**
     * The team's Jira projects that send work through a workflow. Support projects are triaged instead.
     *
     * @return Collection<int, JiraProjectLink>
     */
    public function links(Organisation $organisation): Collection
    {
        return $organisation->hasJiraSite()
            ? JiraProjectLink::query()->with(['project', 'defaultRepository'])->whereIn('project_id', $organisation->projects()->select('id'))
                ->where('purpose', '!=', JiraProjectLink::PURPOSE_SUPPORT)->orderBy('id')->get()
            : collect();
    }

    /**
     * Each Jira project's statuses by key, leaving out the ones this person can't read just now.
     *
     * @param  Collection<int, JiraProjectLink>  $links
     * @return array<string, list<array{id: string, name: string, category: string}>>
     */
    public function statuses(Organisation $organisation, User $user, Collection $links): array
    {
        $connection = $links->isEmpty() ? null : $this->connections->connectionFor($organisation, $user);
        $statuses = [];

        foreach ($connection ? $links : [] as $link) {
            try {
                // A project with no statuses at all is one this account can't see, which says nothing about the choices.
                $statuses[$link->jira_project_key] = $this->importer->jiraStatuses($link->project, $connection, $link->jira_project_key) ?: null;
            } catch (JiraNeedsReconnect|RequestException|ConnectionException) {
                // The choices are kept as they are, and the page says why they can't be changed.
            }
        }

        return array_filter($statuses);
    }

    /**
     * Statuses the workflow would move tickets to that Jira no longer has, in words.
     *
     * @param  Collection<int, JiraProjectLink>  $links
     * @param  array<string, list<array{id: string, name: string, category: string}>>  $statuses
     * @return list<string>
     */
    public function problems(WorkflowSettings $settings, Collection $links, array $statuses): array
    {
        return $links->filter(fn (JiraProjectLink $link) => isset($statuses[$link->jira_project_key]))->flatMap(function (JiraProjectLink $link) use ($settings, $statuses) {
            $rules = $link->following($settings);
            $known = array_column($statuses[$link->jira_project_key], 'id');

            return collect(JiraSteps::order($settings))
                ->filter(fn (string $event) => $rules->statusFor($event) !== null && ! in_array($rules->statusFor($event), $known, true))
                ->map(fn (string $event) => "{$link->jira_project_key} no longer has the status chosen for \"".lcfirst(JiraProjectLink::STAGES[$event]).'". Choose another.');
        })->values()->all();
    }

    /**
     * Whether Jira lets a ticket make each move, found by asking about real tickets that are where the workflow would have left them.
     * Jira only tells for one ticket at a time, so a status with no tickets in it stays unknown, and a yes is about those tickets only.
     *
     * @param  list<array{id: string, name: string, category: string}>  $statuses
     * @return array<string, array{state: string, text: string}> by step
     */
    public function moves(WorkflowSettings $settings, JiraProjectLink $link, User $user, array $statuses): array
    {
        $organisation = $link->project->organisation;
        $connection = $this->connections->connectionFor($organisation, $user);
        $rules = $link->following($settings);
        $names = array_column($statuses, 'name', 'id');
        $from = null;
        $found = [];

        foreach ($connection ? JiraSteps::order($settings) : [] as $event) {
            $to = $rules->statusFor($event);

            if ($to === null || ! isset($names[$to])) {
                continue;
            }

            if ($to !== $from) {
                $found[$event] = $this->move($connection, $organisation, $link->jira_project_key, $from, $to, $names);
            }
            $from = $to;
        }

        return $found;
    }

    /**
     * @param  array<string, string>  $names
     * @return array{state: string, text: string}
     */
    private function move(JiraConnection $connection, Organisation $organisation, string $project, ?string $from, string $to, array $names): array
    {
        $start = $from === null ? 'a ticket nobody has started' : "a ticket in {$names[$from]}";
        $where = $from === null ? 'statusCategory = "To Do"' : "status = {$from}";

        try {
            // Jira can give each issue type its own workflow, so one ticket of each type found is asked, up to a few.
            $samples = Cache::remember("pilot:jira-moves:v2:{$connection->id}:{$organisation->jira_cloud_id}:{$project}:".($from ?? 'new'), 300, fn (): array => collect($this->jira->search($connection, $organisation->jira_cloud_id, "project = \"{$project}\" AND {$where} ORDER BY updated DESC")['issues'])
                ->unique('type')->take(self::SAMPLES)
                ->map(fn (array $issue) => ['name' => $issue['key'].($issue['type'] !== '' ? " ({$issue['type']})" : ''), 'to' => array_column($this->jira->transitions($connection, $organisation->jira_cloud_id, $issue['key']), 'to')])
                ->values()->all());
        } catch (JiraNeedsReconnect|RequestException|ConnectionException) {
            return ['state' => self::UNKNOWN, 'text' => 'Jira couldn\'t be asked about this move just now.'];
        }

        [$allowed, $refused] = collect($samples)->partition(fn (array $sample) => in_array($to, $sample['to'], true))->map(fn ($part) => $part->pluck('name')->join(', ', ' and '));

        return match (true) {
            $samples === [] => ['state' => self::UNKNOWN, 'text' => "Not checked: Jira has no ticket to try it on ({$start})."],
            $refused === '' => ['state' => self::ALLOWED, 'text' => "Jira allows this move. Checked on {$allowed}, without changing anything."],
            $allowed !== '' => ['state' => self::REFUSED, 'text' => "Jira allows this move for {$allowed}, but not for {$refused}. Choose another status, or add the move in Jira."],
            default => ['state' => self::REFUSED, 'text' => "Jira has no move from {$start} straight to {$names[$to]}. Checked on {$refused}. Choose another status, or add the move in Jira."],
        };
    }
}
