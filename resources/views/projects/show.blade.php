<x-layouts.app :title="$project->name">
    <x-lifna::page-header :title="$project->name" :subtitle="$project->description" icon="lucide:folder-git-2"
        :breadcrumbs="[['label' => 'Projects', 'url' => route('projects.index')], ['label' => $project->name]]" />

    @include('projects.partials.tabs', ['current' => 'overview'])

    <div class="grid gap-6 lg:grid-cols-2">
        <x-lifna::card title="Repositories" padding="p-0">
            @if ($canUpdate && $repositories->isNotEmpty())
                <x-slot:actions>
                    <x-lifna::button variant="secondary" size="sm" icon="lucide:plus" :href="route('projects.repositories.create', $project)">Add</x-lifna::button>
                </x-slot:actions>
            @endif

            @forelse ($repositories as $repository)
                <div class="flex items-center gap-3 border-t border-slate-100 px-6 py-3 first:border-t-0">
                    <iconify-icon icon="{{ $repository->isGitLab() ? 'lucide:gitlab' : 'lucide:github' }}" class="text-slate-500" title="{{ $repository->providerName() }}"></iconify-icon>
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-sm font-medium text-slate-800">{{ $repository->full_name }}</p>
                        <p class="text-xs text-slate-500">@if ($repository->isGitLab()){{ $repository->gitlab_host }} · @endif{{ $repository->pullRequestBase() }} · {{ $repository->private ? 'Private' : 'Public' }}@if ($repository->branch_pattern) · branches <code>{{ $repository->branch_pattern }}</code>@endif</p>
                        @if ($repository->isGitLab() && ! $repository->gitlab_connection_id)
                            <p class="text-xs text-amber-700">Pilot can't read this repository: the GitLab token that linked it was removed. Remove it and add it again with your own token.</p>
                        @endif
                    </div>
                    <a href="{{ route('projects.repositories.notes', [$project, $repository]) }}" class="rounded-md p-1.5 text-slate-400 hover:bg-slate-100 hover:text-purple-700" title="Repository notes" aria-label="Notes for {{ $repository->full_name }}">
                        <iconify-icon icon="lucide:notebook-pen"></iconify-icon>
                    </a>
                    @if ($canUpdate)
                        <a href="{{ route('projects.repositories.settings', [$project, $repository]) }}" class="rounded-md p-1.5 text-slate-400 hover:bg-slate-100 hover:text-purple-700" title="Repository settings" aria-label="Settings for {{ $repository->full_name }}">
                            <iconify-icon icon="lucide:settings-2"></iconify-icon>
                        </a>
                        <form method="POST" action="{{ route('projects.repositories.destroy', [$project, $repository]) }}">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="rounded-md p-1.5 text-slate-400 hover:bg-slate-100 hover:text-red-600" title="Remove from project" aria-label="Remove {{ $repository->full_name }} from project">
                                <iconify-icon icon="lucide:x"></iconify-icon>
                            </button>
                        </form>
                    @endif
                </div>
            @empty
                <x-lifna::empty-state
                    icon="lucide:git-branch"
                    title="No repositories yet"
                    :description="$canUpdate
                        ? 'Add a GitHub or GitLab repository so Pilot can work on it. Pilot only sees repositories you choose.'
                        : 'An owner or admin can add repositories to this project.'">
                    @if ($canUpdate)
                        <x-slot:action>
                            <x-lifna::button icon="lucide:plus" :href="route('projects.repositories.create', $project)">Add repository</x-lifna::button>
                        </x-slot:action>
                    @endif
                </x-lifna::empty-state>
            @endforelse
        </x-lifna::card>

        {{-- overflow-visible lets the Pick up menu open past the card edge. --}}
        <x-lifna::card :title="$archived ? 'Archived tasks' : 'Tasks'" padding="p-0" class="overflow-visible" data-task-list="{{ $archived ? 'archived' : 'open' }}">
            @if ($archived)
                <x-slot:actions>
                    <x-lifna::button size="sm" variant="ghost" icon="lucide:arrow-left" :href="route('projects.show', $project)">Back to tasks</x-lifna::button>
                </x-slot:actions>
            @elseif (($canCreateTask && $tasks->isNotEmpty()) || $archivedCount > 0)
                <x-slot:actions>
                    @if ($archivedCount > 0)
                        <x-lifna::button size="sm" variant="ghost" icon="lucide:archive" :href="route('projects.show', [$project, 'archived' => 1])" data-archived-link>Archived ({{ $archivedCount }})</x-lifna::button>
                    @endif
                    @if ($canCreateTask && $tasks->isNotEmpty())
                        @if ($repositories->isNotEmpty())
                            <x-pick-up-menu :project="$project" size="sm" />
                        @endif
                        <x-lifna::button size="sm" icon="lucide:plus" :href="route('projects.tasks.create', $project)">New task</x-lifna::button>
                    @endif
                </x-slot:actions>
            @endif

            @forelse ($tasks as $task)
                <a href="{{ route('projects.tasks.show', [$project, $task]) }}" class="flex items-center gap-3 border-t border-slate-100 px-6 py-3 first:border-t-0 hover:bg-slate-50">
                    <iconify-icon icon="{{ in_array($task->source, [\App\Models\Task::SOURCE_GITHUB_ISSUE, \App\Models\Task::SOURCE_GITLAB_ISSUE], true) ? 'lucide:circle-dot' : 'lucide:message-square-text' }}" class="text-slate-400"></iconify-icon>
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-sm font-medium text-slate-800">{{ $task->title }}</p>
                        <p class="text-xs text-slate-500">{{ $task->creator?->name ?? 'A former member' }}@if ($task->shared_with_count) · <span class="inline-flex items-center gap-0.5" data-shared-task><iconify-icon icon="lucide:users"></iconify-icon> shared with {{ trans_choice('{1} 1 other|[2,*] :count others', $task->shared_with_count) }}</span>@endif · updated {{ $task->updated_at->diffForHumans() }}</p>
                    </div>
                    <x-lifna::badge :tone="$task->statusTone()">{{ $task->statusLabel() }}</x-lifna::badge>
                </a>
            @empty
                @if ($archived)
                    <x-lifna::empty-state icon="lucide:archive" title="No archived tasks" description="Archive a task from its page to tidy it out of this list. You can restore it at any time." />
                @else
                    <x-lifna::empty-state
                        icon="lucide:list-checks"
                        :title="$archivedCount > 0 ? 'No open tasks' : 'No tasks yet'"
                        :description="$canCreateTask
                            ? 'Describe a change and chat with the agent about it. You approve the plan before any code is written.'
                            : 'Owners, admins and developers can start tasks.'">
                        @if ($canCreateTask)
                            <x-slot:action>
                                <div class="flex flex-wrap justify-center gap-2">
                                    <x-lifna::button icon="lucide:plus" :href="route('projects.tasks.create', $project)">New task</x-lifna::button>
                                    @if ($repositories->isNotEmpty())
                                        <x-pick-up-menu :project="$project" />
                                    @endif
                                </div>
                            </x-slot:action>
                        @endif
                    </x-lifna::empty-state>
                @endif
            @endforelse
        </x-lifna::card>
    </div>

    @foreach ($repositories->where('watch_site', true) as $repository)
        <x-lifna::card class="mt-6" :title="'Live site · '.($repository->hosting_site_name ?: $repository->full_name)" data-site-findings
            :subtitle="$repository->watch_checked_at ? 'Checked '.$repository->watch_checked_at->diffForHumans().' · every 15 minutes' : 'Waiting for the first check.'">
            @if ($canCreateTask)
                <x-slot:actions>
                    <form method="POST" action="{{ route('projects.repositories.watch.check', [$project, $repository]) }}">
                        @csrf
                        <x-lifna::button variant="secondary" size="sm" icon="lucide:activity">Check now</x-lifna::button>
                    </form>
                </x-slot:actions>
            @endif

            @if ($repository->watch_error)
                <p class="mb-3 text-sm text-red-700">{{ $repository->watch_error }}</p>
            @endif

            @if ($repository->siteFindings->isEmpty())
                <p class="text-sm text-emerald-700">No problems on the live site right now.</p>
            @else
                <ul class="-my-2 divide-y divide-slate-100">
                    @foreach ($repository->siteFindings as $finding)
                        <li class="flex flex-wrap items-start gap-3 py-3">
                            <iconify-icon icon="lucide:triangle-alert" class="mt-0.5 text-lg text-amber-500"></iconify-icon>
                            <div class="min-w-0 flex-1">
                                <p class="text-sm font-medium text-slate-900">{{ $finding->title }}</p>
                                <p class="text-sm text-slate-500">{{ $finding->summary }}</p>
                                <p class="mt-1 text-xs text-slate-400">Since {{ $finding->opened_at->diffForHumans() }} on {{ $finding->environment }}</p>
                            </div>
                            @if ($canCreateTask)
                                <div class="flex items-center gap-1">
                                    @if ($finding->task_id)
                                        <x-lifna::button size="sm" variant="ghost" icon="lucide:arrow-right" :href="route('projects.tasks.show', [$project, $finding->task_id])">Open task</x-lifna::button>
                                    @else
                                        <form method="POST" action="{{ route('projects.findings.task', [$project, $finding]) }}">
                                            @csrf
                                            <x-lifna::button size="sm" variant="ghost" icon="lucide:sparkles">Start a task</x-lifna::button>
                                        </form>
                                    @endif
                                    <form method="POST" action="{{ route('projects.findings.dismiss', [$project, $finding]) }}">
                                        @csrf
                                        <x-lifna::button size="sm" variant="ghost" icon="lucide:x">Dismiss</x-lifna::button>
                                    </form>
                                </div>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-lifna::card>
    @endforeach

    @foreach ($repositories as $repository)
        @php($checks = collect($repository->health_report['checks'] ?? []))
        @php($gaps = $checks->where('status', '!=', \App\Services\Repositories\RepositoryHealthScanner::STATUS_PASS))
        <x-lifna::card class="mt-6" :title="'Repository health · '.$repository->full_name"
            :subtitle="$repository->scanned_at
                ? $checks->where('status', 'pass')->count().' of '.$checks->count().' checks pass · scanned '.$repository->scanned_at->diffForHumans()
                : 'Not scanned yet. Pilot checks the file list for good practice, at no Claude cost.'">
            @if ($canCreateTask)
                <x-slot:actions>
                    <form method="POST" action="{{ route('projects.repositories.scan', [$project, $repository]) }}">
                        @csrf
                        <x-lifna::button variant="secondary" size="sm" icon="lucide:scan-search">{{ $repository->scanned_at ? 'Rescan' : 'Scan now' }}</x-lifna::button>
                    </form>
                </x-slot:actions>
            @endif

            @if ($repository->scanned_at)
                @if ($gaps->isEmpty())
                    <p class="text-sm text-emerald-700">Everything Pilot checks for is in place.</p>
                @else
                    <ul class="-my-2 divide-y divide-slate-100">
                        @foreach ($gaps as $check)
                            @php($suggestion = \App\Services\Repositories\RepositoryHealthScanner::suggestion($check['key']))
                            @continue(! $suggestion)
                            <li class="flex flex-wrap items-start gap-3 py-3">
                                <iconify-icon icon="{{ $check['status'] === 'risk' ? 'lucide:shield-alert' : 'lucide:circle-dashed' }}" @class(['mt-0.5 text-lg', 'text-red-600' => $check['status'] === 'risk', 'text-amber-500' => $check['status'] !== 'risk'])></iconify-icon>
                                <div class="min-w-0 flex-1">
                                    <p class="text-sm font-medium text-slate-900">{{ $check['status'] === 'risk' ? 'A .env file is committed' : 'Missing: '.$suggestion['label'] }}</p>
                                    <p class="text-sm text-slate-500">{{ $suggestion['why'] }}</p>
                                </div>
                                @if ($canCreateTask)
                                    <form method="POST" action="{{ route('projects.repositories.suggestions.task', [$project, $repository, $check['key']]) }}">
                                        @csrf
                                        <x-lifna::button size="sm" variant="ghost" icon="lucide:sparkles">Create task</x-lifna::button>
                                    </form>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                    @if ($checks->where('status', 'pass')->isNotEmpty())
                        <p class="mt-4 text-xs text-slate-500">In place: {{ $checks->where('status', 'pass')->pluck('label')->implode(', ') }}.</p>
                    @endif
                @endif
            @endif
        </x-lifna::card>
    @endforeach
</x-layouts.app>
