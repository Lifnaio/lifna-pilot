<x-layouts.app title="Usage and spend">
    <x-lifna::page-header title="Usage and spend" :subtitle="'AI usage for '.$organisation->name" icon="lucide:chart-column" />

    @php
        $total = $report['total'];
        $money = fn (float $v) => \App\Services\Reports\AiCurrency::format($v, $v > 0 && $v < 1 ? 4 : 2);
        $maxDay = max(array_column($report['daily'], 'cost') ?: [0]) ?: 1;
        $budget = $organisation->monthly_ai_budget !== null ? (float) $organisation->monthly_ai_budget : null;
    @endphp

    <form method="GET" action="{{ route('reports.spend') }}" class="mb-6 flex flex-wrap items-end gap-3">
        <div>
            <x-lifna::label for="period">Period</x-lifna::label>
            <select id="period" name="period" onchange="this.form.submit()" class="block rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                @foreach ($periods as $key => $label)
                    <option value="{{ $key }}" @selected($period === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <x-lifna::label for="project">Project</x-lifna::label>
            <select id="project" name="project" onchange="this.form.submit()" class="block rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                <option value="">All projects</option>
                @foreach ($projects as $project)
                    <option value="{{ $project->id }}" @selected($projectId === $project->id)>{{ $project->name }}</option>
                @endforeach
            </select>
        </div>
        <noscript><x-lifna::button size="sm" variant="secondary">Apply</x-lifna::button></noscript>
    </form>

    <div class="mb-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        @foreach ([
            ['Estimated spend', $money($total['cost']), 'lucide:wallet'],
            ['Tokens', number_format($total['tokens']), 'lucide:hash'],
            ['Served from cache', number_format($total['cache_rate'] * 100, 0).'%', 'lucide:zap'],
            ['Agent replies', number_format($total['replies']), 'lucide:message-square'],
        ] as [$label, $value, $icon])
            <x-lifna::card padding="p-0">
                <div class="p-5">
                    <div class="flex items-center gap-2 text-sm text-slate-500"><iconify-icon icon="{{ $icon }}"></iconify-icon> {{ $label }}</div>
                    <div class="mt-1 text-2xl font-semibold tabular-nums text-slate-900" data-stat="{{ \Illuminate\Support\Str::slug($label) }}">{{ $value }}</div>
                </div>
            </x-lifna::card>
        @endforeach
    </div>
    @if ($report['notes'] > 0)
        <p class="-mt-3 mb-6 text-xs text-slate-500">Includes {{ $money($report['notes']) }} for keeping repository notes, which isn't shown per day or per task.</p>
    @endif

    <x-lifna::card padding="p-0" class="mb-6" title="Spend per day" :subtitle="'Estimated cost of agent replies, in '.\App\Services\Reports\AiCurrency::name().'.'">
        <div class="px-5 pb-5">
            @if ($total['replies'] === 0)
                <x-lifna::empty-state icon="lucide:chart-column" title="No AI usage in this period" description="Spend appears here once the agent writes plans or replies to tasks." />
            @else
                <div class="relative flex h-48 items-end gap-0.5 border-b border-slate-200" role="img" aria-label="Daily spend chart. The tables below list the same figures.">
                    @foreach ($report['daily'] as $day)
                        @php $height = $day['cost'] > 0 ? max(2, $day['cost'] / $maxDay * 100) : 0; @endphp
                        <div class="group relative flex h-full flex-1 items-end">
                            <div class="w-full rounded-t bg-purple-700 group-hover:bg-purple-800" style="height: {{ $height }}%"></div>
                            <div class="pointer-events-none absolute bottom-full left-1/2 z-10 mb-1 hidden -translate-x-1/2 whitespace-nowrap rounded-md bg-slate-900 px-2 py-1 text-xs text-white shadow group-hover:block">
                                {{ \Illuminate\Support\Carbon::parse($day['date'])->format('D j M') }} · {{ $money($day['cost']) }}
                            </div>
                        </div>
                    @endforeach
                </div>
                <div class="mt-1 flex justify-between text-xs text-slate-500">
                    <span>{{ \Illuminate\Support\Carbon::parse($report['daily'][0]['date'])->format('j M') }}</span>
                    <span>Highest day {{ $money($maxDay) }}</span>
                    <span>{{ \Illuminate\Support\Carbon::parse(end($report['daily'])['date'])->format('j M') }}</span>
                </div>
            @endif
        </div>
    </x-lifna::card>

    @if ($total['replies'] > 0)
        <div class="mb-6 grid gap-6 lg:grid-cols-2">
            @foreach ([
                ['By project', 'Project', $report['projects']],
                ['By team member', 'Started by', $report['members']],
                ['By model', 'Model', $report['models']],
                ['Most expensive tasks', 'Task', $report['tasks']],
            ] as [$title, $column, $rows])
                <x-lifna::card padding="p-0" :title="$title">
                    <table class="w-full text-sm">
                        <thead class="border-y border-slate-100 bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                            <tr>
                                <th class="w-full px-5 py-2 font-medium">{{ $column }}</th>
                                <th class="whitespace-nowrap px-3 py-2 text-right font-medium">Replies</th>
                                <th class="whitespace-nowrap px-3 py-2 text-right font-medium">Tokens</th>
                                <th class="whitespace-nowrap px-5 py-2 text-right font-medium">Spend</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @foreach ($rows as $row)
                                <tr>
                                    <td class="max-w-0 truncate px-5 py-2 text-slate-900" title="{{ $row['label'] }}">
                                        @if ($column === 'Task' && $row['extra'])
                                            <a href="{{ route('projects.tasks.show', [$row['extra'], $row['id']]) }}" class="hover:text-purple-700 hover:underline">{{ $row['label'] ?: 'Untitled task' }}</a>
                                        @else
                                            {{ $row['label'] ?: 'Unknown' }}
                                        @endif
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums text-slate-600">{{ number_format($row['replies']) }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums text-slate-600">{{ number_format($row['tokens']) }}</td>
                                    <td class="whitespace-nowrap px-5 py-2 text-right font-medium tabular-nums text-slate-900">{{ $money($row['cost']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </x-lifna::card>
            @endforeach
        </div>
    @endif

    <x-lifna::card padding="p-0" class="max-w-3xl" title="Monthly budget" subtitle="Set a limit for this team's AI spend each calendar month.">
        <div class="space-y-5 px-5 pb-5">
            @if ($budget)
                <x-lifna::usage-meter label="This month so far" :used="$monthToDate" :quota="$budget" :unit="\App\Services\Reports\AiCurrency::code()" :decimals="2" />
                @if ($monthToDate >= $budget)
                    <x-lifna::alert tone="{{ $organisation->pause_at_budget ? 'danger' : 'warning' }}">
                        {{ $organisation->pause_at_budget ? 'The budget is used up, so the agent is paused until next month or until the budget is raised.' : 'This month\'s spend is over the budget. The agent keeps working because pausing is off.' }}
                    </x-lifna::alert>
                @endif
            @else
                <p class="text-sm text-slate-600">Spend this month so far is <span class="font-medium text-slate-900">{{ $money($monthToDate) }}</span>. No budget is set.</p>
            @endif

            <form method="POST" action="{{ route('reports.spend.budget') }}" class="space-y-4">
                @csrf
                @method('PUT')
                <div class="max-w-xs">
                    <x-lifna::label for="monthly_ai_budget">Budget per month ({{ \App\Services\Reports\AiCurrency::code() }})</x-lifna::label>
                    <x-lifna::input id="monthly_ai_budget" name="monthly_ai_budget" type="number" min="1" step="0.01" :value="old('monthly_ai_budget', $organisation->monthly_ai_budget)" placeholder="No limit" :invalid="$errors->has('monthly_ai_budget')" />
                    <x-lifna::field-error :messages="$errors->get('monthly_ai_budget')" />
                </div>
                <label class="inline-flex items-start gap-2 text-sm text-slate-700">
                    <input type="hidden" name="pause_at_budget" value="0">
                    <input type="checkbox" name="pause_at_budget" value="1" @checked(old('pause_at_budget', $organisation->pause_at_budget)) class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                    <span>Pause the agent when the budget is reached. New replies and builds wait until next month or until the budget is raised. Work already running finishes.</span>
                </label>
                <div><x-lifna::button>Save budget</x-lifna::button></div>
            </form>

            <p class="text-xs text-slate-500">Figures are estimates from the token counts the AI provider returns and the prices in Pilot's configuration. The provider's console is the bill.</p>
        </div>
    </x-lifna::card>
</x-layouts.app>
