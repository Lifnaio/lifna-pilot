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
    <nav class="-mt-2 mb-6 flex gap-1 overflow-x-auto border-b border-line" aria-label="Group sections" data-project-tabs>
        @foreach ($tabs as $tab)
            <a href="{{ $tab['url'] }}" @if ($tab['key'] === $current) aria-current="page" @endif
                @class([
                    '-mb-px inline-flex flex-shrink-0 items-center gap-2 whitespace-nowrap border-b-2 px-3 py-2.5 text-sm font-medium',
                    'border-fg text-fg' => $tab['key'] === $current,
                    'border-transparent text-fg-muted hover:border-line-strong hover:text-fg' => $tab['key'] !== $current,
                ])>
                <iconify-icon icon="{{ $tab['icon'] }}"></iconify-icon>{{ $tab['label'] }}
            </a>
        @endforeach
    </nav>
@endif
