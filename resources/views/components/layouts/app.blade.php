<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? 'Dashboard' }} · Lifna Pilot</title>
    <x-favicon />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    {{-- Browsers that support it start loading a page while the pointer rests on its link, so the click
         itself is near instant. Links that sign in, connect an app or open a file are left alone. --}}
    <script type="speculationrules" nonce="{{ Vite::cspNonce() }}">
    @verbatim
        {"prefetch": [{"source": "document", "eagerness": "moderate", "where": {"and": [
            {"href_matches": "/*"},
            {"not": {"href_matches": ["/logout", "/login/*", "/github/*", "/invitations/*", "/*/callback", "/*/*/callback", "/*/*/*/callback", "/projects/*/tasks/*/images/*"]}},
            {"not": {"selector_matches": "[data-no-prefetch], [target=_blank], [download]"}}
        ]}}]}
    @endverbatim
    </script>
</head>
<body class="min-h-screen bg-canvas font-sans text-slate-900 antialiased">
    <div class="flex min-h-screen">
        {{-- Mobile top bar --}}
        <div class="fixed inset-x-0 top-0 z-30 flex h-14 items-center justify-between border-b border-slate-200 bg-white px-4 lg:hidden">
            <a href="{{ route('dashboard') }}"><x-logo /></a>
            <button type="button" data-sidebar-open class="rounded-lg p-2 text-slate-600 hover:bg-slate-100" aria-label="Open navigation" aria-controls="sidebar">
                <iconify-icon icon="lucide:menu" class="text-xl"></iconify-icon>
            </button>
        </div>
        <div data-sidebar-backdrop class="fixed inset-0 z-40 hidden bg-slate-900/40 lg:hidden"></div>

        <aside id="sidebar" data-collapsed="false"
            class="group/sidebar pilot-sidebar fixed inset-y-0 left-0 z-50 flex w-64 -translate-x-full flex-col overflow-hidden border-r border-slate-200 transition-[width,transform] duration-150 data-[open=true]:translate-x-0
                lg:sticky lg:top-4 lg:my-4 lg:ml-3 lg:h-[calc(100vh-2rem)] lg:w-60 lg:translate-x-0 lg:rounded-xl lg:border lg:data-[collapsed=true]:w-16">
            {{-- Brand and collapse --}}
            <div class="flex items-center justify-between gap-1 px-3 pb-2 pt-3 group-data-[collapsed=true]/sidebar:flex-col group-data-[collapsed=true]/sidebar:px-2">
                <a href="{{ route('dashboard') }}" class="flex min-w-0 items-center gap-2 rounded-lg">
                    <span class="flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-lg bg-purple-700 text-white">
                        <iconify-icon icon="lucide:sparkles" class="text-base"></iconify-icon>
                    </span>
                    <span class="truncate text-lg font-bold tracking-tight text-slate-950 group-data-[collapsed=true]/sidebar:hidden">Pilot</span>
                </a>
                <button type="button" data-sidebar-collapse aria-controls="sidebar" aria-expanded="true" aria-label="Collapse sidebar"
                    class="hidden h-9 w-9 items-center justify-center rounded-lg text-slate-400 transition-colors hover:bg-white hover:text-slate-700 lg:flex">
                    <iconify-icon icon="lucide:panel-left-close" class="text-xl group-data-[collapsed=true]/sidebar:hidden"></iconify-icon>
                    <iconify-icon icon="lucide:panel-left-open" class="hidden text-xl group-data-[collapsed=true]/sidebar:inline-block"></iconify-icon>
                </button>
                <button type="button" data-sidebar-close aria-label="Close navigation" class="flex h-9 w-9 items-center justify-center rounded-lg text-slate-400 hover:bg-white lg:hidden">
                    <iconify-icon icon="lucide:x" class="text-xl"></iconify-icon>
                </button>
            </div>

            {{-- Organisation switcher --}}
            @if ($currentOrganisation)
                <div class="relative px-2" data-menu>
                    <button type="button" data-menu-toggle aria-haspopup="menu" aria-expanded="false" title="{{ $currentOrganisation->name }}"
                        class="flex w-full items-center gap-2 rounded-lg border border-slate-200 bg-white px-2 py-2 text-left shadow-sm transition-colors hover:border-purple-200
                            group-data-[collapsed=true]/sidebar:justify-center group-data-[collapsed=true]/sidebar:border-0 group-data-[collapsed=true]/sidebar:bg-transparent group-data-[collapsed=true]/sidebar:shadow-none">
                        <span class="flex h-6 w-6 flex-shrink-0 items-center justify-center text-slate-500">
                            <iconify-icon icon="{{ $currentOrganisation->personal ? 'lucide:user-round' : 'lucide:building-2' }}" class="text-base"></iconify-icon>
                        </span>
                        <span class="min-w-0 flex-1 truncate text-sm font-medium text-slate-800 group-data-[collapsed=true]/sidebar:hidden">{{ $currentOrganisation->name }}</span>
                        <iconify-icon icon="lucide:chevrons-up-down" class="flex-shrink-0 text-slate-400 group-data-[collapsed=true]/sidebar:hidden"></iconify-icon>
                    </button>
                    <div data-menu-panel role="menu" class="absolute left-2 right-2 z-30 mt-2 hidden rounded-2xl border border-slate-200 bg-white p-1 shadow-xl shadow-slate-950/20 group-data-[collapsed=true]/sidebar:left-full group-data-[collapsed=true]/sidebar:right-auto group-data-[collapsed=true]/sidebar:top-0 group-data-[collapsed=true]/sidebar:ml-2 group-data-[collapsed=true]/sidebar:mt-0 group-data-[collapsed=true]/sidebar:w-56">
                        @foreach ($organisations as $org)
                            <form method="POST" action="{{ route('organisations.switch', $org) }}">
                                @csrf
                                <button type="submit" role="menuitem" @class([
                                    'flex w-full items-center gap-2 rounded-xl px-3 py-2.5 text-left text-sm transition-colors',
                                    'bg-purple-50 font-semibold text-purple-800' => $org->is($currentOrganisation),
                                    'text-slate-700 hover:bg-slate-50' => ! $org->is($currentOrganisation),
                                ])>
                                    <iconify-icon icon="{{ $org->personal ? 'lucide:user-round' : 'lucide:building-2' }}" class="flex-shrink-0 text-base text-slate-400"></iconify-icon>
                                    <span class="min-w-0 flex-1 truncate">{{ $org->name }}</span>
                                    @if ($org->is($currentOrganisation))
                                        <iconify-icon icon="lucide:check" class="text-purple-700"></iconify-icon>
                                    @endif
                                </button>
                            </form>
                        @endforeach
                        <div class="my-1 border-t border-slate-100"></div>
                        <a href="{{ route('teams.create') }}" role="menuitem" class="flex w-full items-center gap-2 rounded-xl px-3 py-2.5 text-left text-sm text-slate-700 transition-colors hover:bg-slate-50">
                            <iconify-icon icon="lucide:plus" class="flex-shrink-0 text-base text-slate-400"></iconify-icon>
                            <span>New team</span>
                        </a>
                    </div>
                </div>
            @endif

            <nav class="flex-1 space-y-5 overflow-y-auto px-3 py-4 group-data-[collapsed=true]/sidebar:px-2" aria-label="Primary navigation">
                <div class="space-y-1">
                    <x-sidebar.link :href="route('dashboard')" icon="lucide:layout-dashboard" :active="request()->routeIs('dashboard')">Overview</x-sidebar.link>
                    @if ($currentOrganisation && auth()->user()->can('createProject', $currentOrganisation))
                        <x-sidebar.link :href="route('projects.create')" icon="lucide:square-pen" :active="request()->routeIs('projects.create')">New project</x-sidebar.link>
                    @endif
                </div>

                <x-sidebar.section label="Projects">
                    <x-slot:action>
                        <a href="{{ route('projects.index') }}" class="text-xs font-medium text-slate-400 hover:text-purple-700">All</a>
                    </x-slot:action>
                    @forelse ($sidebarProjects as $sidebarProject)
                        @php($isCurrent = $currentProject instanceof \App\Models\Project && $currentProject->is($sidebarProject))
                        @php($needsYouCount = $sidebarNeedsYou[$sidebarProject->id] ?? 0)
                        <x-sidebar.link :href="route('projects.show', $sidebarProject)" :icon="$isCurrent ? 'lucide:folder-open' : 'lucide:folder'" :active="$isCurrent && request()->routeIs('projects.show')">{{ $sidebarProject->name }}<x-slot:trailing>
                            @if ($needsYouCount)
                                <span class="ml-auto rounded-full bg-amber-100 px-1.5 text-xs font-semibold text-amber-800 group-data-[collapsed=true]/sidebar:hidden" data-needs-you-count title="{{ $needsYouCount === 1 ? '1 task needs you' : $needsYouCount.' tasks need you' }}">{{ $needsYouCount }}<span class="sr-only"> need you</span></span>
                            @endif
                        </x-slot:trailing></x-sidebar.link>
                        @if ($isCurrent)
                            <div class="space-y-0.5 pl-5 group-data-[collapsed=true]/sidebar:hidden">
                                @forelse ($sidebarTasks as $item)
                                    @php($sidebarTask = $item['task'])
                                    @php($state = $item['state'])
                                    @php($isCurrentTask = request()->route('task') instanceof \App\Models\Task && request()->route('task')->is($sidebarTask))
                                    @php($startsGroup = $loop->first ? $item['mine'] : ($sidebarTasks[$loop->index - 1]['mine'] && ! $item['mine']))
                                    @if ($startsGroup)
                                        <p @class(['px-2 pb-1 text-[0.6875rem] font-medium text-slate-500', 'pt-1' => $loop->first, 'pt-3' => ! $loop->first])>{{ $item['mine'] ? 'Needs you' : 'Other tasks' }}</p>
                                    @endif
                                    <a href="{{ route('projects.tasks.show', [$sidebarProject, $sidebarTask]) }}" title="{{ $sidebarTask->title }} · {{ $state['label'] }}" data-task-state="{{ $state['group'] }}" @if ($isCurrentTask) aria-current="page" @endif @class([
                                        'flex items-start gap-2.5 rounded-lg px-2 py-1.5 transition-colors',
                                        'bg-white shadow-sm ring-1 ring-slate-200' => $isCurrentTask,
                                        'hover:bg-white/70' => ! $isCurrentTask,
                                    ])>
                                        {{-- Amber is the only attention colour; purple pulses only while the agent is busy. --}}
                                        <x-lifna::status-dot size="sm" class="mt-[0.4375rem]" data-task-status="{{ $sidebarTask->status }}" aria-hidden="true"
                                            :tone="match ($state['group']) { 'needs_you' => 'warning', 'working' => 'running', default => 'neutral' }"
                                            :pulse="$state['group'] === 'working'" />
                                        <span class="min-w-0 flex-1">
                                            <span class="flex items-start gap-1">
                                                {{-- Greyed: someone else has the ticket in Jira, so there's nothing for this person to do. --}}
                                                @php($elsewhere = $state['reason'] === 'someone_else')
                                                @php($inUat = $elsewhere && $sidebarTask->ticket_in_uat)
                                                <span @class(['line-clamp-2 text-[0.8125rem] leading-snug', 'font-medium' => $isCurrentTask, 'text-slate-500' => $elsewhere, 'text-slate-900' => $isCurrentTask && ! $elsewhere, 'text-slate-800' => ! $isCurrentTask && ! $elsewhere])>{{ $sidebarTask->title }}</span>
                                                @if ($inUat)
                                                    <span class="ml-auto mt-px inline-flex flex-shrink-0 items-center gap-0.5 rounded-full bg-cyan-100 px-1.5 text-[0.6875rem] font-semibold leading-4 text-cyan-800" data-uat-pill><iconify-icon icon="lucide:flask-conical" aria-hidden="true"></iconify-icon>UAT</span>
                                                @endif
                                                @if ($sidebarTask->shared_with_count)
                                                    <iconify-icon icon="lucide:users" @class(['mt-0.5 flex-shrink-0 text-xs text-slate-400', 'ml-auto' => ! $inUat]) title="Shared task" data-shared-task></iconify-icon>
                                                    <span class="sr-only">(shared)</span>
                                                @endif
                                            </span>
                                            @if ($elsewhere)
                                                <span class="flex items-center gap-1 truncate text-xs text-slate-400" data-with-someone-else><iconify-icon icon="lucide:user-round" class="flex-shrink-0" aria-hidden="true"></iconify-icon><span class="truncate">With {{ $sidebarTask->ticket_assignee }}</span></span>
                                            @else
                                                <span class="block truncate text-xs text-slate-500">{{ $state['label'] }}</span>
                                            @endif
                                        </span>
                                    </a>
                                @empty
                                    <p class="px-3 py-1 text-xs text-slate-400">No tasks yet</p>
                                @endforelse
                                @if ($sidebarMoreTasks)
                                    <a href="{{ route('projects.show', $sidebarProject) }}" class="block rounded-lg px-2 py-1 text-xs text-slate-500 hover:bg-white/70 hover:text-purple-700">{{ $sidebarMoreTasks }} more</a>
                                @endif
                                @can('createTask', $sidebarProject)
                                    <a href="{{ route('projects.tasks.create', $sidebarProject) }}" class="flex items-center gap-1.5 rounded-lg px-2 py-1.5 text-xs text-slate-500 hover:bg-white/70 hover:text-purple-700">
                                        <iconify-icon icon="lucide:plus"></iconify-icon> New task
                                    </a>
                                @endcan
                            </div>
                        @endif
                    @empty
                        <p class="px-3 text-xs text-slate-400 group-data-[collapsed=true]/sidebar:hidden">No projects yet</p>
                    @endforelse
                </x-sidebar.section>

                @if ($currentOrganisation)
                    <x-sidebar.section :label="$currentOrganisation->personal ? 'Workspace' : 'Team'">
                        <x-sidebar.link :href="route('members.index')" icon="lucide:users" :active="request()->routeIs('members.*')">Members</x-sidebar.link>
                        @can('viewReports', $currentOrganisation)
                            <x-sidebar.link :href="route('reports.spend')" icon="lucide:chart-column" :active="request()->routeIs('reports.spend*')">Usage and spend</x-sidebar.link>
                        @endcan
                        <x-sidebar.link :href="route('settings.workflows')" icon="lucide:workflow" :active="request()->routeIs('settings.workflows*')">Workflows</x-sidebar.link>
                        <x-sidebar.link :href="route('settings.jira')" icon="lucide:ticket" :active="request()->routeIs('settings.jira*')">Jira</x-sidebar.link>
                        @can('manageIntegrations', $currentOrganisation)
                            <x-sidebar.link :href="route('settings.ai')" icon="lucide:bot" :active="request()->routeIs('settings.ai*')">AI providers</x-sidebar.link>
                            <x-sidebar.link :href="route('settings.hosting')" icon="lucide:server" :active="request()->routeIs('settings.hosting*')">Hosting</x-sidebar.link>
                            <x-sidebar.link :href="route('settings.logs')" icon="lucide:scroll-text" :active="request()->routeIs('settings.logs*')">Logs</x-sidebar.link>
                        @endcan
                        @if (config('pilot.billing.enabled'))
                            @can('manageBilling', $currentOrganisation)
                                <x-sidebar.link :href="route('settings.billing')" icon="lucide:credit-card" :active="request()->routeIs('settings.billing*')">Billing</x-sidebar.link>
                            @endcan
                        @endif
                    </x-sidebar.section>
                @endif

                @if (auth()->user()->isSuperAdmin())
                    <x-sidebar.section label="Platform">
                        <x-sidebar.link :href="route('admin.overview')" icon="lucide:shield-check" :active="request()->routeIs('admin.*')">Super admin</x-sidebar.link>
                    </x-sidebar.section>
                @endif

                <div class="space-y-1">
                    <x-sidebar.link :href="route('help.index')" icon="lucide:life-buoy" :active="request()->routeIs('help.*', 'support.*')">Help and support</x-sidebar.link>
                </div>
            </nav>

            {{-- Account --}}
            <div class="relative border-t border-slate-200/80 p-3 group-data-[collapsed=true]/sidebar:px-2" data-menu>
                <div class="flex items-center gap-3 rounded-xl px-2 py-2 group-data-[collapsed=true]/sidebar:justify-center group-data-[collapsed=true]/sidebar:px-0">
                    <button type="button" data-menu-toggle aria-haspopup="menu" aria-expanded="false" aria-label="Account options"
                        class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-xl bg-purple-100 text-sm font-semibold text-purple-700 ring-1 ring-purple-200">
                        <x-avatar :user="auth()->user()" class="h-full w-full rounded-xl" />
                    </button>
                    <div class="min-w-0 flex-1 group-data-[collapsed=true]/sidebar:hidden">
                        <p class="truncate text-sm font-semibold text-slate-900">{{ auth()->user()->name }}</p>
                        <p class="truncate text-xs text-slate-500">{{ auth()->user()->email }}</p>
                    </div>
                    <button type="button" data-menu-toggle aria-haspopup="menu" aria-expanded="false" aria-label="Account options"
                        class="rounded-md p-1 text-slate-700 transition-colors hover:bg-purple-100 hover:text-purple-700 group-data-[collapsed=true]/sidebar:hidden">
                        <iconify-icon icon="lucide:ellipsis" class="text-xl"></iconify-icon>
                    </button>
                </div>
                <div data-menu-panel role="menu" class="absolute bottom-[calc(100%+0.5rem)] right-3 z-40 hidden w-44 rounded-xl border border-slate-200 bg-white p-1.5 shadow-xl shadow-slate-900/15 group-data-[collapsed=true]/sidebar:left-2 group-data-[collapsed=true]/sidebar:right-auto">
                    <a href="{{ route('settings.account') }}" role="menuitem" class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-left text-sm font-medium text-slate-700 hover:bg-slate-50">
                        <iconify-icon icon="lucide:settings"></iconify-icon> Your account
                    </a>
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit" role="menuitem" class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-left text-sm font-medium text-red-600 hover:bg-red-50">
                            <iconify-icon icon="lucide:log-out"></iconify-icon> Sign out
                        </button>
                    </form>
                </div>
                <p class="mt-1 px-2 text-[11px] font-medium text-slate-400 group-data-[collapsed=true]/sidebar:hidden">
                    @if (filled(config('app.version')))
                        Pilot {{ config('app.version') }} <span aria-hidden="true">·</span>
                    @endif
                    <a href="{{ route('privacy') }}" class="hover:text-purple-700">Privacy</a>
                </p>
            </div>
        </aside>
        {{-- Runs before first paint so a collapsed sidebar doesn't flash open on every page load. --}}
        <script nonce="{{ Vite::cspNonce() }}">
            document.getElementById('sidebar').dataset.collapsed = localStorage.getItem('pilot-sidebar-collapsed') === 'true' ? 'true' : 'false';
        </script>

        <main class="min-w-0 flex-1 px-4 pb-8 pt-20 sm:px-8 lg:pt-8">
            <div class="mx-auto max-w-5xl">
                @if (session('status'))
                    <x-lifna::alert tone="success" class="mb-6">{{ session('status') }}</x-lifna::alert>
                @endif
                @if (auth()->user() && ! auth()->user()->hasVerifiedEmail())
                    <x-lifna::alert tone="info" icon="lucide:mail" title="Confirm your email" class="mb-6" data-verify-email>
                        Open the link we sent to {{ auth()->user()->email }}. Until then you can look around, but not connect GitHub, Jira, GitLab, an AI key, hosting or logs.
                        <x-slot:actions>
                            <form method="POST" action="{{ route('verification.send') }}">
                                @csrf
                                <x-lifna::button size="sm" variant="secondary">Send the link again</x-lifna::button>
                            </form>
                        </x-slot:actions>
                    </x-lifna::alert>
                @endif
                @if (session('error') && session('plan_limit'))
                    <x-plan-limit :message="session('error')" :organisation="$currentOrganisation" class="mb-6" />
                @elseif (session('error'))
                    <x-lifna::alert tone="danger" class="mb-6">{{ session('error') }}</x-lifna::alert>
                @endif
                {{ $slot }}
            </div>
        </main>
    </div>
    <x-form-errors />
</body>
</html>
