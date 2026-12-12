<x-layouts.app title="Dashboard">
    <x-lifna::page-header title="Dashboard" :subtitle="$organisation?->name" />

    <x-lifna::card title="Recent projects" padding="p-0">
        @forelse ($projects as $project)
            <a href="{{ route('projects.show', $project) }}" class="flex items-center gap-3 border-t border-slate-100 px-6 py-3 first:border-t-0 hover:bg-slate-50">
                <iconify-icon icon="lucide:folder-git-2" class="text-slate-400"></iconify-icon>
                <span class="flex-1 text-sm font-medium text-slate-800">{{ $project->name }}</span>
                <iconify-icon icon="lucide:chevron-right" class="text-slate-300"></iconify-icon>
            </a>
        @empty
            <x-lifna::empty-state
                icon="lucide:rocket"
                title="Create your first project"
                description="A project groups the repositories and tasks you'll hand to Pilot. You approve every plan and pull request.">
                @if ($canCreate)
                    <x-slot:action>
                        <x-lifna::button :href="route('projects.create')" icon="lucide:plus">New project</x-lifna::button>
                    </x-slot:action>
                @endif
            </x-lifna::empty-state>
        @endforelse
    </x-lifna::card>
</x-layouts.app>
