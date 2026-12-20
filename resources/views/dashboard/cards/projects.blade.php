<x-lifna::card :level="2" title="Repository groups" padding="p-0">
    @foreach ($dashboard['projects'] as $project)
        <a href="{{ route('projects.show', $project) }}" class="flex items-center gap-3 border-t border-line px-5 py-3 first:border-t-0 hover:bg-subtle">
            <iconify-icon icon="lucide:folder-git-2" class="text-fg-subtle"></iconify-icon>
            <span class="flex-1 truncate text-sm font-medium text-fg">{{ $project->name }}</span>
            <iconify-icon icon="lucide:chevron-right" class="text-fg-subtle"></iconify-icon>
        </a>
    @endforeach
</x-lifna::card>
