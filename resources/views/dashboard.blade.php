<x-layouts.app title="Dashboard">
    <x-lifna::page-header title="Dashboard" :subtitle="$organisation?->name">
        @if ($canCreate)
            <x-slot:actions>
                <x-lifna::button variant="secondary" :href="route('projects.create')" icon="lucide:plus">New project</x-lifna::button>
            </x-slot:actions>
        @endif
    </x-lifna::page-header>

    @if (! $organisation)
        <x-lifna::card>
            <x-lifna::empty-state
                icon="lucide:users-round"
                title="You're not in a team"
                description="Ask a team owner or admin to invite you again, or start a team of your own.">
                <x-slot:action>
                    <x-lifna::button :href="route('teams.create')" icon="lucide:plus">New team</x-lifna::button>
                </x-slot:action>
            </x-lifna::empty-state>
        </x-lifna::card>
    @elseif (! $dashboard || $dashboard['projects']->isEmpty())
        <x-lifna::card>
            <x-lifna::empty-state
                icon="lucide:rocket"
                title="Create your first project"
                description="A project groups the repositories and tasks you'll hand to Pilot. You approve every plan and pull request.">
                @if ($canCreate)
                    <x-slot:action>
                        <x-lifna::button :href="route('projects.create')" icon="lucide:plus">New project</x-lifna::button>
                    </x-slot:action>
                @endif
            </x-lifna::empty-state>
        </x-lifna::card>
    @else
        @php
            $money = fn (float $amount) => \App\Services\Reports\AiCurrency::format($amount);
            $stats = $dashboard['stats'];
            $spend = $dashboard['spend'];
        @endphp

        <div class="space-y-6">
            @if ($dashboard['setup'] !== [])
                <x-lifna::card title="Finish setting up Pilot" subtitle="A few steps before the agent can plan and open pull requests." tone="accent">
                    <ul class="grid gap-2 sm:grid-cols-2">
                        @foreach ($dashboard['setup'] as $step)
                            <li>
                                <a href="{{ $step['url'] }}" class="flex items-center gap-3 rounded-lg border border-slate-200 px-3 py-2.5 text-sm hover:border-purple-200 hover:bg-purple-50">
                                    <iconify-icon icon="{{ $step['done'] ? 'lucide:circle-check' : 'lucide:circle' }}" @class(['text-lg', 'text-emerald-600' => $step['done'], 'text-slate-300' => ! $step['done']])></iconify-icon>
                                    <span @class(['flex-1', 'text-slate-500 line-through' => $step['done'], 'font-medium text-slate-800' => ! $step['done']])>{{ $step['label'] }}</span>
                                    @unless ($step['done'])
                                        <iconify-icon icon="lucide:chevron-right" class="text-slate-300"></iconify-icon>
                                    @endunless
                                </a>
                            </li>
                        @endforeach
                    </ul>
                </x-lifna::card>
            @endif

            <div @class(['grid gap-4 sm:grid-cols-2', 'lg:grid-cols-4' => $spend, 'lg:grid-cols-3' => ! $spend])>
                <x-lifna::card padding="p-5">
                    <p class="text-xs font-medium text-slate-500">Tasks in progress</p>
                    <p class="mt-1 text-2xl font-semibold text-slate-900" data-stat="active">{{ $stats['active'] }}</p>
                    @if ($stats['overnight'])
                        <p class="mt-1 flex items-center gap-1 text-xs text-indigo-700"><iconify-icon icon="lucide:moon"></iconify-icon> {{ $stats['overnight'] }} planning overnight</p>
                    @endif
                </x-lifna::card>
                <x-lifna::card padding="p-5">
                    <p class="text-xs font-medium text-slate-500">Pull requests open</p>
                    <p class="mt-1 text-2xl font-semibold text-slate-900" data-stat="pull-requests">{{ $stats['pull_requests'] }}</p>
                </x-lifna::card>
                <x-lifna::card padding="p-5">
                    <p class="text-xs font-medium text-slate-500">Merged this month</p>
                    <p class="mt-1 text-2xl font-semibold text-slate-900" data-stat="merged">{{ $stats['merged'] }}</p>
                </x-lifna::card>
                @if ($spend)
                    <a href="{{ route('reports.spend') }}" class="block rounded-xl border border-slate-200 bg-white p-5 shadow-sm shadow-slate-200/50 hover:border-purple-200">
                        <p class="text-xs font-medium text-slate-500">AI spend this month</p>
                        <p class="mt-1 text-2xl font-semibold text-slate-900" data-stat="spend">{{ $money($spend['month']) }}</p>
                        @if ($spend['budget'])
                            <p class="mt-1 text-xs text-slate-500">of {{ $money($spend['budget']) }} budget</p>
                        @endif
                    </a>
                @endif
            </div>

            <div class="grid gap-6 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
                <div class="space-y-6">
                    <x-lifna::card title="Needs you" subtitle="Questions from the agent, plans and comments to approve, failed steps and pull requests ready to merge." padding="p-0" data-needs-you>
                        @forelse ($dashboard['waiting'] as $item)
                            <a href="{{ route('projects.tasks.show', [$item['task']->project_id, $item['task']]) }}" class="flex items-center gap-3 border-t border-slate-100 px-5 py-3 first:border-t-0 hover:bg-slate-50">
                                <span class="flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-full bg-amber-50 text-amber-600">
                                    <iconify-icon icon="{{ $item['state']['icon'] }}" class="text-base"></iconify-icon>
                                </span>
                                <div class="min-w-0 flex-1">
                                    <p class="truncate text-sm font-medium text-slate-800">{{ $item['task']->title }}</p>
                                    <p class="text-xs text-slate-500"><span class="font-medium text-amber-700">{{ $item['state']['label'] }}</span> · {{ $item['task']->project->name }} · {{ $item['task']->updated_at->diffForHumans() }}</p>
                                </div>
                                <iconify-icon icon="lucide:chevron-right" class="text-slate-300"></iconify-icon>
                            </a>
                        @empty
                            <div class="flex items-center gap-3 px-5 pb-5 text-sm text-slate-500">
                                <iconify-icon icon="lucide:circle-check" class="text-lg text-emerald-600"></iconify-icon> Nothing needs you right now.
                            </div>
                        @endforelse
                    </x-lifna::card>

                    <x-lifna::card title="In progress" padding="p-0" data-in-progress>
                        @php($groups = ['needs_you' => ['Waiting on a teammate', 'text-amber-600'], 'working' => ['Pilot is working', 'text-purple-500'], 'in_review' => ['In review on GitHub', 'text-emerald-600']])
                        @foreach ($groups as $group => [$heading, $tone])
                            @continue(! $dashboard['active']->has($group))
                            <p class="border-t border-slate-100 bg-slate-50/60 px-5 py-1.5 text-[0.6875rem] font-semibold uppercase tracking-wide text-slate-500 first:border-t-0">{{ $heading }}</p>
                            @foreach ($dashboard['active'][$group] as $item)
                                @php($task = $item['task'])
                                <a href="{{ route('projects.tasks.show', [$task->project_id, $task]) }}" class="flex items-center gap-3 border-t border-slate-100 px-5 py-3 hover:bg-slate-50">
                                    <iconify-icon icon="{{ $item['state']['icon'] }}" @class(['text-base', $tone, 'animate-spin' => $item['state']['icon'] === 'lucide:loader-circle'])></iconify-icon>
                                    <div class="min-w-0 flex-1">
                                        <p class="truncate text-sm font-medium text-slate-800">{{ $task->title }}</p>
                                        <p class="text-xs text-slate-500">{{ $item['state']['label'] }} · {{ $task->project->name }}@if ($task->shared_with_count) · <span class="inline-flex items-center gap-0.5" data-shared-task><iconify-icon icon="lucide:users"></iconify-icon> shared with {{ trans_choice('{1} 1 other|[2,*] :count others', $task->shared_with_count) }}</span>@endif · updated {{ $task->updated_at->diffForHumans() }}</p>
                                    </div>
                                </a>
                            @endforeach
                        @endforeach
                        @if ($dashboard['active']->isEmpty())
                            <p class="px-5 pb-5 text-sm text-slate-500">{{ $dashboard['waiting']->isEmpty() ? 'No tasks in progress. Start one from a project.' : 'Everything else is waiting on you.' }}</p>
                        @endif
                    </x-lifna::card>
                </div>

                <div class="space-y-6">
                    @if ($spend)
                        @php($maxDay = max(array_column($spend['daily'], 'cost') ?: [0]) ?: 1)
                        <x-lifna::card title="AI spend" :subtitle="now()->format('F').' so far'">
                            <div class="flex h-20 items-end gap-0.5 border-b border-slate-200" role="img" aria-label="Daily AI spend this month. Usage and spend has the full figures.">
                                @foreach ($spend['daily'] as $day)
                                    @php($height = $day['cost'] > 0 ? max(4, $day['cost'] / $maxDay * 100) : 0)
                                    <div class="group relative flex h-full flex-1 items-end">
                                        <div class="w-full rounded-t-sm bg-purple-700 group-hover:bg-purple-800" style="height: {{ $height }}%"></div>
                                        <div class="pointer-events-none absolute bottom-full left-1/2 z-10 mb-1 hidden -translate-x-1/2 whitespace-nowrap rounded-md bg-slate-900 px-2 py-1 text-xs text-white shadow group-hover:block">
                                            {{ \Illuminate\Support\Carbon::parse($day['date'])->format('D j M') }} · {{ $money($day['cost']) }}
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                            @if ($spend['budget'])
                                <x-lifna::usage-meter class="mt-4" label="Monthly budget" :used="$spend['month']" :quota="$spend['budget']" :unit="\App\Services\Reports\AiCurrency::code()" :decimals="2" />
                            @endif
                            <a href="{{ route('reports.spend') }}" class="mt-3 inline-flex items-center gap-1 text-xs font-medium text-purple-700 hover:text-purple-800">Usage and spend <iconify-icon icon="lucide:arrow-right"></iconify-icon></a>
                        </x-lifna::card>
                    @endif

                    <x-lifna::card title="Recently merged" padding="p-0">
                        @forelse ($dashboard['merged'] as $task)
                            <a href="{{ route('projects.tasks.show', [$task->project_id, $task]) }}" class="flex items-center gap-3 border-t border-slate-100 px-5 py-3 first:border-t-0 hover:bg-slate-50">
                                <iconify-icon icon="lucide:git-merge" class="text-emerald-600"></iconify-icon>
                                <div class="min-w-0 flex-1">
                                    <p class="truncate text-sm font-medium text-slate-800">{{ $task->title }}</p>
                                    <p class="text-xs text-slate-500">#{{ $task->pull_request_number }} · {{ $task->merged_at?->diffForHumans() }}</p>
                                </div>
                            </a>
                        @empty
                            <p class="px-5 pb-5 text-sm text-slate-500">Nothing merged in the last two weeks.</p>
                        @endforelse
                    </x-lifna::card>

                    <x-lifna::card title="Projects" padding="p-0">
                        @foreach ($dashboard['projects'] as $project)
                            <a href="{{ route('projects.show', $project) }}" class="flex items-center gap-3 border-t border-slate-100 px-5 py-3 first:border-t-0 hover:bg-slate-50">
                                <iconify-icon icon="lucide:folder-git-2" class="text-slate-400"></iconify-icon>
                                <span class="flex-1 truncate text-sm font-medium text-slate-800">{{ $project->name }}</span>
                                <iconify-icon icon="lucide:chevron-right" class="text-slate-300"></iconify-icon>
                            </a>
                        @endforeach
                    </x-lifna::card>
                </div>
            </div>
        </div>
    @endif
</x-layouts.app>
