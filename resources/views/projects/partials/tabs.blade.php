@php
    $tabs = [['key' => 'overview', 'label' => 'Overview', 'icon' => 'lucide:layout-list', 'url' => route('projects.show', $project)]];
    if ($canCreateTask) {
        $tabs[] = ['key' => 'tickets', 'label' => 'Tickets', 'icon' => 'lucide:inbox', 'url' => route('projects.tickets', $project)];
    }
    $tabs[] = ['key' => 'repositories', 'label' => 'Repositories', 'icon' => 'lucide:git-branch', 'url' => route('projects.repositories.index', $project)];
    if (auth()->user()?->can('update', $project)) {
        $tabs[] = ['key' => 'settings', 'label' => 'Settings', 'icon' => 'lucide:settings', 'url' => route('projects.settings', $project)];
    }
@endphp

@if (count($tabs) > 1)
    <nav class="-mt-2 mb-6 flex gap-1 border-b border-slate-200" aria-label="Project sections" data-project-tabs>
        @foreach ($tabs as $tab)
            <a href="{{ $tab['url'] }}" @if ($tab['key'] === $current) aria-current="page" @endif
                @class([
                    '-mb-px inline-flex items-center gap-2 border-b-2 px-3 py-2.5 text-sm font-medium',
                    'border-purple-700 text-purple-800' => $tab['key'] === $current,
                    'border-transparent text-slate-500 hover:border-slate-300 hover:text-slate-800' => $tab['key'] !== $current,
                ])>
                <iconify-icon icon="{{ $tab['icon'] }}"></iconify-icon>{{ $tab['label'] }}
            </a>
        @endforeach
    </nav>
@endif
