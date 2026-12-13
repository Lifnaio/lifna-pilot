@props(['project', 'size' => 'md'])

@php
    $sources = [
        ['label' => 'All tickets', 'hint' => 'Jira and GitHub in one list', 'icon' => 'lucide:inbox', 'url' => route('projects.tickets', $project)],
        ['label' => 'GitHub issue', 'hint' => 'From a linked repository', 'icon' => 'lucide:github', 'url' => route('projects.issues.index', $project)],
    ];
    if ($project->organisation->hasJiraSite()) {
        $sources[] = ['label' => 'Jira ticket', 'hint' => $project->organisation->jira_site_name, 'icon' => 'lucide:ticket', 'url' => route('projects.jira.index', $project)];
    }
@endphp

<div class="relative" data-menu data-pick-up-menu>
    <x-lifna::button type="button" variant="secondary" :size="$size" icon="lucide:hand" icon-right="lucide:chevron-down"
        data-menu-toggle aria-haspopup="menu" aria-expanded="false">Pick up</x-lifna::button>
    <div data-menu-panel role="menu" class="absolute right-0 top-[calc(100%+0.375rem)] z-30 hidden w-60 rounded-xl border border-slate-200 bg-white p-1.5 text-left shadow-xl shadow-slate-900/10">
        @foreach ($sources as $source)
            <a href="{{ $source['url'] }}" role="menuitem" class="flex items-start gap-3 rounded-lg px-3 py-2 hover:bg-slate-50">
                <iconify-icon icon="{{ $source['icon'] }}" class="mt-0.5 text-base text-slate-500"></iconify-icon>
                <span class="min-w-0">
                    <span class="block text-sm font-medium text-slate-800">{{ $source['label'] }}</span>
                    <span class="block truncate text-xs text-slate-500">{{ $source['hint'] }}</span>
                </span>
            </a>
        @endforeach
    </div>
</div>
