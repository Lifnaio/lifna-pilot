<x-layouts.app title="Overview">
    @php $canStart = $organisation && $dashboard && $dashboard['pickUp']; @endphp
    <x-lifna::page-header title="Overview" :subtitle="$organisation ? $organisation->name.' · what needs your attention, what Pilot is doing, and what to pick up next' : null">
        @if ($canStart && ! ($dashboard['setup'] !== [] && $dashboard['firstRun']))
            <x-slot:actions>
                <x-lifna::button :href="route('tasks.create')" icon="lucide:plus" size="sm">New task</x-lifna::button>
            </x-slot:actions>
        @endif
    </x-lifna::page-header>

    @if (! $organisation)
        <x-lifna::card>
            <x-lifna::empty-state icon="lucide:users-round" title="You're not in a team"
                description="Ask a team owner or admin to invite you again, or start a team of your own.">
                <x-slot:action>
                    <x-lifna::button :href="route('teams.create')" icon="lucide:plus">New team</x-lifna::button>
                </x-slot:action>
            </x-lifna::empty-state>
        </x-lifna::card>
    @elseif ($dashboard['setup'] !== [] && $dashboard['firstRun'])
        {{-- First run: only the setup list, one step at a time, each opening the page that already does it. --}}
        @php $current = collect($dashboard['setup'])->search(fn ($step) => ! $step['done']); @endphp
        <div class="max-w-2xl space-y-6" data-first-run>
            <section aria-labelledby="setup-h" class="overflow-hidden rounded-card border border-line bg-surface shadow-surface">
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-line px-5 py-4">
                    <div>
                        <h2 id="setup-h" class="text-sm font-semibold text-fg">Finish setting up Pilot</h2>
                        <p class="mt-0.5 text-sm text-fg-muted">A few steps before Pilot can plan your first task.</p>
                    </div>
                    <span class="font-mono text-xs tabular-nums text-fg-muted">{{ collect($dashboard['setup'])->where('done', true)->count() }} of {{ count($dashboard['setup']) }}</span>
                </div>
                <ol class="divide-y divide-line">
                    @foreach ($dashboard['setup'] as $i => $step)
                        @php $state = $step['done'] ? 'done' : ($i === $current ? 'current' : 'todo'); @endphp
                        <li @class(['flex items-start gap-3 px-5 py-4', 'bg-subtle' => $state === 'current']) data-setup-step="{{ $state }}">
                            @if ($state === 'done')
                                <span class="mt-0.5 flex h-5 w-5 flex-shrink-0 items-center justify-center rounded-full bg-success text-fg-inverse"><iconify-icon icon="lucide:check" class="text-xs" aria-hidden="true"></iconify-icon></span>
                            @else
                                <span @class(['mt-0.5 flex h-5 w-5 flex-shrink-0 items-center justify-center rounded-full border font-mono text-[0.6875rem]', 'border-fg text-fg' => $state === 'current', 'border-line-strong text-fg-muted' => $state !== 'current'])>{{ $i + 1 }}</span>
                            @endif
                            <div class="min-w-0 flex-1">
                                <h3 @class(['text-sm font-medium', 'text-fg-muted' => $state === 'done', 'text-fg' => $state !== 'done'])>{{ $step['label'] }}@if ($state === 'done')<span class="sr-only">, done</span>@endif</h3>
                                <p class="mt-0.5 text-sm text-fg-muted">{{ $step['description'] }}</p>
                            </div>
                            @unless ($step['done'])
                                <x-lifna::button :href="$step['url']" size="sm" :variant="$state === 'current' ? 'primary' : 'secondary'">{{ $step['action'] }}</x-lifna::button>
                            @endunless
                        </li>
                    @endforeach
                </ol>
            </section>
            <x-lifna::empty-state icon="lucide:list-checks" title="No tasks yet"
                description="Once these are done, start a task from a Jira ticket, a GitHub issue or your own words. Pilot plans first and waits for your approval before it writes anything." />
        </div>
    @else
        @php
            $money = fn (float $amount) => \App\Services\Reports\AiCurrency::format($amount);
            $actions = ['plan' => 'Review plan', 'questions' => 'Answer', 'comment' => 'Review comment', 'testing' => 'Record result', 'test_ready' => 'Test', 'failed' => 'Open', 'merge' => 'Open'];
            $row = 'flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3';
            $list = 'divide-y divide-line overflow-hidden rounded-card border border-line bg-surface shadow-surface';
        @endphp

        <div class="min-w-0 space-y-8">
            @if ($dashboard['setup'] !== [])
                <section aria-labelledby="setup-h" class="rounded-card border border-line bg-surface px-4 py-3 shadow-surface" data-setup>
                    <h2 id="setup-h" class="text-sm font-semibold text-fg">Finish setting up Pilot</h2>
                    <ul class="mt-1 flex flex-wrap gap-x-5 gap-y-1 text-sm">
                        @foreach (collect($dashboard['setup'])->reject->done as $step)
                            <li><a href="{{ $step['url'] }}" class="font-medium text-accent-fg hover:text-fg">{{ $step['label'] }}</a>@if ($step['optional'])<span class="text-fg-muted"> (optional)</span>@endif</li>
                        @endforeach
                    </ul>
                </section>
            @endif
            <section aria-labelledby="ov-needs" data-needs-you>
                <div class="mb-2 flex items-baseline justify-between gap-3">
                    <h2 id="ov-needs" class="text-sm font-semibold text-fg">Needs your attention <span class="sr-only">(yours)</span><span class="ml-1 font-mono text-xs font-normal text-fg-muted" data-needs-you-total>{{ $dashboard['waitingCount'] }}</span></h2>
                    {{-- The same list as All tasks' "Awaiting my feedback" tab and the bell, so the three numbers always agree. --}}
                    <a href="{{ route('tasks.index', ['scope' => 'feedback']) }}" class="whitespace-nowrap text-sm font-medium text-accent-fg hover:text-fg" data-needs-you-all>{{ $dashboard['waitingCount'] > $dashboard['waiting']->count() ? 'See all '.$dashboard['waitingCount'] : 'Open as a list' }}</a>
                </div>
                @if ($dashboard['waiting']->isEmpty())
                    <p class="flex items-center gap-2 rounded-card border border-line bg-surface px-4 py-3 text-sm text-fg-muted shadow-surface">
                        <iconify-icon icon="lucide:circle-check" class="text-base text-success-fg" aria-hidden="true"></iconify-icon> Nothing needs you right now.
                    </p>
                @else
                    <ul class="{{ $list }}">
                        @foreach ($dashboard['waiting'] as $item)
                            @php $task = $item['task']; @endphp
                            @php $failed = $item['state']['reason'] === 'failed'; @endphp
                            <li class="{{ $row }}">
                                <x-lifna::status-dot :tone="$failed ? 'danger' : 'warning'" :label="$failed ? 'Failed' : 'Needs you'" />
                                <div class="min-w-0 flex-[1_1_16rem]">
                                    <a href="{{ route('projects.tasks.show', [$task->project_id, $task]) }}" class="text-sm font-medium text-fg hover:underline">{{ $task->title }}</a>
                                    <p class="mt-0.5 text-xs text-fg-muted"><span @class(['text-danger-fg' => $failed, 'text-fg' => ! $failed])>{{ $item['state']['label'] }}</span>@if ($task->ticketRef()) · <span @class(['font-mono' => $task->source !== \App\Models\Task::SOURCE_SECURITY])>{{ $task->ticketRef() }}</span>@endif · {{ $task->repository?->shortName() }}@unless ($item['yours']) · started by {{ $task->creator?->name ?? 'someone else' }}@endunless @if ($task->shared_with_count) · shared with {{ trans_choice('{1} 1 other|[2,*] :count others', $task->shared_with_count) }}@endif · {{ $task->updated_at->diffForHumans(short: true) }}</p>
                                </div>
                                <x-lifna::button :href="route('projects.tasks.show', [$task->project_id, $task])" size="sm" variant="secondary">{{ $actions[$item['state']['reason']] ?? 'Open' }}</x-lifna::button>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            <section aria-labelledby="ov-working" data-working>
                <div class="mb-2 flex items-baseline justify-between gap-3">
                    <h2 id="ov-working" class="text-sm font-semibold text-fg">Pilot is working <span class="ml-1 font-mono text-xs font-normal text-fg-muted" data-working-total>{{ $dashboard['workingCount'] }}</span> <span class="ml-1 text-xs font-normal text-fg-muted">across the team</span></h2>
                    @if ($dashboard['workingCount'] > $dashboard['working']->count())
                        <a href="{{ route('tasks.index', ['scope' => 'all', 'state' => \App\Services\Tasks\TaskAttention::WORKING]) }}" class="whitespace-nowrap text-sm font-medium text-accent-fg hover:text-fg">See all {{ $dashboard['workingCount'] }}</a>
                    @endif
                </div>
                @if ($dashboard['working']->isEmpty())
                    <p class="rounded-card border border-line bg-surface px-4 py-3 text-sm text-fg-muted shadow-surface">Pilot isn't working on anything right now.</p>
                @else
                    <ul class="{{ $list }}">
                        @foreach ($dashboard['working'] as $item)
                            @php $task = $item['task']; @endphp
                            <li class="flex items-center gap-4 px-4 py-3">
                                <x-lifna::status-dot tone="running" label="Working" />
                                <div class="min-w-0 flex-1">
                                    <a href="{{ route('projects.tasks.show', [$task->project_id, $task]) }}" class="text-sm font-medium text-fg hover:underline">{{ $task->title }}</a>
                                    <p class="mt-0.5 text-xs text-fg-muted">{{ $item['state']['label'] }}@if ($task->ticketRef()) · <span @class(['font-mono' => $task->source !== \App\Models\Task::SOURCE_SECURITY])>{{ $task->ticketRef() }}</span>@endif · {{ $task->repository?->shortName() }}@if ($task->shared_with_count) · shared with {{ trans_choice('{1} 1 other|[2,*] :count others', $task->shared_with_count) }}@endif</p>
                                </div>
                                <span class="font-mono text-xs tabular-nums text-fg-muted">{{ $task->updated_at->diffForHumans(short: true, syntax: \Carbon\CarbonInterface::DIFF_ABSOLUTE) }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            <section aria-labelledby="ov-others" data-with-others>
                <div class="mb-2 flex items-baseline justify-between gap-3">
                    <h2 id="ov-others" class="text-sm font-semibold text-fg">Waiting on someone else <span class="ml-1 font-mono text-xs font-normal text-fg-muted" data-with-others-total>{{ $dashboard['withOthersCount'] }}</span> <span class="ml-1 text-xs font-normal text-fg-muted">across the team</span></h2>
                    @if ($dashboard['withOthersCount'] > $dashboard['withOthers']->count())
                        <a href="{{ route('tasks.index', ['scope' => 'all']) }}" class="whitespace-nowrap text-sm font-medium text-accent-fg hover:text-fg">See all {{ $dashboard['withOthersCount'] }}</a>
                    @endif
                </div>
                @if ($dashboard['withOthers']->isEmpty())
                    <p class="rounded-card border border-line bg-surface px-4 py-3 text-sm text-fg-muted shadow-surface">Nothing is waiting on a teammate or a review.</p>
                @else
                    <ul class="{{ $list }}">
                        @foreach ($dashboard['withOthers'] as $item)
                            @php $task = $item['task']; @endphp
                            <li class="flex items-center gap-4 px-4 py-3">
                                <x-lifna::status-dot tone="info" label="With someone else" />
                                <div class="min-w-0 flex-1">
                                    <a href="{{ route('projects.tasks.show', [$task->project_id, $task]) }}" class="text-sm font-medium text-fg hover:underline">{{ $task->title }}</a>
                                    <p class="mt-0.5 text-xs text-fg-muted">{{ $item['state']['label'] }}@if ($task->ticketRef()) · <span @class(['font-mono' => $task->source !== \App\Models\Task::SOURCE_SECURITY])>{{ $task->ticketRef() }}</span>@endif · {{ $task->repository?->shortName() }}@if ($task->shared_with_count) · shared with {{ trans_choice('{1} 1 other|[2,*] :count others', $task->shared_with_count) }}@endif</p>
                                </div>
                                <span class="font-mono text-xs tabular-nums text-fg-muted">{{ $task->updated_at->diffForHumans(short: true, syntax: \Carbon\CarbonInterface::DIFF_ABSOLUTE) }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            @if ($dashboard['pickUp'])
                <section aria-labelledby="ov-next" data-pick-up-next>
                    <div class="mb-2 flex items-baseline justify-between gap-3">
                        <h2 id="ov-next" class="text-sm font-semibold text-fg">Tickets to pick up</h2>
                    </div>
                    <div class="overflow-hidden rounded-card border border-line bg-surface shadow-surface" data-lazy-fragment="{{ route('dashboard.tickets') }}" data-lazy-error="Your tickets could not be loaded. Try a repository's Tickets tab.">
                        <p class="flex items-center gap-2 px-4 py-3 text-sm text-fg-muted" data-lazy-loading>
                            <iconify-icon icon="lucide:loader-circle" class="animate-spin" aria-hidden="true"></iconify-icon> Looking for your tickets…
                        </p>
                    </div>
                </section>
            @endif

            <section aria-labelledby="ov-recent" data-recent>
                <div class="mb-2 flex items-baseline justify-between gap-3">
                    <h2 id="ov-recent" class="text-sm font-semibold text-fg">Recent activity and usage</h2>
                    @if ($dashboard['spend'])
                        <a href="{{ route('reports.spend') }}" class="text-sm font-medium text-accent-fg hover:text-fg">Usage and spend</a>
                    @endif
                </div>
                <div class="grid gap-4 lg:grid-cols-[minmax(0,1fr)_20rem]">
                    <ul class="{{ $list }} self-start" data-recently-merged>
                        @forelse ($dashboard['recent'] as $event)
                            <li class="flex items-start gap-3 px-4 py-2.5">
                                <iconify-icon icon="{{ $event['icon'] }}" class="mt-0.5 text-base text-fg-muted" aria-hidden="true"></iconify-icon>
                                <p class="min-w-0 flex-1 text-sm text-fg">{{ $event['text'] }} <a href="{{ $event['url'] }}" class="font-medium hover:underline">{{ $event['title'] }}</a> <span class="text-xs text-fg-muted">· {{ $event['repository'] }}</span></p>
                                <span class="font-mono text-xs tabular-nums text-fg-muted">{{ $event['at']->diffForHumans(short: true, syntax: \Carbon\CarbonInterface::DIFF_ABSOLUTE) }}</span>
                            </li>
                        @empty
                            <li class="px-4 py-3 text-sm text-fg-muted">Merges and new pull requests from the last two weeks appear here.</li>
                        @endforelse
                    </ul>
                    @include('dashboard.cards.stats', ['stats' => $dashboard['stats'], 'spend' => $dashboard['spend']])
                </div>
            </section>
        </div>

        @include('projects.partials.ticket-preview-dialog')
    @endif
</x-layouts.app>
