<x-layouts.app title="Repository groups">
    <x-lifna::page-header title="Repository groups" :subtitle="$organisation->name">
        @if ($canCreate && $projects->isNotEmpty())
            <x-slot:actions>
                <x-lifna::button :href="route('projects.create')" icon="lucide:plus">New group</x-lifna::button>
            </x-slot:actions>
        @endif
    </x-lifna::page-header>

    <x-lifna::card padding="p-0">
        @forelse ($projects as $project)
            <a href="{{ route('projects.show', $project) }}" class="flex items-center gap-4 border-t border-line px-6 py-4 first:border-t-0 hover:bg-subtle">
                <div class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-control bg-accent-soft">
                    <iconify-icon icon="lucide:folder-git-2" class="text-fg-subtle"></iconify-icon>
                </div>
                <div class="min-w-0 flex-1">
                    <p class="truncate text-sm font-semibold text-fg">{{ $project->name }}</p>
                    @if ($project->description)
                        <p class="truncate text-sm text-fg-muted">{{ $project->description }}</p>
                    @endif
                </div>
                <iconify-icon icon="lucide:chevron-right" class="text-fg-subtle"></iconify-icon>
            </a>
        @empty
            <x-lifna::empty-state
                icon="lucide:folder-plus"
                title="No groups yet"
                :description="$canCreate
                    ? 'Create a group, then connect a repository so Pilot can start on tasks.'
                    : 'Ask an owner or admin of this organisation to create one.'">
                @if ($canCreate)
                    <x-slot:action>
                        <x-lifna::button :href="route('projects.create')" icon="lucide:plus">New group</x-lifna::button>
                    </x-slot:action>
                @endif
            </x-lifna::empty-state>
        @endforelse
    </x-lifna::card>
</x-layouts.app>
