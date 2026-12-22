<?php

namespace App\Services\Reports;

use App\Models\Organisation;
use App\Models\Task;
use App\Models\TaskMessage;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * AI usage and estimated spend for a team, from the token counts Anthropic returns on every
 * reply. Costs use the operator's price table, so they are estimates; the provider's console is
 * the bill.
 */
class SpendReport
{
    // Overnight replies went through the Message Batches API, which bills at half price.
    private const BATCHED = 'case when m.batch_id is null then 0 else 1 end';

    private const TOKENS = 'sum(m.input_tokens) as input_tokens, sum(m.output_tokens) as output_tokens, sum(m.cache_read_tokens) as cache_read_tokens, sum(m.cache_write_tokens) as cache_write_tokens, sum(m.cache_write_1h_tokens) as cache_write_1h_tokens, sum(m.is_reply) as replies';

    /** @return array{total: array<string, mixed>, notes: float, daily: list<array{date: string, cost: ?float}>, unreported: int, models: Collection, repositories: Collection, members: Collection, tasks: Collection} */
    public function for(Organisation $organisation, Carbon $from, Carbon $to, ?int $projectId = null): array
    {
        $base = fn () => $this->base($organisation, $from, $to, $projectId);

        $byModel = $base()->selectRaw('m.model, '.self::BATCHED.' as batched, '.self::TOKENS)->groupBy('m.model', DB::raw(self::BATCHED))->get();

        $daily = $base()->selectRaw('date(m.created_at) as day, m.model, '.self::BATCHED.' as batched, '.self::TOKENS)->groupBy(DB::raw('date(m.created_at)'), 'm.model', DB::raw(self::BATCHED))->get()
            ->groupBy(fn ($row) => substr((string) $row->day, 0, 10))
            ->map(fn ($rows) => $this->summarise($rows));

        // A day nobody used Pilot cost nothing. A day before the team existed, or one whose replies came back without
        // token counts, has no figure at all, and the chart must not draw that as zero.
        $since = $organisation->created_at?->copy()->startOfDay();
        $days = [];
        for ($day = $from->copy()->startOfDay(); $day <= $to; $day->addDay()) {
            $used = $daily[$day->toDateString()] ?? null;
            $days[] = ['date' => $day->toDateString(), 'cost' => match (true) {
                $used !== null => $used['tokens'] > 0 ? round($used['cost'], 4) : null,
                default => $since && $day < $since ? null : 0.0,
            }];
        }

        $total = $this->summarise($byModel);
        // Notes belong to a repository, not a task, so they only join the whole-team view.
        $notes = $projectId ? 0.0 : (float) ($this->notesCost($from, $to, $organisation)[$organisation->id] ?? 0);
        $total['cost'] = round($total['cost'] + $notes, 4);

        return [
            'total' => $total,
            'notes' => $notes,
            'daily' => $days,
            'unreported' => (int) $base()->whereRaw('m.is_reply = 1 and coalesce(m.input_tokens, 0) + coalesce(m.output_tokens, 0) + coalesce(m.cache_read_tokens, 0) + coalesce(m.cache_write_tokens, 0) = 0')->count(),
            'models' => $byModel->groupBy('model')->map(fn ($rows, $model) => ['label' => $model, ...$this->summarise($rows)])->sortByDesc('cost')->values(),
            // By the task's main repository: projects aren't shown any more (21 Dec 2026).
            'repositories' => $this->grouped($base()->leftJoin('project_repositories as r', 'r.id', '=', 't.project_repository_id'), 'r.id', 'r.full_name'),
            'members' => $this->grouped($base()->leftJoin('users as u', 'u.id', '=', 't.created_by'), 't.created_by', 'u.name'),
            // Totals count every task, but a task is only named to someone who may see it (A49).
            'tasks' => $this->grouped($base()->whereIn('t.id', Task::query()->select('id')), 't.id', 't.title', 't.project_id')->take(10)->values(),
        ];
    }

    public function monthToDate(Organisation $organisation): float
    {
        $rows = $this->base($organisation, now()->startOfMonth(), now(), null)
            ->selectRaw('m.model, '.self::BATCHED.' as batched, '.self::TOKENS)->groupBy('m.model', DB::raw(self::BATCHED))->get();

        return round($this->summarise($rows)['cost'] + ($this->notesCost(now()->startOfMonth(), now(), $organisation)[$organisation->id] ?? 0), 4);
    }

