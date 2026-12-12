<x-layouts.app title="Projects">
    <x-lifna::page-header title="Projects" :subtitle="$organisation->name">
        @if ($canCreate && $projects->isNotEmpty())
            <x-slot:actions>
                <x-lifna::button :href="route('projects.create')" icon="lucide:plus">New project</x-lifna::button>
            </x-slot:actions>
        @endif
    </x-lifna::page-header>

    <x-lifna::card padding="p-0">
        @forelse ($projects as $project)
            <a href="{{ route('projects.show', $project) }}" class="flex items-center gap-4 border-t border-slate-100 px-6 py-4 first:border-t-0 hover:bg-slate-50">
                <div class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg bg-purple-50">
                    <iconify-icon icon="lucide:folder-git-2" class="text-purple-700"></iconify-icon>
                </div>
                <div class="min-w-0 flex-1">
                    <p class="truncate text-sm font-semibold text-slate-900">{{ $project->name }}</p>
                    @if ($project->description)
                        <p class="truncate text-sm text-slate-500">{{ $project->description }}</p>
                    @endif
                </div>
                <iconify-icon icon="lucide:chevron-right" class="text-slate-300"></iconify-icon>
            </a>
        @empty
            <x-lifna::empty-state
                icon="lucide:folder-plus"
                title="No projects yet"
                :description="$canCreate
                    ? 'Create a project, then connect a repository so Pilot can start on tasks.'
                    : 'Ask an owner or admin of this organisation to create one.'">
                @if ($canCreate)
                    <x-slot:action>
                        <x-lifna::button :href="route('projects.create')" icon="lucide:plus">New project</x-lifna::button>
                    </x-slot:action>
                @endif
            </x-lifna::empty-state>
        @endforelse
    </x-lifna::card>
</x-layouts.app>
