@props(['title' => null, 'flush' => false, 'width' => 'max-w-5xl'])
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? 'Dashboard' }} · Lifna Pilot{{ \App\Services\Demo\DemoMode::active() ? ' (demo)' : '' }}</title>
    <x-lifna::theme-script />
    {{-- Marks the page as scripted before it paints, so parts that open on a press (the tester picker) start closed. --}}
    <script nonce="{{ Vite::cspNonce() }}">document.documentElement.setAttribute('data-js', '');</script>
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
<body class="min-h-dvh bg-canvas font-sans text-fg antialiased">
    @php
        $me = auth()->user();
        $routeTask = request()->route('task');
        $currentTask = $routeTask instanceof \App\Models\Task ? $routeTask : null;
        $canStartTask = $currentOrganisation && $currentOrganisation->roleOf($me)?->canCreateTasks();
        $needsYouItems = $sidebar['waiting'];
    @endphp
    <x-lifna::app-shell @class(['pilot-workspace' => $flush])>
        <x-slot:header>
            <x-lifna::app-header label="Lifna Pilot">
                <x-slot:start>
                    <x-lifna::nav-toggle for="sidebar" label="Open menu" />
                    <a href="{{ route('dashboard') }}" class="flex items-center rounded-control px-1" aria-label="Lifna Pilot, overview">
                        <x-lifna-brand::logo product="pilot" />
                    </a>
                    @if (\App\Services\Demo\DemoMode::active())
                        {{-- On every page of a demonstration environment, so nobody mistakes simulated work for real work. --}}
                        <a href="{{ route('demo.guide') }}" class="rounded-control focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent" title="Demonstration environment: Git hosts, Jira, Claude, previews and email are simulated. Open the guide." data-demo-label>
                            <x-lifna::badge tone="warning" icon="lucide:flask-conical"><span>Demo<span class="max-sm:sr-only">: simulated services</span></span></x-lifna::badge>
                        </a>
                    @endif
                </x-slot:start>
                <x-slot:end>
                    {{-- Search or jump to: tasks, places and teams in one list, as designed. ⌘K or Ctrl+K opens it anywhere. --}}
                    <x-lifna::command-trigger for="pilot-command" class="!w-56 max-xl:hidden" />
                    <x-lifna::command-trigger for="pilot-command" variant="icon" class="xl:hidden" />
                    <x-lifna::dropdown id="needs-you" align="right" width="xl">
                        <x-slot:trigger>
                            <button type="button" id="needs-you-button" data-lifna-menu-button aria-haspopup="menu" aria-expanded="false" aria-controls="needs-you-menu"
                                class="relative flex h-10 w-10 items-center justify-center rounded-control text-fg-muted transition-colors hover:bg-subtle hover:text-fg lg:h-8 lg:w-8"
                                aria-label="{{ $sidebar['needsYou'] ? trans_choice('{1} :count task needs you|[2,*] :count tasks need you', $sidebar['needsYou']) : 'Nothing needs you' }}" data-needs-you-button>
                                <iconify-icon icon="lucide:bell" class="text-base" aria-hidden="true"></iconify-icon>
                                @if ($sidebar['needsYou'])
                                    <span class="absolute right-1.5 top-1.5 h-2 w-2 rounded-full bg-warning ring-2 ring-surface lg:right-1 lg:top-1" aria-hidden="true" data-needs-you-count="{{ $sidebar['needsYou'] }}"></span>
                                @endif
                            </button>
                        </x-slot:trigger>
                        <x-slot:header>
                            <p class="px-2.5 py-1.5 text-xs font-medium text-fg-muted">Needs you</p>
                        </x-slot:header>
                        @forelse ($needsYouItems->take(8) as $item)
                            <x-lifna::dropdown-item :href="route('projects.tasks.show', [$item['task']->project_id, $item['task']])" :description="$item['state']['label']" status="warning" statusLabel="">{{ $item['task']->title }}</x-lifna::dropdown-item>
                        @empty
                            <div role="menuitem" aria-disabled="true" tabindex="-1" class="px-2.5 py-2 text-sm text-fg-muted">Nothing is waiting on you.</div>
                        @endforelse
                        <x-slot:footer>
                            <x-lifna::dropdown-item :href="route('tasks.index', ['scope' => 'feedback'])" icon="lucide:list-checks">Everything awaiting my feedback</x-lifna::dropdown-item>
                            <x-lifna::dropdown-item :href="route('settings.notifications')" icon="lucide:mail">Email notifications</x-lifna::dropdown-item>
                        </x-slot:footer>
                    </x-lifna::dropdown>
                </x-slot:end>
            </x-lifna::app-header>
        </x-slot:header>

        <x-slot:sidebar>
            <x-lifna::app-sidebar id="sidebar" label="Tasks" width="lg" collapsible persist="pilot-sidebar">
                <x-slot:header>
                    {{-- Landmarks, so screen reader users can jump to the task tools, the workspace links and the account controls. --}}
                    <section aria-label="Task list tools" class="contents">
                    <div class="flex items-center gap-2" data-sidebar-tools>
                        @if ($canStartTask)
                            <x-lifna::button :href="route('tasks.create')" icon="lucide:plus" size="sm" class="min-w-0 flex-1" data-new-task><span data-sidebar-label>New task</span></x-lifna::button>
                        @else
                            <p class="min-w-0 flex-1 truncate px-1 text-sm font-semibold text-fg" data-sidebar-label>Tasks</p>
                        @endif
                        <x-lifna::nav-toggle for="sidebar" action="collapse" />
                    </div>
                    <form method="GET" action="{{ route('tasks.index') }}" role="search" aria-label="Search tasks" data-sidebar-hide class="space-y-2">
                        <x-lifna::search-input name="q" label="Search tasks" />
                    </form>
                    <form method="GET" action="{{ url()->current() }}" data-sidebar-hide data-task-scope>
                        <label for="task-scope" class="sr-only">Show</label>
                        <x-lifna::select id="task-scope" name="scope" data-submit-on-change>
                            @foreach (\App\Services\Tasks\TaskWorkspace::SCOPES as $key => $label)
                                <option value="{{ $key }}" @selected($taskScope === $key)>{{ $label }}</option>
                            @endforeach
                        </x-lifna::select>
                        @if ($sidebarRepositories->count() > 1)
                            {{-- Narrows whichever list is chosen to one repository, and stays chosen between pages like the list does. --}}
                            <label for="task-repository" class="sr-only">Repository</label>
                            <x-lifna::select id="task-repository" name="repo" class="mt-2" data-submit-on-change data-task-repository>
                                <option value="">Every repository</option>
                                @foreach ($sidebarRepositories as $option)
                                    <option value="{{ $option->id }}" @selected($sidebarRepository?->is($option))>{{ $option->full_name }}</option>
                                @endforeach
                            </x-lifna::select>
                        @endif
                        <noscript><x-lifna::button size="sm" variant="secondary" class="mt-2 w-full">Show</x-lifna::button></noscript>
                    </form>
                    </section>
                </x-slot:header>

                {{-- The rail can't show task names, so it gives one way back to the list, marked when something needs this person. --}}
                <div data-sidebar-rail-only>
                    <x-lifna::nav-item :href="route('tasks.index', ['scope' => $taskScope])" icon="lucide:inbox" :data-rail-alert="$sidebar['needsYou'] ? 'true' : null" data-rail-tasks>
                        {{ \App\Services\Tasks\TaskWorkspace::SCOPES[$taskScope] ?? 'My tasks' }}@if ($sidebar['needsYou']): {{ $sidebar['needsYou'] }} {{ $sidebar['needsYou'] === 1 ? 'needs' : 'need' }} you @endif
                    </x-lifna::nav-item>
                </div>
                <div data-sidebar-tasks data-sidebar-hide>
                    @forelse ($sidebar['groups'] as $group)
                        <x-lifna::task-group :title="$group['title']" :count="$group['items']->count()" :open="true"
                            data-task-group="{{ $group['key'] }}">
                            @foreach ($group['items'] as $item)
                                <x-sidebar.task :item="$item" :current="$currentTask" />
                            @endforeach
                        </x-lifna::task-group>
                    @empty
                        <p class="px-2.5 py-3 text-sm text-fg-muted" data-sidebar-label data-sidebar-empty>
                            @if ($sidebarRepository)
                                Nothing in this list on {{ $sidebarRepository->full_name }}.
                            @else
                            @switch ($taskScope)
                                @case ('feedback') Nothing is waiting on you. @break
                                @case ('completed') No completed tasks yet. @break
                                @case ('all') No open tasks. @break
                                @default You have no open tasks.
                            @endswitch
                            @endif
                        </p>
                    @endforelse
                    @if ($sidebar['more'])
                        <a href="{{ route('tasks.index', array_filter(['scope' => $taskScope, 'repository' => $sidebarRepository?->id])) }}" data-sidebar-hide class="mt-1 block rounded-control px-2.5 py-1.5 text-xs font-medium text-fg-muted hover:bg-subtle hover:text-fg">{{ $sidebar['more'] }} more</a>
                    @endif
                </div>

                <x-slot:footer class="!block !p-0">
                    <nav aria-label="Workspace" class="space-y-px px-3 py-2" data-sidebar-secondary>
                        <x-lifna::nav-item :href="route('tasks.index', ['scope' => 'all'])" icon="lucide:list-checks" :active="request()->routeIs('tasks.index')">All tasks</x-lifna::nav-item>
                        <x-lifna::nav-item :href="route('settings.workflows')" icon="lucide:workflow" :active="request()->routeIs('settings.workflows*')">Workflows</x-lifna::nav-item>
                        <x-lifna::nav-item :href="route('repositories.index')" icon="lucide:folder-git-2" :active="request()->routeIs('repositories.*', 'projects.*') && ! $currentTask && ! request()->routeIs('projects.tasks.*')">Repositories</x-lifna::nav-item>
                        <x-lifna::nav-item :href="route('settings.index')" icon="lucide:settings" :active="request()->routeIs('members.*', 'settings.*', 'reports.*') && ! request()->routeIs('settings.workflows*')">Settings</x-lifna::nav-item>
                        @if ($me->isSuperAdmin())
                            <x-lifna::nav-item :href="route('admin.overview')" icon="lucide:shield-check" :active="request()->routeIs('admin.*')">Super admin</x-lifna::nav-item>
                        @endif
                    </nav>
                    <section aria-label="Account and theme" class="flex items-center gap-2 border-t border-line px-3 py-2.5" data-sidebar-account>
                        <x-lifna::dropdown id="account-menu" width="lg" class="min-w-0 flex-1">
                            <x-slot:trigger>
                                <button type="button" id="account-menu-button" data-lifna-menu-button aria-haspopup="menu" aria-expanded="false" aria-controls="account-menu-menu"
                                    class="flex min-h-9 w-full min-w-0 items-center gap-2 rounded-control px-1.5 text-left transition-colors hover:bg-subtle">
                                    <x-avatar :user="$me" class="h-6 w-6 rounded-full bg-subtle text-2xs font-semibold text-fg-muted" aria-hidden="true" />
                                    <span data-sidebar-label class="min-w-0 flex-1 truncate text-sm font-medium text-fg"><span class="sr-only">Account: </span>{{ $me->name }}</span>
                                    <iconify-icon icon="lucide:chevrons-up-down" data-sidebar-hide class="flex-shrink-0 text-sm text-fg-muted" aria-hidden="true"></iconify-icon>
                                </button>
                            </x-slot:trigger>
                            <x-slot:header>
                                <p class="truncate px-2.5 pt-1.5 text-sm font-medium text-fg">{{ $me->name }}</p>
                                <p class="truncate px-2.5 pb-1.5 text-xs text-fg-muted">{{ $me->email }}</p>
                            </x-slot:header>
                            <x-lifna::dropdown-item :href="route('settings.account')" icon="lucide:user-round">Your account</x-lifna::dropdown-item>
                            <x-lifna::dropdown-item :href="route('help.index')" icon="lucide:life-buoy">Help and support</x-lifna::dropdown-item>
                            <x-lifna::dropdown-item :href="route('privacy')" icon="lucide:shield">Privacy</x-lifna::dropdown-item>
                            @if ($currentOrganisation)
                                <x-lifna::dropdown-separator />
                                <p class="px-2.5 pb-1 pt-1.5 text-xs font-medium text-fg-muted">Team</p>
                                @include('components.layouts.partials.teams', ['prefix' => 'account'])
                            @endif
                            <x-lifna::dropdown-separator />
                            <form method="POST" action="{{ route('logout') }}">
                                @csrf
                                <button type="submit" role="menuitem" data-lifna-item tabindex="-1" class="flex min-h-9 w-full items-center gap-2.5 rounded-control px-2.5 py-1.5 text-left text-sm text-danger-fg outline-none transition-colors hover:bg-danger-soft focus:bg-danger-soft [@media(pointer:coarse)]:min-h-11">
                                    <iconify-icon icon="lucide:log-out" class="text-base" aria-hidden="true"></iconify-icon> Sign out
                                </button>
                            </form>
                            @if (filled(config('app.version')))
                                <x-slot:footer>
                                    <p class="px-2.5 py-1 text-xs text-fg-muted">Pilot {{ config('app.version') }}</p>
                                </x-slot:footer>
                            @endif
                        </x-lifna::dropdown>
                        <x-lifna::theme-toggle data-sidebar-hide />
                    </section>
                </x-slot:footer>
            </x-lifna::app-sidebar>
        </x-slot:sidebar>

        @isset($aside)
            <x-slot:aside>{{ $aside }}</x-slot:aside>
        @endisset

        @if ($flush)
            {{-- A workspace page fills the viewport and scrolls inside itself, so its composer and actions stay in reach. --}}
            <div class="pilot-workspace-main flex min-h-0 flex-col">
                @include('components.layouts.partials.notices', ['class' => 'mx-4 mt-3 sm:mx-6'])
                {{ $slot }}
            </div>
        @else
            <div class="px-4 pb-10 pt-6 sm:px-6 lg:px-8">
                <div @class(['mx-auto', $width])>
                    @include('components.layouts.partials.notices', ['class' => 'mb-6'])
                    {{ $slot }}
                </div>
            </div>
        @endif
    </x-lifna::app-shell>
    @include('components.layouts.partials.command')
    <x-form-errors />
</body>
</html>