    /**
     * What keeping repository notes cost (A34), keyed by organisation id. Notes belong to a
     * repository rather than a task, so they are counted here and not in the per-task breakdown.
     *
     * @return Collection<int, float>
     */
    public function notesCost(Carbon $from, Carbon $to, ?Organisation $organisation = null): Collection
    {
        return DB::table('repository_notes as m')
            ->when($organisation, fn ($q) => $q->where('m.organisation_id', $organisation->id))
            ->whereNotNull('m.model')
            ->whereBetween('m.created_at', [$from, $to])
            ->selectRaw('m.organisation_id, m.model, 0 as batched, sum(m.input_tokens) as input_tokens, sum(m.output_tokens) as output_tokens, sum(m.cache_read_tokens) as cache_read_tokens, sum(m.cache_write_tokens) as cache_write_tokens, 0 as cache_write_1h_tokens, count(*) as replies')
            ->groupBy('m.organisation_id', 'm.model')
            ->get()
            ->groupBy('organisation_id')
            ->map(fn ($rows) => $this->summarise($rows)['cost']);
    }

    /**
     * Estimated spend per team across the whole installation, for the super admin area.
     *
     * @return Collection<int, float> Keyed by organisation id.
     */
    public function perOrganisation(Carbon $from, Carbon $to): Collection
    {
        return $this->base(null, $from, $to, null)
            ->selectRaw('p.organisation_id, m.model, '.self::BATCHED.' as batched, '.self::TOKENS)
            ->groupBy('p.organisation_id', 'm.model', DB::raw(self::BATCHED))
            ->get()
            ->groupBy('organisation_id')
            ->map(fn ($rows) => $this->summarise($rows)['cost'])
            ->pipe(function (Collection $costs) use ($from, $to) {
                foreach ($this->notesCost($from, $to) as $id => $cost) {
                    $costs[$id] = round(($costs[$id] ?? 0) + $cost, 4);
                }

                return $costs;
            });
    }

    private function base(?Organisation $organisation, Carbon $from, Carbon $to, ?int $projectId): Builder
    {
        $columns = ['task_id', 'model', 'created_at', 'input_tokens', 'output_tokens', 'cache_read_tokens', 'cache_write_tokens', 'cache_write_1h_tokens'];

        // Helpers the agent sent run on their own model, so they are priced as separate calls, but
        // they aren't agent replies and were never batched.
        $calls = DB::table('task_messages')
            ->select([...$columns, 'batch_id', DB::raw('1 as is_reply')])
            ->where('role', TaskMessage::ROLE_ASSISTANT)
            ->whereNotNull('model')
            ->unionAll(DB::table('task_helper_runs')->select([...$columns, DB::raw('null as batch_id'), DB::raw('0 as is_reply')]));

        return DB::query()->fromSub($calls, 'm')
            ->join('tasks as t', 't.id', '=', 'm.task_id')
            ->join('projects as p', 'p.id', '=', 't.project_id')
            ->when($organisation, fn ($q) => $q->where('p.organisation_id', $organisation->id))
            ->whereBetween('m.created_at', [$from, $to])
            ->when($projectId, fn ($q) => $q->where('p.id', $projectId));
    }

    private function grouped(Builder $query, string $key, string $label, ?string $extra = null): Collection
    {
        $select = "{$key} as id, {$label} as label, m.model, ".self::BATCHED.' as batched, '.($extra ? "{$extra} as extra, " : '').self::TOKENS;
        $groups = [...array_filter([$key, $label, 'm.model', $extra]), DB::raw(self::BATCHED)];

        return $query->selectRaw($select)->groupBy(...$groups)->get()
            ->groupBy('id')
            ->map(fn ($rows) => [
                'id' => $rows->first()->id,
                'label' => $rows->first()->label,
                'extra' => $rows->first()->extra ?? null,
                ...$this->summarise($rows),
            ])
            ->sortByDesc('cost')
            ->values();
    }

    /** @return array{cost: float, tokens: int, replies: int, cache_rate: float} */
    private function summarise(Collection $rows): array
    {
        $cost = 0.0;
        $input = $output = $read = $write = 0;

        foreach ($rows as $row) {
            $cost += TaskMessage::costOf($row->model, $row, (bool) ($row->batched ?? 0));
            $input += (int) $row->input_tokens;
            $output += (int) $row->output_tokens;
            $read += (int) $row->cache_read_tokens;
            $write += (int) $row->cache_write_tokens;
        }

        $prompt = $input + $read + $write;

        return [
            'cost' => round($cost, 4),
            'tokens' => $input + $output + $read + $write,
            'replies' => (int) $rows->sum('replies'),
            // Share of prompt tokens served from Anthropic's cache, which bills at a tenth of the input price.
            'cache_rate' => $prompt > 0 ? round($read / $prompt, 3) : 0.0,
        ];
    }
}
