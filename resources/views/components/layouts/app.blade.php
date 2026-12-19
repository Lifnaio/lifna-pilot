<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? 'Dashboard' }} · Lifna Pilot</title>
    <x-lifna::theme-script />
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
<body class="min-h-screen bg-canvas font-sans text-fg antialiased">
    <div class="flex min-h-screen">
        {{-- Mobile top bar --}}
        <div class="fixed inset-x-0 top-0 z-30 flex h-14 items-center justify-between border-b border-line bg-surface px-4 lg:hidden">
            <a href="{{ route('dashboard') }}"><x-logo /></a>
            <button type="button" data-sidebar-open class="rounded-control p-2 text-fg-muted hover:bg-subtle" aria-label="Open navigation" aria-controls="sidebar">
                <iconify-icon icon="lucide:menu" class="text-xl"></iconify-icon>
            </button>
        </div>
        <div data-sidebar-backdrop class="fixed inset-0 z-40 hidden bg-black/40 lg:hidden"></div>

        <aside id="sidebar" data-collapsed="false"
            class="group/sidebar fixed inset-y-0 left-0 z-50 flex w-64 -translate-x-full flex-col overflow-hidden border-r border-line bg-canvas transition-[width,transform] duration-150 data-[open=true]:translate-x-0
                lg:sticky lg:top-0 lg:h-screen lg:w-60 lg:translate-x-0 lg:data-[collapsed=true]:w-16">
            {{-- Brand and collapse --}}
            <div class="flex items-center justify-between gap-1 px-3 pb-2 pt-3 group-data-[collapsed=true]/sidebar:flex-col group-data-[collapsed=true]/sidebar:px-2">
                <a href="{{ route('dashboard') }}" class="flex min-w-0 items-center gap-2 rounded-control px-1">
                    <x-lifna-brand::logo product="pilot" class="group-data-[collapsed=true]/sidebar:hidden" />
                    <x-lifna-brand::logo :wordmark="false" product="pilot" class="hidden group-data-[collapsed=true]/sidebar:inline-flex" />
                </a>
                <button type="button" data-sidebar-collapse aria-controls="sidebar" aria-expanded="true" aria-label="Collapse sidebar"
                    class="hidden h-9 w-9 items-center justify-center rounded-control text-fg-subtle transition-colors hover:bg-subtle hover:text-fg lg:flex">
                    <iconify-icon icon="lucide:panel-left-close" class="text-xl group-data-[collapsed=true]/sidebar:hidden"></iconify-icon>
                    <iconify-icon icon="lucide:panel-left-open" class="hidden text-xl group-data-[collapsed=true]/sidebar:inline-block"></iconify-icon>
                </button>
                <button type="button" data-sidebar-close aria-label="Close navigation" class="flex h-9 w-9 items-center justify-center rounded-control text-fg-subtle hover:bg-subtle lg:hidden">
                    <iconify-icon icon="lucide:x" class="text-xl"></iconify-icon>
                </button>
            </div>

            {{-- Organisation switcher --}}
            @if ($currentOrganisation)
                <div class="relative px-2" data-menu>
                    <button type="button" data-menu-toggle aria-haspopup="menu" aria-expanded="false" title="{{ $currentOrganisation->name }}"
                        class="flex w-full items-center gap-2 rounded-control border border-line bg-surface px-2 py-2 text-left shadow-surface transition-colors hover:border-line-strong
                            group-data-[collapsed=true]/sidebar:justify-center group-data-[collapsed=true]/sidebar:border-0 group-data-[collapsed=true]/sidebar:bg-transparent group-data-[collapsed=true]/sidebar:shadow-none">
                        <span class="flex h-6 w-6 flex-shrink-0 items-center justify-center text-fg-muted">
                            <iconify-icon icon="{{ $currentOrganisation->personal ? 'lucide:user-round' : 'lucide:building-2' }}" class="text-base"></iconify-icon>
                        </span>
                        <span class="min-w-0 flex-1 truncate text-sm font-medium text-fg group-data-[collapsed=true]/sidebar:hidden">{{ $currentOrganisation->name }}</span>
                        <iconify-icon icon="lucide:chevrons-up-down" class="flex-shrink-0 text-fg-subtle group-data-[collapsed=true]/sidebar:hidden"></iconify-icon>
                    </button>
                    <div data-menu-panel role="menu" class="absolute left-2 right-2 z-30 mt-2 hidden rounded-card border border-line bg-surface p-1 shadow-overlay group-data-[collapsed=true]/sidebar:left-full group-data-[collapsed=true]/sidebar:right-auto group-data-[collapsed=true]/sidebar:top-0 group-data-[collapsed=true]/sidebar:ml-2 group-data-[collapsed=true]/sidebar:mt-0 group-data-[collapsed=true]/sidebar:w-56">
                        @foreach ($organisations as $org)
                            <form method="POST" action="{{ route('organisations.switch', $org) }}">
                                @csrf
                                <button type="submit" role="menuitem" @class([
                                    'flex w-full items-center gap-2 rounded-card px-3 py-2.5 text-left text-sm transition-colors',
                                    'bg-accent-soft font-semibold text-accent-fg' => $org->is($currentOrganisation),
                                    'text-fg-muted hover:bg-subtle' => ! $org->is($currentOrganisation),
                                ])>
                                    <iconify-icon icon="{{ $org->personal ? 'lucide:user-round' : 'lucide:building-2' }}" class="flex-shrink-0 text-base text-fg-subtle"></iconify-icon>
                                    <span class="min-w-0 flex-1 truncate">{{ $org->name }}</span>
                                    @if ($org->is($currentOrganisation))
                                        <iconify-icon icon="lucide:check" class="text-fg-subtle"></iconify-icon>
                                    @endif
                                </button>
                            </form>
                        @endforeach
                        <div class="my-1 border-t border-line"></div>
                        <a href="{{ route('teams.create') }}" role="menuitem" class="flex w-full items-center gap-2 rounded-card px-3 py-2.5 text-left text-sm text-fg-muted transition-colors hover:bg-subtle">
                            <iconify-icon icon="lucide:plus" class="flex-shrink-0 text-base text-fg-subtle"></iconify-icon>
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
                        <a href="{{ route('projects.index') }}" class="text-xs font-medium text-fg-subtle hover:text-fg">All</a>
                    </x-slot:action>
                    @forelse ($sidebarProjects as $sidebarProject)
                        @php($isCurrent = $currentProject instanceof \App\Models\Project && $currentProject->is($sidebarProject))
                        @php($needsYouCount = $sidebarNeedsYou[$sidebarProject->id] ?? 0)
                        <x-sidebar.link :href="route('projects.show', $sidebarProject)" :icon="$isCurrent ? 'lucide:folder-open' : 'lucide:folder'" :active="$isCurrent && request()->routeIs('projects.show')">{{ $sidebarProject->name }}<x-slot:trailing>
                            @if ($needsYouCount)
                                <span class="ml-auto rounded-full bg-warning-soft px-1.5 text-xs font-semibold text-warning-fg group-data-[collapsed=true]/sidebar:hidden" data-needs-you-count title="{{ $needsYouCount === 1 ? '1 task needs you' : $needsYouCount.' tasks need you' }}">{{ $needsYouCount }}<span class="sr-only"> need you</span></span>
                            @endif
                        </x-slot:trailing></x-sidebar.link>
                        @if ($isCurrent)
                            <div class="space-y-0.5 pl-5 group-data-[collapsed=true]/sidebar:hidden">
                                @forelse ($sidebarTasks as $item)
                                    @php($startsGroup = $loop->first ? $item['mine'] : ($sidebarTasks[$loop->index - 1]['mine'] && ! $item['mine']))
                                    @if ($startsGroup)
                                        <p @class(['px-2 pb-1 text-[0.6875rem] font-medium text-fg-muted', 'pt-1' => $loop->first, 'pt-3' => ! $loop->first])>{{ $item['mine'] ? 'Needs you' : 'Other tasks' }}</p>
                                    @endif
                                    <x-sidebar.task :item="$item" :project="$sidebarProject" />
                                @empty
                                    @if ($sidebarHeldTasks->isEmpty())
                                        <p class="px-3 py-1 text-xs text-fg-subtle">No tasks yet</p>
                                    @endif
                                @endforelse
                                @if ($sidebarMoreTasks)
                                    <a href="{{ route('projects.show', $sidebarProject) }}" class="block rounded-control px-2 py-1 text-xs text-fg-muted hover:bg-subtle hover:text-fg">{{ $sidebarMoreTasks }} more</a>
                                @endif
                                @if ($sidebarHeldTasks->isNotEmpty())
                                    {{-- Tickets someone else has in Jira, such as testers in UAT, fold away so a long UAT queue doesn't bury the tasks that need this person. --}}
                                    <details class="group/held pt-2" data-held-tasks @if ($sidebarHeldTasks->contains(fn ($held) => request()->route('task') instanceof \App\Models\Task && request()->route('task')->is($held['task']))) open @endif>
                                        <summary class="flex cursor-pointer list-none items-center gap-1.5 rounded-control px-2 py-1 text-xs font-medium text-fg-muted hover:bg-subtle [&::-webkit-details-marker]:hidden">
                                            <iconify-icon icon="lucide:chevron-right" class="text-xs transition-transform group-open/held:rotate-90" aria-hidden="true"></iconify-icon>
                                            <iconify-icon icon="lucide:flask-conical" class="text-info-fg" aria-hidden="true"></iconify-icon>
                                            <span class="min-w-0 leading-tight"><span class="block truncate">{{ $sidebarHeldTasks->every(fn ($held) => $held['task']->ticket_in_uat) ? 'In UAT' : 'With others' }}</span><span class="block truncate font-normal text-fg-subtle">No action needed</span></span>
                                            <span class="ml-auto rounded-full bg-line/70 px-1.5 text-[0.6875rem] font-semibold text-fg-muted" data-held-count>{{ $sidebarHeldTasks->count() }}</span>
                                        </summary>
                                        <div class="mt-0.5 space-y-0.5">
                                            @foreach ($sidebarHeldTasks as $item)
                                                <x-sidebar.task :item="$item" :project="$sidebarProject" />
                                            @endforeach
                                        </div>
                                    </details>
                                @endif
                                @can('createTask', $sidebarProject)
                                    <a href="{{ route('projects.tasks.create', $sidebarProject) }}" class="flex items-center gap-1.5 rounded-control px-2 py-1.5 text-xs text-fg-muted hover:bg-subtle hover:text-fg">
                                        <iconify-icon icon="lucide:plus"></iconify-icon> New task
                                    </a>
                                @endcan
                            </div>
                        @endif
                    @empty
                        <p class="px-3 text-xs text-fg-subtle group-data-[collapsed=true]/sidebar:hidden">No projects yet</p>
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
            <div class="relative border-t border-line/80 p-3 group-data-[collapsed=true]/sidebar:px-2" data-menu>
                <div class="flex items-center gap-3 rounded-card px-2 py-2 group-data-[collapsed=true]/sidebar:justify-center group-data-[collapsed=true]/sidebar:px-0">
                    <button type="button" data-menu-toggle aria-haspopup="menu" aria-expanded="false" aria-label="Account options"
                        class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-full bg-subtle text-sm font-semibold text-fg-muted ring-1 ring-line">
                        <x-avatar :user="auth()->user()" class="h-full w-full rounded-full" />
                    </button>
                    <div class="min-w-0 flex-1 group-data-[collapsed=true]/sidebar:hidden">
                        <p class="truncate text-sm font-semibold text-fg">{{ auth()->user()->name }}</p>
                        <p class="truncate text-xs text-fg-muted">{{ auth()->user()->email }}</p>
                    </div>
                    <button type="button" data-menu-toggle aria-haspopup="menu" aria-expanded="false" aria-label="Account options"
                        class="rounded-control p-1 text-fg-muted transition-colors hover:bg-subtle hover:text-fg group-data-[collapsed=true]/sidebar:hidden">
                        <iconify-icon icon="lucide:ellipsis" class="text-xl"></iconify-icon>
                    </button>
                </div>
                <div data-menu-panel role="menu" class="absolute bottom-[calc(100%+0.5rem)] right-3 z-40 hidden w-56 rounded-card border border-line bg-surface p-1.5 shadow-overlay group-data-[collapsed=true]/sidebar:left-2 group-data-[collapsed=true]/sidebar:right-auto">
                    <a href="{{ route('settings.account') }}" role="menuitem" class="flex w-full items-center gap-2 rounded-control px-3 py-2 text-left text-sm font-medium text-fg-muted hover:bg-subtle">
                        <iconify-icon icon="lucide:settings"></iconify-icon> Your account
                    </a>
                    <div class="flex items-center justify-between gap-2 px-3 py-1.5 text-sm font-medium text-fg-muted">
                        Theme
                        <x-lifna::theme-toggle />
                    </div>
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit" role="menuitem" class="flex w-full items-center gap-2 rounded-control px-3 py-2 text-left text-sm font-medium text-danger-fg hover:bg-danger-soft">
                            <iconify-icon icon="lucide:log-out"></iconify-icon> Sign out
                        </button>
                    </form>
                </div>
                <p class="mt-1 px-2 text-[11px] font-medium text-fg-subtle group-data-[collapsed=true]/sidebar:hidden">
                    @if (filled(config('app.version')))
                        Pilot {{ config('app.version') }} <span aria-hidden="true">·</span>
                    @endif
                    <a href="{{ route('privacy') }}" class="hover:text-fg">Privacy</a>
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
