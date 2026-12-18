<x-lifna::card title="Projects" padding="p-0">
    @foreach ($dashboard['projects'] as $project)
        <a href="{{ route('projects.show', $project) }}" class="flex items-center gap-3 border-t border-slate-100 px-5 py-3 first:border-t-0 hover:bg-slate-50">
            <iconify-icon icon="lucide:folder-git-2" class="text-slate-400"></iconify-icon>
            <span class="flex-1 truncate text-sm font-medium text-slate-800">{{ $project->name }}</span>
            <iconify-icon icon="lucide:chevron-right" class="text-slate-300"></iconify-icon>
        </a>
    @endforeach
</x-lifna::card>
