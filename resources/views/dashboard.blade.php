<x-layouts.app title="Overview">
    @php
        $canStart = $organisation && $dashboard && $dashboard['pickUp'];
        // Before the team's first task the overview greets instead: the setup list for people who can do it, a short
        // note on whether Pilot is ready for everyone else (an invited member or a non-admin).
        $welcome = $organisation && $dashboard['firstRun'];
        // Past the first task but with nothing open, three empty lists say nothing: one panel offers the next task instead.
        $quiet = $organisation && ! $welcome && $dashboard['waitingCount'] + $dashboard['workingCount'] + $dashboard['withOthersCount'] === 0;
    @endphp
    <x-lifna::page-header :title="$welcome ? 'Welcome to Pilot, '.\Illuminate\Support\Str::before(auth()->user()->name, ' ') : 'Overview'" :subtitle="$organisation ? ($welcome ? ($organisation->personal ? 'Your personal workspace' : $organisation->name) : ($quiet && $organisation->personal ? 'Your personal workspace' : $organisation->name)) : null">
        @if ($canStart && ! $welcome && ! $quiet)
            <x-slot:actions>
                {{-- From 1024px up the sidebar's own New task is always in view, so a second one would only compete with it. --}}
                <x-lifna::button :href="route('tasks.new')" icon="lucide:plus" size="sm" class="lg:hidden">New task</x-lifna::button>
            </x-slot:actions>
        @endif
    </x-lifna::page-header>

    @if (! $organisation && auth()->user()->isSuperAdmin())
        {{-- Someone who looks after the installation doesn't need a team, so their work leads and a team is optional. --}}
        <x-lifna::card data-platform-admin-start>
            <x-lifna::empty-state icon="lucide:shield-check" title="You look after this Pilot installation"
                description="Super admin has every team and person here, with AI usage, billing and support in one place. Pilot asks for your password again before it opens. You don't need a team for this work.">
                <x-slot:action>
                    <x-lifna::button :href="route('admin.overview')" icon="lucide:shield-check">Open Super admin</x-lifna::button>
                    <x-lifna::button :href="route('teams.create')" icon="lucide:plus" variant="secondary">New team</x-lifna::button>
                </x-slot:action>
            </x-lifna::empty-state>
        </x-lifna::card>
    @elseif (! $organisation)
        <x-lifna::card>
            <x-lifna::empty-state icon="lucide:users-round" title="You're not in a team"
                description="Ask a team owner or admin to invite you again, or start a team of your own.">
                <x-slot:action>
                    <x-lifna::button :href="route('teams.create')" icon="lucide:plus">New team</x-lifna::button>
                </x-slot:action>
            </x-lifna::empty-state>
        </x-lifna::card>
    @elseif ($welcome && $dashboard['setup'] !== [])
        {{-- First run: only the setup list, one step at a time, each opening the page that already does it. --}}
        @php
            $required = collect($dashboard['setup'])->reject->optional->values();
            $optional = collect($dashboard['setup'])->filter->optional->values();
            $current = $required->search(fn ($step) => ! $step['done']);
        @endphp
        <div class="max-w-2xl space-y-6" data-first-run>
            <section aria-labelledby="setup-h" class="overflow-hidden rounded-card border border-line bg-surface shadow-surface">
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-line px-5 py-4">
                    <div class="min-w-0 flex-[1_1_16rem]">
                        <h2 id="setup-h" class="text-sm font-semibold text-fg">Finish setting up Pilot</h2>
                        <p class="mt-0.5 text-sm text-fg-muted">{{ $required->count() }} steps to your first task. Each opens the page that does it; stop and come back whenever you like.</p>
                    </div>
                    <span class="font-mono text-xs tabular-nums text-fg-muted" data-setup-count>{{ $required->where('done', true)->count() }} of {{ $required->count() }}</span>
                </div>
                <ol class="divide-y divide-line">
                    @foreach ($required as $i => $step)
                        @php
                            $state = $step['done'] ? 'done' : ($i === $current ? 'current' : 'todo');
                            $waitingOn = collect($step['needs'] ?? [])->map(fn ($key) => $required->firstWhere('key', $key))->filter(fn ($need) => $need && ! $need['done'])->first();
                        @endphp
                        <li @class(['flex flex-wrap items-start gap-3 px-5 py-4 sm:flex-nowrap', 'bg-subtle' => $state === 'current']) data-setup-step="{{ $state }}" data-setup-key="{{ $step['key'] }}" @if ($state === 'current') aria-current="step" @endif>
                            @if ($state === 'done')
                                <span class="mt-0.5 flex h-5 w-5 flex-shrink-0 items-center justify-center rounded-full bg-success text-fg-inverse"><iconify-icon icon="lucide:check" class="text-xs" aria-hidden="true"></iconify-icon></span>
                            @else
                                <span @class(['mt-0.5 flex h-5 w-5 flex-shrink-0 items-center justify-center rounded-full border font-mono text-[0.6875rem]', 'border-fg text-fg' => $state === 'current', 'border-line-strong text-fg-muted' => $state !== 'current'])>{{ $i + 1 }}</span>
                            @endif
                            <div class="min-w-0 flex-[1_1_14rem]">
                                @if ($state === 'current')
                                    <p class="text-xs font-medium text-fg-muted" data-setup-next>Next</p>
                                @endif
                                <h3 @class(['text-sm font-medium', 'text-fg-muted' => $state === 'done', 'text-fg' => $state !== 'done'])>{{ $step['label'] }}@if ($state === 'done')<span class="sr-only">, done</span>@endif</h3>
                                <p class="mt-0.5 text-sm text-fg-muted">{{ $step['description'] }}</p>
                            </div>
                            @if (! $step['done'] && $waitingOn)
                                <p class="ml-8 flex-shrink-0 text-xs text-fg-muted sm:ml-0 sm:max-w-[10rem] sm:text-right" data-setup-waiting>After “{{ $waitingOn['label'] }}”</p>
                            @elseif (! $step['done'])
                                <div class="ml-8 flex flex-shrink-0 flex-wrap gap-2 sm:ml-0">
                                    @if (isset($step['form']) && $state === 'current')
                                        <form method="POST" action="{{ $step['form'] }}" data-busy-on-submit>
                                            @csrf
                                            <x-lifna::button size="sm">Keep {{ \App\Models\Workflow::DEFAULT_NAME }}</x-lifna::button>
                                        </form>
                                        <x-lifna::button :href="$step['url']" size="sm" variant="secondary">{{ $step['action'] }}</x-lifna::button>
                                    @else
                                        <x-lifna::button :href="$step['url']" size="sm" :variant="$state === 'current' ? 'primary' : 'secondary'">@isset($step['brand'])<x-lifna::brand-logo :brand="$step['brand']" size="xs" :mono="$state === 'current'" class="-ml-0.5" />@endisset{{ $step['action'] }}</x-lifna::button>
                                        @foreach ($step['more'] ?? [] as [$label, $url, $brand])
                                            <x-lifna::button :href="$url" size="sm" variant="secondary"><x-lifna::brand-logo :brand="$brand" size="xs" class="-ml-0.5" />{{ $label }}</x-lifna::button>
                                        @endforeach
                                    @endif
                                </div>
                            @endif
                        </li>
                    @endforeach
                </ol>
                @if ($optional->isNotEmpty())
                    <div class="border-t border-line" data-setup-optional>
                        <h3 class="px-5 pb-1 pt-4 text-xs font-medium text-fg-muted">Optional, whenever you like</h3>
                        <ul class="divide-y divide-line">
                            @foreach ($optional as $step)
                                <li class="flex flex-wrap items-start gap-3 px-5 py-3 sm:flex-nowrap" data-setup-step="{{ $step['done'] ? 'done' : 'optional' }}" data-setup-key="{{ $step['key'] }}">
                                    <iconify-icon icon="{{ $step['done'] ? 'lucide:circle-check' : 'lucide:circle-dashed' }}" @class(['mt-0.5 flex-shrink-0 text-xl', 'text-success-fg' => $step['done'], 'text-fg-subtle' => ! $step['done']]) aria-hidden="true"></iconify-icon>
                                    <div class="min-w-0 flex-[1_1_14rem]">
                                        <h4 @class(['text-sm font-medium', 'text-fg-muted' => $step['done'], 'text-fg' => ! $step['done']])>{{ $step['label'] }}@if ($step['done'])<span class="sr-only">, done</span>@endif</h4>
                                        <p class="mt-0.5 text-sm text-fg-muted">{{ $step['description'] }}</p>
                                    </div>
                                    @unless ($step['done'])
                                        <x-lifna::button :href="$step['url']" size="sm" variant="secondary" class="ml-8 sm:ml-0">@isset($step['brand'])<x-lifna::brand-logo :brand="$step['brand']" size="xs" class="-ml-0.5" />@endisset{{ $step['action'] }}</x-lifna::button>
                                    @endunless
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </section>
            <x-lifna::empty-state icon="lucide:list-checks" title="No tasks yet"
                description="Tasks you start show up here, sorted by what needs you, what Pilot is doing and what is waiting on others." />
        </div>
    @elseif ($welcome)
        {{-- First run for someone who can't connect integrations: say whether Pilot is ready, never show steps they can't do. --}}
        <div class="max-w-2xl space-y-6" data-member-first-run="{{ $dashboard['ready'] ? 'ready' : 'waiting' }}">
            <x-lifna::card>
                @if ($dashboard['ready'])
                    <h2 class="text-sm font-semibold text-fg">Pilot is ready for {{ $organisation->name }}</h2>
                    <p class="mt-1 text-sm text-fg-muted">Start a task from a Jira ticket, a GitHub issue or your own words. Pilot plans first and waits for approval before it writes anything. You'll see tasks on repositories you can access on your Git provider.</p>
                    @if ($canStart)
                        <div class="mt-4"><x-lifna::button :href="route('tasks.new')" icon="lucide:plus" size="sm">New task</x-lifna::button></div>
                    @endif
                @else
                    <h2 class="text-sm font-semibold text-fg">{{ $organisation->name }} is still being set up</h2>
                    <p class="mt-1 text-sm text-fg-muted">An owner or admin is connecting the Git provider, repositories and an AI key. Once that's done you can start tasks here, and anything that needs you will show up on this page.</p>
                @endif
                <ul class="mt-4 space-y-1.5 border-t border-line pt-4 text-sm">
                    <li><a href="{{ route('settings.account') }}" class="font-medium text-accent-fg hover:text-fg">Link your GitHub or GitLab account</a><span class="text-fg-muted"> so Pilot knows which repositories you can see</span></li>
                    <li><a href="{{ route('settings.notifications') }}" class="font-medium text-accent-fg hover:text-fg">Choose your email notifications</a></li>
                    <li><a href="{{ route('help.show', 'getting-started') }}" class="font-medium text-accent-fg hover:text-fg">Read how Pilot works</a></li>
                </ul>
            </x-lifna::card>
        </div>
    @else
        @php
            $money = fn (float $amount) => \App\Services\Reports\AiCurrency::format($amount);
            $actions = ['plan' => 'Review plan', 'rest' => 'Open', 'questions' => 'Answer', 'replied' => 'Read reply', 'comment' => 'Review comment', 'testing' => 'Record result', 'test_ready' => 'Test', 'failed' => 'Open', 'stopped' => 'Open', 'merge' => 'Open', 'jira_comment' => 'Read'];
            $row = 'flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3';
            $list = 'divide-y divide-line overflow-hidden rounded-card border border-line bg-surface shadow-surface';
        @endphp

        <div class="min-w-0 space-y-8">
            @if ($dashboard['setup'] !== [])
                @php $left = collect($dashboard['setup'])->reject->done->sortBy('optional')->values(); @endphp
                <section aria-labelledby="setup-h" class="overflow-hidden rounded-card border border-line bg-surface shadow-surface" data-setup>
                    <div class="flex items-baseline justify-between gap-3 border-b border-line px-4 py-3">
                        <h2 id="setup-h" class="text-sm font-semibold text-fg">Finish setting up Pilot</h2>
                        <span class="whitespace-nowrap text-xs text-fg-muted">{{ trans_choice('{1} 1 step left|[2,*] :count steps left', $left->reject->optional->count()) }}</span>
                    </div>
                    <ul class="divide-y divide-line">
                        @foreach ($left as $step)
                            @php $waitingOn = $left->first(fn ($need) => in_array($need['key'], $step['needs'] ?? [], true)); @endphp
                            <li class="flex flex-wrap items-center gap-x-4 gap-y-3 px-4 py-3" data-setup-key="{{ $step['key'] }}">
                                <div class="min-w-0 flex-[1_1_18rem]">
                                    <h3 class="text-sm font-medium text-fg">{{ $step['label'] }}@if ($step['optional'])<span class="font-normal text-fg-muted"> (optional)</span>@endif</h3>
                                    <p class="mt-0.5 text-sm text-fg-muted">{{ $step['description'] }}</p>
                                </div>
                                @if ($waitingOn)
                                    <p class="text-xs text-fg-muted" data-setup-waiting>After “{{ $waitingOn['label'] }}”</p>
                                @else
                                    <div class="flex flex-wrap gap-2">
                                        @isset($step['form'])
                                            <form method="POST" action="{{ $step['form'] }}" data-busy-on-submit>
                                                @csrf
                                                <x-lifna::button size="sm" variant="secondary">Keep {{ \App\Models\Workflow::DEFAULT_NAME }}</x-lifna::button>
                                            </form>
                                        @endisset
                                        <x-lifna::button :href="$step['url']" size="sm" :variant="isset($step['form']) ? 'ghost' : 'secondary'">@isset($step['brand'])<x-lifna::brand-logo :brand="$step['brand']" size="xs" class="-ml-0.5" />@endisset{{ $step['action'] }}</x-lifna::button>
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
            @unless ($quiet)
                @include('dashboard.cards.summary')
            @endunless

            @if ($quiet)
                <section aria-labelledby="ov-start" class="rounded-card border border-line bg-surface px-4 py-5 shadow-surface" data-quiet>
                    <h2 id="ov-start" class="text-base font-semibold text-fg">{{ $canStart ? 'What should Pilot work on next?' : 'Nothing is in progress' }}</h2>
                    <p class="mt-1 max-w-2xl text-sm text-fg-muted">Nothing needs you and no tasks are open. {{ $canStart ? 'Pilot writes a plan first and waits for approval before it changes any code.' : 'Tasks show up here when someone starts one.' }}</p>
                    @if ($canStart)
                        <div class="mt-4 flex flex-wrap gap-2">
                            <x-lifna::button :href="route('tasks.new', ['connect' => 1])" icon="lucide:ticket">Pick up a ticket</x-lifna::button>
                            <x-lifna::button :href="route('tasks.create')" icon="lucide:pencil" variant="secondary">Describe a new task</x-lifna::button>
                        </div>
                    @endif
                </section>
            @else
                <section id="needs-you" class="scroll-mt-20" aria-labelledby="ov-needs" data-needs-you>
                    <div class="mb-2 flex items-baseline justify-between gap-3">
                        <h2 id="ov-needs" class="text-sm font-semibold text-fg">Needs you <span class="sr-only">(yours)</span><span class="ml-1 font-mono text-xs font-normal text-fg-muted" data-needs-you-total>{{ $dashboard['waitingCount'] }}</span></h2>
                        {{-- The same list as All tasks' "Needs you" tab and the bell, so the three numbers always agree. --}}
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
                                @php $failed = in_array($item['state']['reason'], ['failed', 'checks'], true); @endphp
                                <li class="{{ $row }}">
                                    <x-lifna::status-dot :tone="$failed ? 'danger' : 'warning'" :label="$failed ? 'Failed' : 'Needs you'" />
                                    <div class="min-w-0 flex-[1_1_16rem]">
                                        <a href="{{ route('projects.tasks.show', [$task->project_id, $task]) }}" class="text-sm font-medium text-fg hover:underline">{{ $task->title }}</a>
                                        <p class="mt-0.5 text-xs text-fg-muted"><span @class(['text-danger-fg' => $failed, 'text-fg' => ! $failed])>{{ $item['state']['label'] }}</span>@if ($task->ticketRef()) · <span @class(['font-mono' => $task->source !== \App\Models\Task::SOURCE_SECURITY])>{{ $task->ticketRef() }}</span>@endif · {{ $task->repository?->shortName() }}@unless ($item['yours']) · started by {{ $task->creator?->name ?? 'someone else' }}@endunless @if ($task->shared_with_count) · shared with {{ trans_choice('{1} 1 other|[2,*] :count others', $task->shared_with_count) }}@endif · {{ $task->updated_at->diffForHumans(short: true) }}</p>
                                    </div>
                                    <x-lifna::button :href="route('projects.tasks.show', [$task->project_id, $task])" size="sm" variant="secondary" class="max-sm:ml-6">{{ $actions[$item['state']['reason']] ?? 'Open' }}</x-lifna::button>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </section>
            @endif

            @if ($dashboard['pickUp'])
                <section aria-labelledby="ov-next" data-pick-up-next>
                    <div class="mb-2 flex items-baseline justify-between gap-3">
                        <h2 id="ov-next" class="text-sm font-semibold text-fg">Tickets to pick up <span class="ml-1 text-xs font-normal text-fg-muted">assigned to you</span></h2>
                        @if ($dashboard['ticketsProject'])
                            <a href="{{ route('projects.tickets', $dashboard['ticketsProject']) }}" class="whitespace-nowrap text-sm font-medium text-accent-fg hover:text-fg" data-all-tickets>All tickets</a>
                        @endif
                    </div>
                    <div class="overflow-hidden rounded-card border border-line bg-surface shadow-surface" data-lazy-fragment="{{ route('dashboard.tickets') }}" data-lazy-error="Your tickets could not be loaded. Try New task instead.">
                        <p class="flex items-center gap-2 px-4 py-3 text-sm text-fg-muted" data-lazy-loading>
                            <iconify-icon icon="lucide:loader-circle" class="animate-spin" aria-hidden="true"></iconify-icon> Looking for your tickets…
                        </p>
                    </div>
                </section>
            @endif

            @unless ($quiet)
                <section id="working" class="scroll-mt-20" aria-labelledby="ov-working" data-working>
                    <div class="mb-2 flex items-baseline justify-between gap-3">
                        <h2 id="ov-working" class="text-sm font-semibold text-fg">Pilot is working <span class="ml-1 font-mono text-xs font-normal text-fg-muted" data-working-total>{{ $dashboard['workingCount'] }}</span> <span class="ml-1 text-xs font-normal text-fg-muted">across the team</span>@if ($dashboard['working']->isEmpty())<span class="ml-2 text-xs font-normal text-fg-muted">Nothing right now</span>@endif</h2>
                        @if ($dashboard['workingCount'] > $dashboard['working']->count())
                            <a href="{{ route('tasks.index', ['scope' => 'all', 'state' => \App\Services\Tasks\TaskAttention::WORKING]) }}" class="whitespace-nowrap text-sm font-medium text-accent-fg hover:text-fg">See all {{ $dashboard['workingCount'] }}</a>
                        @endif
                    </div>
                    @if ($dashboard['working']->isNotEmpty())
                        <ul class="{{ $list }}">
                            @foreach ($dashboard['working'] as $item)
                                @php $task = $item['task']; @endphp
                                <li class="flex items-center gap-4 px-4 py-3">
                                    <x-lifna::status-dot tone="running" label="Pilot is working" />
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

                <section id="with-others" class="scroll-mt-20" aria-labelledby="ov-others" data-with-others>
                    <div class="mb-2 flex items-baseline justify-between gap-3">
                        <h2 id="ov-others" class="text-sm font-semibold text-fg">With someone else <span class="ml-1 font-mono text-xs font-normal text-fg-muted" data-with-others-total>{{ $dashboard['withOthersCount'] }}</span> <span class="ml-1 text-xs font-normal text-fg-muted">across the team</span>@if ($dashboard['withOthers']->isEmpty())<span class="ml-2 text-xs font-normal text-fg-muted">Nothing right now</span>@endif</h2>
                        @if ($dashboard['withOthersCount'] > $dashboard['withOthers']->count())
                            <a href="{{ route('tasks.index', ['scope' => 'all', 'state' => \App\Services\Tasks\TaskAttention::IN_REVIEW]) }}" class="whitespace-nowrap text-sm font-medium text-accent-fg hover:text-fg">See all {{ $dashboard['withOthersCount'] }}</a>
                        @endif
                    </div>
                    @if ($dashboard['withOthers']->isNotEmpty())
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
            @endunless

            <section aria-labelledby="ov-recent" data-recent>
                <h2 id="ov-recent" class="mb-2 text-sm font-semibold text-fg">Recent activity</h2>
                <ul class="{{ $list }}" data-recently-merged>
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
            </section>

            <section aria-labelledby="ov-usage" data-usage>
                <div class="mb-2 flex items-baseline justify-between gap-3">
                    <h2 id="ov-usage" class="text-sm font-semibold text-fg">Usage</h2>
                    @if ($dashboard['spend'])
                        <a href="{{ route('reports.spend') }}" class="text-sm font-medium text-accent-fg hover:text-fg">Usage and spend</a>
                    @endif
                </div>
                @include('dashboard.cards.stats', ['stats' => $dashboard['stats'], 'spend' => $dashboard['spend']])
            </section>
        </div>

        @include('projects.partials.ticket-preview-dialog')
    @endif
</x-layouts.app>
