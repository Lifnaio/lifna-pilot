<x-settings-page current="spend" width="max-w-6xl" title="Usage and spend" :subtitle="'AI usage for '.$organisation->name">

    @php
        $total = $report['total'];
        $money = fn (float $v) => \App\Services\Reports\AiCurrency::estimate($v);
        // The real highest day, never a stand-in: a chart scale of 1 once showed "Highest day $1.00" beside a total of $0.00.
        $maxDay = (float) max(array_column($report['daily'], 'cost') ?: [0]);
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

        <noscript><x-lifna::button size="sm" variant="secondary">Apply</x-lifna::button></noscript>
    </form>

    @if (\App\Services\Demo\DemoMode::active())
        {{-- Demonstration figures look real, so they must never be mistaken for a bill. --}}
        <x-lifna::alert tone="neutral" icon="lucide:flask-conical" :live="false" class="mb-6" title="Simulated usage" data-spend-simulated>
            This demonstration simulates Claude. The tokens and costs below are made up from each simulated reply so the report has something to show. No AI provider was called and nothing was charged.
        </x-lifna::alert>
    @endif

    {{-- One panel split by hairlines rather than four separate cards. --}}
    <div class="mb-6 grid grid-cols-2 overflow-hidden rounded-card border border-line bg-surface shadow-surface lg:grid-cols-4 [&>*]:border-line max-lg:[&>*:nth-child(even)]:border-l max-lg:[&>*:nth-child(n+3)]:border-t lg:[&>*+*]:border-l">
        @foreach ([
            ['Estimated spend', $money($total['cost']), 'lucide:wallet'],
            ['Tokens', number_format($total['tokens']), 'lucide:hash'],
            ['Served from cache', number_format($total['cache_rate'] * 100, 0).'%', 'lucide:zap'],
            ['Agent replies', number_format($total['replies']), 'lucide:message-square'],
        ] as [$label, $value, $icon])
            <div class="px-4 py-3.5">
                <div class="flex items-center gap-1.5 text-xs text-fg-muted"><iconify-icon icon="{{ $icon }}" class="text-fg-subtle"></iconify-icon> {{ $label }}</div>
                <div class="mt-1 font-mono text-lg font-medium tabular-nums tracking-tight text-fg" data-stat="{{ \Illuminate\Support\Str::slug($label) }}">{{ $value }}</div>
            </div>
        @endforeach
    </div>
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
            <x-lifna::chart :level="2" type="bar" title="Spend per day" height="h-40"
                :series="[['label' => 'Spend', 'values' => array_column($report['daily'], 'cost'), 'tone' => 'ink']]"
                :labels="array_map(fn ($day) => \Illuminate\Support\Carbon::parse($day['date'])->format('D j M'), $report['daily'])"
                :stats="[['label' => 'Highest day', 'value' => $money($maxDay)], ['label' => 'Total', 'value' => $money($total['cost'])]]"
                :format="$money"
                description="Daily spend chart. The tables below list the same figures." />
            <x-slot:footer>
                <span class="flex items-center gap-1.5"><iconify-icon icon="lucide:calendar"></iconify-icon> {{ \Illuminate\Support\Carbon::parse($report['daily'][0]['date'])->format('j M') }} to {{ \Illuminate\Support\Carbon::parse(end($report['daily'])['date'])->format('j M') }}</span>
                <span class="flex items-center gap-1.5"><iconify-icon icon="lucide:info"></iconify-icon> Estimated cost of agent replies, in {{ \App\Services\Reports\AiCurrency::name() }}</span>
            </x-slot:footer>
        </x-lifna::chart-panel>
    @endif

    @if ($total['replies'] > 0)
        <div class="mb-6 grid gap-6 lg:grid-cols-2">
            @foreach ([
                ['By repository', 'Repository', $report['repositories']],
                ['By team member', 'Started by', $report['members']],
                ['By model', 'Model', $report['models']],
                ['Most expensive tasks', 'Task', $report['tasks']],
            ] as [$title, $column, $rows])
                <x-lifna::card :level="2" padding="p-0" :title="$title">
                    <table class="w-full text-sm">
                        <thead class="border-y border-line bg-subtle text-left text-xs uppercase tracking-wide text-fg-muted">
                            <tr>
                                <th class="w-full px-5 py-2 font-medium">{{ $column }}</th>
                                <th class="whitespace-nowrap px-3 py-2 text-right font-medium">Replies</th>
                                <th class="whitespace-nowrap px-3 py-2 text-right font-medium">Tokens</th>
                                <th class="whitespace-nowrap px-5 py-2 text-right font-medium">Spend</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            @foreach ($rows as $row)
                                <tr>
                                    <td class="px-5 py-2 text-fg [overflow-wrap:anywhere]">
                                        @if ($column === 'Task' && $row['extra'])
                                            <a href="{{ route('projects.tasks.show', [$row['extra'], $row['id']]) }}" class="hover:text-fg hover:underline">{{ $row['label'] ?: 'Untitled task' }}</a>
                                        @else
                                            {{ $row['label'] ?: 'Unknown' }}
                                        @endif
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums text-fg-muted">{{ number_format($row['replies']) }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums text-fg-muted">{{ number_format($row['tokens']) }}</td>
                                    <td class="whitespace-nowrap px-5 py-2 text-right font-medium tabular-nums text-fg">{{ $money($row['cost']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </x-lifna::card>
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
                <label class="inline-flex items-start gap-2 text-sm text-fg-muted">
                    <input type="hidden" name="pause_at_budget" value="0">
                    <input type="checkbox" name="pause_at_budget" value="1" @checked(old('pause_at_budget', $organisation->pause_at_budget)) class="mt-0.5 h-4 w-4 flex-shrink-0 rounded-[4px] border-line-control bg-surface text-accent transition-colors focus:ring-2 focus:ring-accent/25 focus:ring-offset-0">
                    <span>Pause the agent when the budget is reached. New replies and builds wait until next month or until the budget is raised. Work already running finishes.</span>
                </label>
                <div><x-lifna::button>Save budget</x-lifna::button></div>
            </form>

            <p class="text-xs text-fg-muted">Figures are estimates from the token counts the AI provider returns and the prices in Pilot's configuration. The provider's console is the bill.</p>
        </div>
    </x-lifna::card>
</x-settings-page>
