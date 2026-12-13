<x-layouts.app :title="$project->name">
    <x-lifna::page-header :title="$project->name" :subtitle="$project->description" icon="lucide:folder-git-2"
        :breadcrumbs="[['label' => 'Projects', 'url' => route('projects.index')], ['label' => $project->name]]" />

    <div class="grid gap-6 lg:grid-cols-2">
        <x-lifna::card title="Repositories" padding="p-0">
            @if ($canUpdate && $repositories->isNotEmpty())
                <x-slot:actions>
                    <x-lifna::button variant="secondary" size="sm" icon="lucide:plus" :href="route('projects.repositories.create', $project)">Add</x-lifna::button>
                </x-slot:actions>
            @endif

            @forelse ($repositories as $repository)
                <div class="flex items-center gap-3 border-t border-slate-100 px-6 py-3 first:border-t-0">
                    <iconify-icon icon="lucide:github" class="text-slate-500"></iconify-icon>
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-sm font-medium text-slate-800">{{ $repository->full_name }}</p>
                        <p class="text-xs text-slate-500">{{ $repository->pullRequestBase() }} · {{ $repository->private ? 'Private' : 'Public' }}@if ($repository->branch_pattern) · branches <code>{{ $repository->branch_pattern }}</code>@endif</p>
                    </div>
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
                    icon="lucide:github"
                    title="No repositories yet"
                    :description="$canUpdate
                        ? 'Add a GitHub repository so Pilot can work on it. Pilot only sees repositories you choose.'
                        : 'An owner or admin can add GitHub repositories to this project.'">
                    @if ($canUpdate)
                        <x-slot:action>
                            <x-lifna::button icon="lucide:plus" :href="route('projects.repositories.create', $project)">Add repository</x-lifna::button>
                        </x-slot:action>
                    @endif
                </x-lifna::empty-state>
            @endforelse
        </x-lifna::card>

        <x-lifna::card title="Tasks" padding="p-0">
            @if ($canCreateTask && $tasks->isNotEmpty())
                <x-slot:actions>
                    @if ($repositories->isNotEmpty())
                        <x-lifna::button variant="secondary" size="sm" icon="lucide:github" :href="route('projects.issues.index', $project)">Import issue</x-lifna::button>
                        @if ($project->organisation->hasJiraSite())
                            <x-lifna::button variant="secondary" size="sm" icon="lucide:ticket" :href="route('projects.jira.index', $project)">Import from Jira</x-lifna::button>
                        @endif
                    @endif
                    <x-lifna::button size="sm" icon="lucide:plus" :href="route('projects.tasks.create', $project)">New task</x-lifna::button>
                </x-slot:actions>
            @endif

            @forelse ($tasks as $task)
                <a href="{{ route('projects.tasks.show', [$project, $task]) }}" class="flex items-center gap-3 border-t border-slate-100 px-6 py-3 first:border-t-0 hover:bg-slate-50">
                    <iconify-icon icon="{{ $task->source === \App\Models\Task::SOURCE_GITHUB_ISSUE ? 'lucide:circle-dot' : 'lucide:message-square-text' }}" class="text-slate-400"></iconify-icon>
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-sm font-medium text-slate-800">{{ $task->title }}</p>
                        <p class="text-xs text-slate-500">{{ $task->creator?->name ?? 'A former member' }} · updated {{ $task->updated_at->diffForHumans() }}</p>
                    </div>
                    <x-lifna::badge :tone="$task->statusTone()">{{ $task->statusLabel() }}</x-lifna::badge>
                </a>
            @empty
                <x-lifna::empty-state
                    icon="lucide:list-checks"
                    title="No tasks yet"
                    :description="$canCreateTask
                        ? 'Describe a change and chat with the agent about it. You approve the plan before any code is written.'
                        : 'Owners, admins and developers can start tasks.'">
                    @if ($canCreateTask)
                        <x-slot:action>
                            <div class="flex flex-wrap justify-center gap-2">
                                <x-lifna::button icon="lucide:plus" :href="route('projects.tasks.create', $project)">New task</x-lifna::button>
                                @if ($repositories->isNotEmpty())
                                    <x-lifna::button variant="secondary" icon="lucide:github" :href="route('projects.issues.index', $project)">Import a GitHub issue</x-lifna::button>
                                    @if ($project->organisation->hasJiraSite())
                                        <x-lifna::button variant="secondary" icon="lucide:ticket" :href="route('projects.jira.index', $project)">Import from Jira</x-lifna::button>
                                    @endif
                                @endif
                            </div>
                        </x-slot:action>
                    @endif
                </x-lifna::empty-state>
            @endforelse
        </x-lifna::card>
    </div>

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
