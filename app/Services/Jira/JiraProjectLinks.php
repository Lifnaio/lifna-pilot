<?php

namespace App\Services\Jira;

use App\Models\JiraProjectLink;
use App\Models\Project;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

class JiraProjectLinks
{
    public const MAX_LINKS = 20;

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Replaces a project's Jira links with the given list. Pickup keeps running as whoever first turned it on for a link.
     *
     * @param  list<array{key: string, purpose?: string, pickup?: bool, overnight?: bool, filter_label?: string, hidden_statuses?: list<string>}>  $links
     */
    public function sync(Project $project, User $actor, array $links): void
    {
        DB::transaction(function () use ($project, $actor, $links) {
            $existing = $project->jiraLinks()->lockForUpdate()->get()->keyBy('jira_project_key');
            $before = $this->describe($existing->values()->all());
            $keep = [];

            foreach ($links as $link) {
                $key = strtoupper(trim($link['key']));

                if ($key === '' || isset($keep[$key]) || count($keep) >= self::MAX_LINKS) {
                    continue;
                }

                $purpose = array_key_exists($link['purpose'] ?? '', JiraProjectLink::PURPOSES) ? $link['purpose'] : JiraProjectLink::PURPOSE_WORK;
                $current = $existing->get($key);

                $keep[$key] = JiraProjectLink::updateOrCreate(['project_id' => $project->id, 'jira_project_key' => $key], [
                    'purpose' => $purpose,
                    'pickup_by' => ! empty($link['pickup']) ? ($current?->pickup_by ?? $actor->id) : null,
                    'pickup_overnight' => ! empty($link['overnight']),
                    'filter_label' => trim((string) ($link['filter_label'] ?? '')) ?: null,
                    // Sorted so the same choice always reads the same in the audit trail.
                    'hidden_status_ids' => $this->statusIds($link['hidden_statuses'] ?? []) ?: null,
                ]);
            }

            JiraProjectLink::where('project_id', $project->id)->whereNotIn('jira_project_key', array_keys($keep) ?: [''])->delete();
            $after = $this->describe(array_values($keep));

            if ($before !== $after) {
                $this->audit->record($project->organisation, $actor, 'project.jira_links_changed', $project, ['from' => $before, 'to' => $after]);
            }
        });
    }

    /**
     * @param  list<mixed>  $ids
     * @return list<string>
     */
    private function statusIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids), fn ($id) => preg_match('/^[1-9][0-9]{0,17}$/', $id) === 1)));
        sort($ids, SORT_NUMERIC);

        return array_slice($ids, 0, JiraProjectLink::MAX_HIDDEN_STATUSES);
    }

    /**
     * @param  list<JiraProjectLink>  $links
     * @return list<string>
     */
    private function describe(array $links): array
    {
        $described = array_map(fn (JiraProjectLink $link) => $link->jira_project_key.' '.$link->purpose
            .($link->pickup_by ? ' pickup' : '').($link->pickup_overnight ? ' overnight' : '')
            .($link->filter_label ? ' label:'.$link->filter_label : '')
            .($link->hiddenStatusIds() !== [] ? ' hiding:'.implode(',', $link->hiddenStatusIds()) : ''), $links);
        sort($described);

        return $described;
    }
}
