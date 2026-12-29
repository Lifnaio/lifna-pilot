<x-settings-page current="spend" width="max-w-6xl" title="Usage and spend" :subtitle="'AI usage for '.$organisation->name">

    @php
        $total = $report['total'];
        $money = fn (float $v) => \App\Services\Reports\AiCurrency::estimate($v);
        // The real highest day, never a stand-in: a chart scale of 1 once showed "Highest day $1.00" beside a total of $0.00.
        $maxDay = (float) max([0, ...array_column($report['daily'], 'cost')]);
        $missingDays = count(array_filter($report['daily'], fn ($day) => $day['cost'] === null));
        $charted = $maxDay > 0;
        $budget = $organisation->monthly_ai_budget !== null ? (float) $organisation->monthly_ai_budget : null;
    @endphp

    <form method="GET" action="{{ route('reports.spend') }}" class="mb-6 flex flex-wrap items-end gap-3">
        <div>
            <x-lifna::label for="period">Period</x-lifna::label>
            <x-lifna::select class="!w-auto" id="period" name="period" data-auto-submit>
                @foreach ($periods as $key => $label)
                    <option value="{{ $key }}" @selected($period === $key)>{{ $label }}</option>
                @endforeach
            </x-lifna::select>
        </div>
        <p class="flex h-9 items-center gap-1.5 text-sm text-fg-muted" data-spend-range><iconify-icon icon="lucide:calendar" aria-hidden="true"></iconify-icon> {{ $from->format($from->isSameYear($to) ? 'j M' : 'j M Y') }} to {{ $to->format('j M Y') }}</p>

        <noscript><x-lifna::button size="sm" variant="secondary">Apply</x-lifna::button></noscript>
    </form>

    @if (\App\Services\Demo\DemoMode::active())
        {{-- Demonstration figures look real, so they must never be mistaken for a bill. --}}
        <x-lifna::alert tone="neutral" icon="lucide:flask-conical" :live="false" class="mb-6" title="Simulated usage" data-spend-simulated>
            This demonstration simulates Claude. The tokens and costs below are made up from each simulated reply so the report has something to show. No AI provider was called and nothing was charged.
        </x-lifna::alert>
    @endif

    <x-lifna::stats class="mb-6" data-spend-stats :items="[
        ['label' => 'Estimated spend', 'value' => $money($total['cost']), 'hint' => $total['replies'] > 0 ? $money(($total['cost'] - $report['notes']) / $total['replies']).' a reply' : null],
        ['label' => 'Tokens', 'value' => number_format($total['tokens']), 'hint' => 'Read and written'],
        ['label' => 'Served from cache', 'value' => $total['tokens'] > 0 ? number_format($total['cache_rate'] * 100).'%' : 'No data', 'hint' => 'Billed at a lower price'],
        ['label' => 'Agent replies', 'value' => number_format($total['replies']), 'hint' => $report['unreported'] > 0 ? number_format($report['unreported']).' without token counts' : null],
    ]" />
    @if ($report['notes'] > 0)
        <p class="-mt-3 mb-6 text-xs text-fg-muted">Includes {{ $money($report['notes']) }} for keeping repository notes, which isn't shown per day or per task.</p>
    @endif

    @if (! $charted)
        {{-- No bars to draw: say why, rather than an empty grid of zeros. --}}
        <x-lifna::card :level="2" padding="p-0" class="mb-6" title="Spend per day" data-spend-empty>
            <div class="px-5 pb-5">
                @if ($total['replies'] === 0)
                    <x-lifna::empty-state icon="lucide:chart-column" title="No AI usage in this period" description="Spend appears here once Pilot writes plans or replies to tasks. Try a longer period to see earlier work." />
                @elseif (\App\Services\Demo\DemoMode::active())
                    <x-lifna::empty-state icon="lucide:flask-conical" title="No spend to chart in this demonstration" :description="'Pilot sent '.number_format($total['replies']).' '.\Illuminate\Support\Str::plural('reply', $total['replies']).' in this period, but the demonstration simulates Claude, so no tokens were used and nothing was charged. A real team sees its daily spend here.'" />
                @else
                    <x-lifna::empty-state icon="lucide:chart-column" title="No spend recorded in this period" :description="'Pilot sent '.number_format($total['replies']).' '.\Illuminate\Support\Str::plural('reply', $total['replies']).', but the AI provider reported no token usage for them, so there is no cost to chart.'" />
                @endif
            </div>
        </x-lifna::card>
    @else
        <x-lifna::chart-panel :columns="1" class="mb-6">
            <x-lifna::chart :level="2" type="bar" title="Estimated spend per day" height="h-40" :axis="true" missing="No data"
                :series="[['label' => 'Spend', 'values' => array_column($report['daily'], 'cost'), 'tone' => 'ink']]"
                :labels="array_map(fn ($day) => \Illuminate\Support\Carbon::parse($day['date'])->format('j M'), $report['daily'])"
                :stats="[['label' => 'Highest day', 'value' => $money($maxDay)], ['label' => 'Total', 'value' => $money($total['cost'])]]"
                :format="$money"
                description="Daily spend chart. The tables below list the same figures." />
            <x-slot:footer>
                <span class="flex items-center gap-1.5"><iconify-icon icon="lucide:info"></iconify-icon> Estimated cost of agent replies, in {{ \App\Services\Reports\AiCurrency::name() }}</span>
                @if ($missingDays > 0)
                    <span class="flex items-center gap-1.5" data-spend-missing><span class="w-3 border-t-2 border-dotted border-line-control" aria-hidden="true"></span> No data for {{ $missingDays }} {{ \Illuminate\Support\Str::plural('day', $missingDays) }}: before the team started, or not reported</span>
                @endif
            </x-slot:footer>
        </x-lifna::chart-panel>
    @endif

    @if ($total['replies'] > 0)
        {{-- Two columns that each keep their own heights, so a short list never leaves an empty card beside a long one. --}}
        <div class="mb-6 grid items-start gap-6 lg:grid-cols-2">
            @foreach ([
                [['By repository', 'Repository', $report['repositories']], ['By model', 'Model', $report['models']]],
                [['By team member', 'Started by', $report['members']], ['Most expensive tasks', 'Task', $report['tasks']]],
            ] as $tables)
                <div class="min-w-0 space-y-6">
                    @foreach ($tables as [$title, $column, $rows])
                        <x-lifna::card :level="2" padding="p-0" :title="$title" data-spend-table="{{ \Illuminate\Support\Str::slug($title) }}">
                            <x-lifna::table :caption="$title.', estimated spend'" :stack="false" class="!rounded-none !border-0 !shadow-none">
                                <thead class="border-y border-line bg-subtle text-left text-xs text-fg-muted">
                                    <tr>
                                        <th scope="col" class="w-full px-5 py-2 font-medium">{{ $column }}</th>
                                        <th scope="col" class="hidden whitespace-nowrap px-3 py-2 text-right font-medium sm:table-cell">Replies</th>
                                        <th scope="col" class="hidden whitespace-nowrap px-3 py-2 text-right font-medium sm:table-cell">Tokens</th>
                                        <th scope="col" class="whitespace-nowrap px-5 py-2 text-right font-medium">Est. spend</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-line">
                                    @forelse ($rows as $row)
                                        <tr>
                                            <td class="px-5 py-2 text-fg [overflow-wrap:anywhere]">
                                                @if ($column === 'Task' && $row['extra'])
                                                    <a href="{{ route('projects.tasks.show', [$row['extra'], $row['id']]) }}" class="hover:underline">{{ $row['label'] ?: 'Untitled task' }}</a>
                                                @else
                                                    {{ $column === 'Model' && $row['label'] ? \App\Services\AI\ModelName::fromId($row['label']) : ($row['label'] ?: 'Unknown') }}
                                                @endif
                                                {{-- On a phone the two counts sit under the name, so names keep the width. --}}
                                                <span class="mt-0.5 block text-xs tabular-nums text-fg-muted sm:hidden">{{ number_format($row['replies']) }} {{ \Illuminate\Support\Str::plural('reply', $row['replies']) }} · {{ number_format($row['tokens']) }} tokens</span>
                                            </td>
                                            <td class="hidden whitespace-nowrap px-3 py-2 text-right align-top tabular-nums text-fg-muted sm:table-cell">{{ number_format($row['replies']) }}</td>
                                            <td class="hidden whitespace-nowrap px-3 py-2 text-right align-top tabular-nums text-fg-muted sm:table-cell">{{ number_format($row['tokens']) }}</td>
                                            <td class="whitespace-nowrap px-5 py-2 text-right align-top font-medium tabular-nums text-fg">{{ $row['tokens'] > 0 ? $money($row['cost']) : 'No data' }}</td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="4" class="px-5 py-3 text-fg-muted">Nothing you can open in this period.</td></tr>
                                    @endforelse
                                </tbody>
                            </x-lifna::table>
                            @if ($column === 'Repository' && count($rows) > 1)
                                <p class="border-t border-line px-5 py-2.5 text-xs text-fg-muted">A task on several repositories counts once, under its main repository.</p>
                            @endif
                        </x-lifna::card>
                    @endforeach
                </div>
            @endforeach
        </div>
    @endif

    <x-lifna::card :level="2" padding="p-0" class="max-w-3xl" title="Monthly budget" subtitle="Set a limit for this team's AI spend each calendar month.">
        <div class="space-y-5 px-5 pb-5">
            @if ($budget)
                <x-lifna::usage-meter label="This month so far" :used="$monthToDate" :quota="$budget" :unit="\App\Services\Reports\AiCurrency::code()" :decimals="2" />
                @if ($monthToDate >= $budget)
                    <x-lifna::alert tone="{{ $organisation->pause_at_budget ? 'danger' : 'warning' }}">
                        {{ $organisation->pause_at_budget ? 'The budget is used up, so the agent is paused until next month or until the budget is raised.' : 'This month\'s spend is over the budget. The agent keeps working because pausing is off.' }}
                    </x-lifna::alert>
                @endif
            @else
                <p class="text-sm text-fg-muted">Spend this month so far is <span class="font-medium text-fg">{{ $money($monthToDate) }}</span>. No budget is set.</p>
            @endif

            <form method="POST" action="{{ route('reports.spend.budget') }}" class="space-y-4">
                @csrf
                @method('PUT')
                <div class="max-w-xs">
                    <x-lifna::label for="monthly_ai_budget">Budget per month ({{ \App\Services\Reports\AiCurrency::code() }})</x-lifna::label>
                    <x-lifna::input id="monthly_ai_budget" name="monthly_ai_budget" type="number" min="1" step="0.01" :value="old('monthly_ai_budget', $organisation->monthly_ai_budget)" placeholder="No limit" :invalid="$errors->has('monthly_ai_budget')" />
                    <x-lifna::field-error :messages="$errors->get('monthly_ai_budget')" />
                </div>
                <input type="hidden" name="pause_at_budget" value="0">
                <x-lifna::checkbox name="pause_at_budget" value="1" :checked="old('pause_at_budget', $organisation->pause_at_budget)" label="Pause the agent when the budget is reached. New replies and builds wait until next month or until the budget is raised. Work already running finishes." />
                <div><x-lifna::button>Save budget</x-lifna::button></div>
            </form>

            <p class="text-xs text-fg-muted">Figures are estimates from the token counts the AI provider returns and the prices in Pilot's configuration. The provider's console is the bill.</p>
        </div>
    </x-lifna::card>
</x-settings-page>
