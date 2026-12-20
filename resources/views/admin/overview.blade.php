<x-layouts.app title="Super admin">
    <x-lifna::page-header title="Super admin" subtitle="Everything on this Pilot installation" icon="lucide:shield-check" />
    @include('admin.partials.tabs', ['current' => 'overview'])

    @php($money = fn (float $v) => \App\Services\Reports\AiCurrency::format($v))

    <div class="mb-6 grid grid-cols-2 overflow-hidden rounded-card border border-line bg-surface shadow-surface lg:grid-cols-4 [&>*]:border-line max-lg:[&>*:nth-child(even)]:border-l max-lg:[&>*:nth-child(n+3)]:border-t lg:[&>*+*]:border-l">
        @foreach ([
            ['Teams', number_format($summary['teams']), number_format($summary['workspaces']).' personal workspaces, '.number_format($summary['active_teams']).' of '.number_format($summary['teams'] + $summary['workspaces']).' active this month', 'lucide:building-2'],
            ['People', number_format($summary['users']), number_format($summary['new_users']).' joined in the last 30 days', 'lucide:users'],
            ['Tasks', number_format($summary['tasks']), number_format($summary['tasks_this_month']).' this month, '.number_format($summary['merged_this_month']).' merged'.($summary['merge_rate'] === null ? '' : ', '.$summary['merge_rate'].'% of pull requests merged'), 'lucide:list-checks'],
            ['AI spend this month', $money($summary['spend_month']), $money($summary['spend_last_month']).' last month', 'lucide:wallet'],
        ] as [$label, $value, $detail, $icon])
            <div class="px-4 py-3.5">
                <div class="flex items-center gap-1.5 text-xs text-fg-muted"><iconify-icon icon="{{ $icon }}" class="text-fg-subtle"></iconify-icon> {{ $label }}</div>
                <div class="mt-1 font-mono text-lg font-medium tabular-nums tracking-tight text-fg" data-stat="{{ \Illuminate\Support\Str::slug($label) }}">{{ $value }}</div>
                <p class="mt-0.5 text-2xs text-fg-subtle">{{ $detail }}</p>
            </div>
        @endforeach
    </div>

    @include('admin.partials.income', ['income' => $summary['income']])

    @php($activity = $summary['activity'])
    <x-lifna::chart-panel class="mb-6" title="Last 30 days" icon="lucide:activity" :columns="3">
        @foreach ([['Tasks started', 'tasks', 'ink'], ['People joined', 'users', 'ink'], ['Support requests', 'support', 'ink']] as [$label, $key, $tone])
            <x-lifna::chart :level="2" type="bar" :title="$label" :value="number_format(array_sum($activity[$key]))" :labels="$activity['labels']"
                :series="[['label' => $label, 'values' => $activity[$key], 'tone' => $tone]]" :format="fn ($v) => number_format($v)"
                :description="$label.' per day over the last 30 days'" data-activity="{{ $key }}" />
        @endforeach
    </x-lifna::chart-panel>

    <div class="grid gap-6 lg:grid-cols-2">
        <x-lifna::card :level="2" padding="p-0" title="Highest AI spend this month" subtitle="Estimated from token counts and the prices in Pilot's configuration.">
            @if ($summary['top_spenders']->isEmpty())
                <div class="px-5 pb-5">
                    <x-lifna::empty-state icon="lucide:chart-column" title="No AI usage this month" description="Teams appear here once the agent replies to their tasks." />
                </div>
            @else
                <ul class="divide-y divide-line border-t border-line">
                    @foreach ($summary['top_spenders'] as $row)
                        <li class="flex items-center justify-between gap-3 px-5 py-2.5 text-sm">
                            <a href="{{ route('admin.teams.show', $row['organisation']) }}" class="truncate text-fg hover:text-fg hover:underline">{{ $row['organisation']->name }}</a>
                            <span class="font-medium tabular-nums text-fg">{{ $money($row['cost']) }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-lifna::card>

        @include('admin.partials.support', ['support' => $summary['support']])
    </div>
</x-layouts.app>
