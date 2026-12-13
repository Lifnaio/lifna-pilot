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
                        <p class="text-xs text-slate-500">{{ $repository->default_branch }} · {{ $repository->private ? 'Private' : 'Public' }}</p>
                    </div>
                    @if ($canUpdate)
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
                    <x-lifna::button size="sm" icon="lucide:plus" :href="route('projects.tasks.create', $project)">New task</x-lifna::button>
                </x-slot:actions>
            @endif

            @forelse ($tasks as $task)
                <a href="{{ route('projects.tasks.show', [$project, $task]) }}" class="flex items-center gap-3 border-t border-slate-100 px-6 py-3 first:border-t-0 hover:bg-slate-50">
                    <iconify-icon icon="lucide:message-square-text" class="text-slate-400"></iconify-icon>
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-sm font-medium text-slate-800">{{ $task->title }}</p>
                        <p class="text-xs text-slate-500">{{ $task->creator?->name ?? 'A former member' }} · updated {{ $task->updated_at->diffForHumans() }}</p>
                    </div>
                    <x-lifna::badge tone="purple">Planning</x-lifna::badge>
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
                            <x-lifna::button icon="lucide:plus" :href="route('projects.tasks.create', $project)">New task</x-lifna::button>
                        </x-slot:action>
                    @endif
                </x-lifna::empty-state>
            @endforelse
        </x-lifna::card>
    </div>
</x-layouts.app>
