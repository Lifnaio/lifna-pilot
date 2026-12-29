@props(['repository', 'project', 'tab', 'title' => null, 'tasks' => null])
{{-- One repository's pages behind one set of tabs. Pass tasks when the page has already counted them. --}}
@php
    $user = auth()->user();
    $canCreateTask = $user->can('createTask', $project);
    $tasks ??= app(\App\Services\Tasks\TaskWorkspace::class)->openOn($user, $repository);
    $vulnerabilities = $repository->relationLoaded('vulnerabilities') ? $repository->vulnerabilities->count() : $repository->vulnerabilities()->open()->count();
    $problems = $vulnerabilities + ($repository->watch_site ? ($repository->relationLoaded('siteFindings') ? $repository->siteFindings->count() : $repository->siteFindings()->open()->count()) : 0);
    $tabs = array_filter([
        'overview' => ['Overview', route('projects.repositories.show', [$project, $repository]), null, ''],
        'tasks' => ['Tasks', route('projects.repositories.tasks', [$project, $repository]), $tasks, trans_choice(':count open task|:count open tasks', $tasks)],
        'health' => ['Health', route('projects.repositories.health', [$project, $repository]), $problems ?: null, trans_choice(':count open problem|:count open problems', $problems)],
        'notes' => ['Notes', route('projects.repositories.notes', [$project, $repository]), null, ''],
        'settings' => $user->can('update', $project) ? ['Settings', route('projects.repositories.settings', [$project, $repository]), null, ''] : null,
    ]);
@endphp
<x-layouts.app :title="($title ? $title.' · ' : '').$repository->full_name">
    <x-lifna::page-header :title="$repository->full_name" :breadcrumbs="[['label' => 'Repositories', 'url' => route('repositories.index')], ['label' => $repository->shortName()]]">
        <x-slot:actions>
            @if ($canCreateTask)
                <x-lifna::button size="sm" icon="lucide:plus" :href="route('tasks.create', ['repository' => $repository->id])">New task here</x-lifna::button>
            @endif
            <x-lifna::dropdown id="repository-more" icon="lucide:ellipsis" :ariaLabel="'More for '.$repository->shortName()" size="sm" align="right">
                @if ($canCreateTask)
                    <x-lifna::dropdown-item :href="route('tasks.new', ['repository' => $repository->id, 'connect' => 1])" icon="lucide:ticket">Pick up a ticket</x-lifna::dropdown-item>
                @endif
                <x-lifna::dropdown-item :href="$repository->webUrl()" icon="lucide:external-link" target="_blank" rel="noopener noreferrer">Open on {{ $repository->providerName() }}</x-lifna::dropdown-item>
            </x-lifna::dropdown>
        </x-slot:actions>
    </x-lifna::page-header>
    <x-lifna::tabs label="Repository" class="mb-6" data-repository-tabs>
        @foreach ($tabs as $key => [$label, $url, $count, $countLabel])
            <x-lifna::tab :href="$url" :active="$tab === $key" :count="$count" :countLabel="$countLabel">{{ $label }}</x-lifna::tab>
        @endforeach
    </x-lifna::tabs>

    {{ $slot }}
</x-layouts.app>
