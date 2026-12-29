<?php

namespace App\Services\Jira;

use App\Models\JiraProjectLink;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Tasks\JiraIssueImporter;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class JiraProjectLinks
{
    /** As many as one workflow can hold choices for. */
    public const MAX_LINKS = 50;

    public const MAX_ROUTE_LABELS = 20;

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Saves the Jira projects given and leaves the others as they are. "new" connects one, "was" is the key it had before, and "remove"
     * disconnects it. Pickup and planning ahead keep running as whoever first turned each on for a link.
     *
     * @param  list<array{key: string, was?: string, new?: bool, remove?: bool, purpose?: string, pickup?: bool, overnight?: bool, filter_label?: string, hidden_statuses?: list<string>, trigger?: string, pickup_statuses?: list<string>, moves?: array<string, ?string>, comment_on_pr?: bool, comment_on_plan?: bool, comment_test_steps?: bool, plan_ahead?: bool, plan_ahead_per_night?: int, plan_ahead_comment?: bool}>  $links
     */
    public function sync(Project $project, User $actor, array $links): void
    {
        DB::transaction(function () use ($project, $actor, $links) {
            // Two people connecting the same Jira project at once wait for each other here, so the second is told it is there.
            Project::query()->whereKey($project->id)->lockForUpdate()->first();
            $existing = $project->jiraLinks()->get()->keyBy('jira_project_key');
            // Only the team's own repositories, so a form can't point tickets across teams.
            $repositoryIds = $project->repositories()->pluck('id')->all();
            $before = $this->describe($existing->values()->all());

            foreach ($links as $index => $link) {
                $key = strtoupper(trim($link['key']));
                $was = strtoupper(trim($link['was'] ?? '')) ?: $key;
                $refuse = fn (string $message) => throw ValidationException::withMessages(["links.{$project->id}.{$index}.key" => $message]);

                if (! empty($link['remove'])) {
                    $existing->pull($was)?->delete();

                    continue;
                }

                if ($key === '') {
                    ! empty($link['new']) ? $refuse('Choose a Jira project to connect.') : null;

                    continue;
                }

                if ($existing->has($key) && (! empty($link['new']) || $was !== $key)) {
                    $refuse("{$key} is already connected. Open it in the list to change what it does.");
                }

                if ($was !== $key) {
                    $existing->pull($was)?->delete();
                }

                if (! $existing->has($key) && $existing->count() >= self::MAX_LINKS) {
                    $refuse('A team can connect up to '.self::MAX_LINKS.' Jira projects. Remove one first.');
                }

                $purpose = array_key_exists($link['purpose'] ?? '', JiraProjectLink::PURPOSES) ? $link['purpose'] : JiraProjectLink::PURPOSE_WORK;
                $current = $existing->get($key);

                $existing[$key] = JiraProjectLink::updateOrCreate(['project_id' => $project->id, 'jira_project_key' => $key], [
                    'purpose' => $purpose,
                    'default_repository_id' => in_array($link['repository'] ?? null, $repositoryIds, true) ? $link['repository'] : null,
                    'pickup_by' => ! empty($link['pickup']) ? ($current?->pickup_by ?? $actor->id) : null,
                    'pickup_overnight' => ! empty($link['overnight']),
                    'filter_label' => trim((string) ($link['filter_label'] ?? '')) ?: null,
                    // Sorted so the same choice always reads the same in the audit trail.
                    'hidden_status_ids' => $this->statusIds($link['hidden_statuses'] ?? []) ?: null,
                    'pickup_trigger' => in_array($link['trigger'] ?? '', JiraProjectLink::TRIGGERS, true) ? $link['trigger'] : JiraProjectLink::TRIGGER_LABEL,
                    'pickup_status_ids' => $this->statusIds($link['pickup_statuses'] ?? []) ?: null,
                    // Workflows hold these for changes now (A99). A form without them keeps what older workflows still go by.
                    'status_moves' => $this->moves($link['moves'] ?? [], $current?->statusMoves() ?? []) ?: null,
                    'comment_on_pull_request' => (bool) ($link['comment_on_pr'] ?? $current?->comment_on_pull_request ?? false),
                    'comment_on_plan_approved' => (bool) ($link['comment_on_plan'] ?? $current?->comment_on_plan_approved ?? $purpose === JiraProjectLink::PURPOSE_WORK),
                    'comment_test_steps' => (bool) ($link['comment_test_steps'] ?? $current?->comment_test_steps ?? $purpose === JiraProjectLink::PURPOSE_WORK),
                    'plan_ahead_by' => ! empty($link['plan_ahead']) && $purpose !== JiraProjectLink::PURPOSE_SUPPORT ? ($current?->plan_ahead_by ?? $actor->id) : null,
                    'plan_ahead_per_night' => max(1, min(JiraProjectLink::MAX_PLAN_AHEAD_PER_NIGHT, (int) ($link['plan_ahead_per_night'] ?? 10))),
                    'plan_ahead_comment' => ! empty($link['plan_ahead_comment']),
                ]);
            }

            $after = $this->describe($existing->values()->all());

            if ($before !== $after) {
                $this->audit->record($project->organisation, $actor, 'project.jira_links_changed', $project, ['from' => $before, 'to' => $after]);
            }
        });
    }

    /**
     * Sets which labels send Jira tickets to which of the project's repositories, and where the rest go.
     * Repositories from other projects are ignored, so a form can't reach across projects or teams.
     *
     * @param  array<int|string, string|list<string>>  $labels  labels by repository id, as typed ("AUC, auc-web") or a list
     */
    public function syncRoutes(Project $project, User $actor, array $labels, ?int $defaultRepositoryId): void
    {
        DB::transaction(function () use ($project, $actor, $labels, $defaultRepositoryId) {
            $repositories = $project->repositories()->lockForUpdate()->orderBy('full_name')->get();
            $before = $this->describeRoutes($repositories);

            foreach ($repositories as $repository) {
                $typed = $labels[$repository->id] ?? [];
                $list = is_array($typed) ? $typed : explode(',', $typed);
                $clean = collect($list)->map(fn ($label) => trim((string) $label))
                    ->filter(fn ($label) => preg_match(JiraIssueImporter::LABEL_PATTERN, $label) === 1)
                    ->unique(fn ($label) => mb_strtolower($label))->take(self::MAX_ROUTE_LABELS)->values()->all();

                $repository->update(['jira_labels' => $clean ?: null, 'jira_default' => $repository->id === $defaultRepositoryId]);
            }

            $after = $this->describeRoutes($repositories);

            if ($before !== $after) {
                $this->audit->record($project->organisation, $actor, 'project.jira_routes_changed', $project, ['from' => $before, 'to' => $after]);
            }
        });
    }

    /**
     * @param  iterable<ProjectRepository>  $repositories
     * @return list<string>
     */
    private function describeRoutes(iterable $repositories): array
    {
        $described = [];

        foreach ($repositories as $repository) {
            if ($repository->jiraLabels() !== [] || $repository->jira_default) {
                $described[] = $repository->full_name.($repository->jira_default ? ' default' : '').($repository->jiraLabels() !== [] ? ' labels:'.implode(',', $repository->jiraLabels()) : '');
            }
        }

        return $described;
    }

    /**
     * @param  list<mixed>  $ids
     * @return list<string>
     */
    private function statusIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids), fn ($id) => preg_match(JiraIssueImporter::STATUS_NUMBER_PATTERN, $id) === 1)));
        sort($ids, SORT_NUMERIC);

        return array_slice($ids, 0, JiraProjectLink::MAX_HIDDEN_STATUSES);
    }

    /**
     * Only known stages and real status ids are kept; a blank choice means "leave the ticket alone", and a stage that wasn't sent keeps its status.
     *
     * @param  array<mixed, mixed>  $moves
     * @param  array<string, string>  $current
     * @return array<string, string>
     */
    private function moves(array $moves, array $current): array
    {
        $clean = [];

        foreach (JiraProjectLink::MOVE_STAGES as $stage) {
            $id = (string) (array_key_exists($stage, $moves) ? $moves[$stage] : ($current[$stage] ?? ''));

            if (preg_match(JiraIssueImporter::STATUS_NUMBER_PATTERN, $id) === 1) {
                $clean[$stage] = $id;
            }
        }

        return $clean;
    }

    /**
     * @param  list<JiraProjectLink>  $links
     * @return list<string>
     */
    private function describe(array $links): array
    {
        $described = array_map(fn (JiraProjectLink $link) => $link->jira_project_key.' '.$link->purpose
            .($link->default_repository_id ? ' to:'.$link->default_repository_id : '')
            .($link->pickup_by ? ' pickup' : '').($link->pickup_by && $link->pickupTrigger() !== JiraProjectLink::TRIGGER_LABEL ? ' on:'.$link->pickupTrigger() : '')
            .($link->pickupStatusIds() !== [] ? ' statuses:'.implode(',', $link->pickupStatusIds()) : '')
            .($link->pickup_overnight ? ' overnight' : '')
            .($link->filter_label ? ' label:'.$link->filter_label : '')
            .($link->hiddenStatusIds() !== [] ? ' hiding:'.implode(',', $link->hiddenStatusIds()) : '')
            .implode('', array_map(fn ($stage, $id) => " {$stage}->{$id}", array_keys($link->statusMoves()), $link->statusMoves()))
            .($link->comment_on_pull_request ? ' comment-on-pr' : '')
            .($link->comment_on_plan_approved ? ' comment-plan' : '')
            .($link->comment_test_steps ? ' comment-test-steps' : '')
            .($link->plan_ahead_by ? ' plan-ahead:'.$link->planAheadPerNight() : '')
            .($link->plan_ahead_by && $link->plan_ahead_comment ? ' plan-ahead-comment' : ''), $links);
        sort($described);

        return $described;
    }
}
