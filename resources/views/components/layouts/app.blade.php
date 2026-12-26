@props(['title' => null, 'flush' => false, 'width' => 'max-w-5xl', 'settings' => null, 'admin' => null])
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
            {"not": {"href_matches": ["/logout", "/login/*", "/github/*", "/invitations/*", "/*/callback", "/*/*/callback", "/*/*/*/callback", "/projects/*/tasks/*/images/*", "/projects/*/tasks/*/designs/*"]}},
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
                            <x-lifna::badge tone="warning" icon="lucide:flask-conical"><span class="max-[22em]:sr-only">Demo<span class="max-sm:sr-only">: simulated services</span></span></x-lifna::badge>
                        </a>
                    @endif
                </x-slot:start>
                <x-slot:end>
                    {{-- Search or jump to: tasks, places and teams in one list, as designed. ⌘K or Ctrl+K opens it anywhere. --}}
                    <x-lifna::command-trigger for="pilot-command" class="!w-56 max-xl:hidden" />
                    <x-lifna::command-trigger for="pilot-command" variant="icon" class="xl:hidden" />
                    @include('components.layouts.partials.needs-you')
                </x-slot:end>
            </x-lifna::app-header>
        </x-slot:header>

        <x-slot:sidebar>
            @if ($admin)
                @include('components.layouts.partials.admin-sidebar', ['current' => $admin])
            @elseif ($settings)
                {{-- Settings takes the sidebar's place rather than sitting beside it, as in Cloud: one contextual navigation at a time. --}}
                @include('components.layouts.partials.settings-sidebar', ['current' => $settings])
            @elseif (! $currentOrganisation)
                {{-- Without a team there are no tasks, repositories or workflows, so only the places that work are listed. --}}
                <x-lifna::app-sidebar id="sidebar" label="Pilot" width="lg" data-no-team-sidebar>
                    <nav aria-label="Workspace" class="space-y-px">
                        <x-lifna::nav-item :href="route('dashboard')" icon="lucide:layout-dashboard" :active="request()->routeIs('dashboard')">Overview</x-lifna::nav-item>
                        @if ($me->isSuperAdmin())
                            <x-lifna::nav-item :href="route('admin.overview')" icon="lucide:shield-check">Super admin</x-lifna::nav-item>
                        @endif
                        <x-lifna::nav-item :href="route('teams.create')" icon="lucide:plus" :active="request()->routeIs('teams.create')">New team</x-lifna::nav-item>
                        <x-lifna::nav-item :href="route('settings.index')" icon="lucide:settings">Settings</x-lifna::nav-item>
                    </nav>
                    <x-slot:footer class="!block !p-0">
                        @include('components.layouts.partials.account')
                    </x-slot:footer>
                </x-lifna::app-sidebar>
            @else
            <x-lifna::app-sidebar id="sidebar" label="Tasks" width="lg" collapsible persist="pilot-sidebar">
                <x-slot:header>
                    {{-- Landmarks, so screen reader users can jump to the task tools, the workspace links and the account controls. --}}
                    <section aria-label="Task list tools" class="contents">
                    <div class="flex items-center gap-2" data-sidebar-tools>
                        @if ($canStartTask)
                            <x-lifna::button :href="route('tasks.new')" icon="lucide:plus" size="sm" class="min-w-0 flex-1" data-new-task><span data-sidebar-label>New task</span></x-lifna::button>
                        @else
                            <p class="min-w-0 flex-1 truncate px-1 text-sm font-semibold text-fg" data-sidebar-label>Tasks</p>
                        @endif
                        <x-lifna::nav-toggle for="sidebar" action="collapse" />
                    </div>
                    <form method="GET" action="{{ route('tasks.index') }}" role="search" aria-label="Search tasks" class="relative" data-sidebar-hide data-sidebar-search>
                        {{-- Typing narrows the list below (sidebar-search.js). Enter, or no scripts, searches every task instead. --}}
                        <input type="hidden" name="scope" value="{{ \App\Services\Tasks\TaskWorkspace::ALL }}">
                        <x-lifna::search-input name="q" label="Search tasks" autocomplete="off" />
                        <button type="button" hidden data-sidebar-search-clear class="absolute inset-y-0 right-0 flex w-11 items-center justify-center rounded-control text-fg-muted hover:text-fg lg:w-9">
                            <iconify-icon icon="lucide:x" class="text-base" aria-hidden="true"></iconify-icon>
                            <span class="sr-only">Clear search</span>
                        </button>
                    </form>
                    {{-- The list and the repository filter share one row; a chosen repository adds a line that says so and clears it. --}}
                    <div class="flex items-center gap-2" data-sidebar-hide data-sidebar-filters>
                        {{-- Both are lifna-ui's field-trigger, so they share one box with each other and with Search in the header. --}}
                        <x-lifna::dropdown id="task-scope" class="min-w-0 flex-1" data-task-scope>
                            <x-slot:trigger>
                                <x-lifna::field-trigger id="task-scope-button" data-lifna-menu-button aria-haspopup="menu" aria-expanded="false" aria-controls="task-scope-menu">
                                    <x-slot:leading><iconify-icon icon="lucide:list-filter" class="text-base"></iconify-icon></x-slot:leading>
                                    {{ \App\Services\Tasks\TaskWorkspace::SCOPES[$taskScope] ?? \App\Services\Tasks\TaskWorkspace::SCOPES[\App\Services\Tasks\TaskWorkspace::MINE] }}
                                    <x-slot:trailing><iconify-icon icon="lucide:chevrons-up-down" class="text-sm"></iconify-icon></x-slot:trailing>
                                    <x-slot:after><span class="sr-only">, choose which tasks to show</span></x-slot:after>
                                </x-lifna::field-trigger>
                            </x-slot:trigger>
                            @foreach (\App\Services\Tasks\TaskWorkspace::SCOPES as $key => $label)
                                <x-lifna::dropdown-item :href="url()->current().'?'.http_build_query(['scope' => $key])" :checked="$taskScope === $key">{{ $label }}</x-lifna::dropdown-item>
                            @endforeach
                        </x-lifna::dropdown>
                        @if ($sidebarRepositories->count() > 1)
                            @php($repoUrl = fn ($id) => url()->current().'?'.http_build_query(['scope' => $taskScope, 'repo' => $id]))
                            @php($repoLabel = 'Repository: '.($sidebarRepository?->full_name ?? 'every repository'))
                            <x-lifna::dropdown id="task-repository" align="right" width="lg" class="flex-shrink-0" data-task-repository>
                                <x-slot:trigger>
                                    <x-lifna::field-trigger id="task-repository-button" class="w-11 justify-center lg:w-9 [&_[data-sidebar-label]]:hidden" :aria-label="$repoLabel" :title="$repoLabel" data-lifna-menu-button aria-haspopup="menu" aria-expanded="false" aria-controls="task-repository-menu">
                                        <x-slot:leading><iconify-icon icon="lucide:folder-git-2" class="text-base"></iconify-icon></x-slot:leading>
                                    </x-lifna::field-trigger>
                                </x-slot:trigger>
                                <x-lifna::dropdown-item :href="$repoUrl('')" :checked="! $sidebarRepository">Every repository</x-lifna::dropdown-item>
                                <x-lifna::dropdown-separator />
                                @foreach ($sidebarRepositories as $option)
                                    <x-lifna::dropdown-item :href="$repoUrl($option->id)" :checked="(bool) $sidebarRepository?->is($option)" class="font-mono text-xs">{{ $option->full_name }}</x-lifna::dropdown-item>
                                @endforeach
                            </x-lifna::dropdown>
                        @endif
                    </div>
                    @if ($sidebarRepository)
                        <p class="-mt-1 flex items-center gap-1.5 px-1 text-xs text-fg-muted" data-sidebar-hide data-repository-filtered>
                            <span class="min-w-0 flex-1 truncate">Only <span class="font-mono text-fg">{{ $sidebarRepository->full_name }}</span></span>
                            <a href="{{ $repoUrl('') }}" class="flex-shrink-0 rounded-control px-1.5 py-0.5 font-medium hover:bg-subtle hover:text-fg">Clear<span class="sr-only"> repository filter</span></a>
                        </p>
                    @endif
                    </section>
                </x-slot:header>

                {{-- The rail can't show task names, so it gives one way back to the list, marked when something needs this person. --}}
                <div data-sidebar-rail-only>
                    <x-lifna::nav-item :href="route('tasks.index', ['scope' => $taskScope])" icon="lucide:inbox" :data-rail-alert="$sidebar['needsYou'] ? 'true' : null" data-rail-tasks>
                        {{ \App\Services\Tasks\TaskWorkspace::SCOPES[$taskScope] ?? 'My tasks' }}@if ($sidebar['needsYou']): {{ $sidebar['needsYou'] }} {{ $sidebar['needsYou'] === 1 ? 'needs' : 'need' }} you @endif
                    </x-lifna::nav-item>
                </div>
                <div data-sidebar-tasks data-sidebar-hide>
                    <p role="status" class="sr-only px-2.5 py-3 text-sm text-fg-muted" data-sidebar-search-status></p>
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
                        <a href="{{ route('tasks.index', array_filter(['scope' => $taskScope, 'repository' => $sidebarRepository?->id])) }}" data-sidebar-hide data-sidebar-more class="mt-1 block rounded-control px-2.5 py-1.5 text-xs font-medium text-fg-muted hover:bg-subtle hover:text-fg">{{ $sidebar['more'] }} more</a>
                    @endif
                    <a href="{{ route('tasks.index', ['scope' => \App\Services\Tasks\TaskWorkspace::ALL]) }}" hidden data-sidebar-search-all class="mt-1 flex min-h-11 items-center break-words rounded-control px-2.5 py-1.5 text-xs font-medium text-fg-muted hover:bg-subtle hover:text-fg lg:min-h-9"><span class="min-w-0">Search all tasks for “<span data-query></span>”</span></a>
                </div>

                <x-slot:footer class="!block !p-0">
                    <nav aria-label="Workspace" class="space-y-px px-3 py-2" data-sidebar-secondary>
                        <x-lifna::nav-item :href="route('tasks.index', ['scope' => 'all'])" icon="lucide:list-checks" :active="request()->routeIs('tasks.index')">All tasks</x-lifna::nav-item>
                        @if (\App\Services\Monitoring\Monitoring::enabled())
                            <x-lifna::nav-item :href="route('monitoring.overview')" icon="lucide:activity" :active="request()->routeIs('monitoring.*')">Monitoring</x-lifna::nav-item>
                            <x-lifna::nav-item :href="route('testing.overview')" icon="lucide:flask-conical" :active="request()->routeIs('testing.*')">Testing</x-lifna::nav-item>
                        @endif
                        <x-lifna::nav-item :href="route('settings.workflows')" icon="lucide:workflow" :active="request()->routeIs('settings.workflows*')">Workflows</x-lifna::nav-item>
                        <x-lifna::nav-item :href="route('repositories.index')" icon="lucide:folder-git-2" :active="request()->routeIs('repositories.*', 'projects.*') && ! $currentTask && ! request()->routeIs('projects.tasks.*')">Repositories</x-lifna::nav-item>
                        <x-lifna::nav-item :href="route('settings.index')" icon="lucide:settings" :active="request()->routeIs('members.*', 'settings.*', 'reports.*') && ! request()->routeIs('settings.workflows*')">Settings</x-lifna::nav-item>
                        @if ($me->isSuperAdmin())
                            <x-lifna::nav-item :href="route('admin.overview')" icon="lucide:shield-check" :active="request()->routeIs('admin.*')">Super admin</x-lifna::nav-item>
                        @endif
                    </nav>
                    @include('components.layouts.partials.account')
                </x-slot:footer>
            </x-lifna::app-sidebar>
            @endif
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
    <x-notification-sync />
</body>
</html>
