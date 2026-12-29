@if ($tasks['items']->isNotEmpty())
    <x-search.group id="search-tasks" title="Tasks">
        @foreach ($tasks['items'] as $item)
            <x-search.option :id="'search-task-'.$item['task']->id" :href="route('projects.tasks.show', [$item['task']->project_id, $item['task']])" :icon="$item['state']['icon']"
                :hint="$item['task']->ticketRef()" :detail="$item['task']->archived_at ? $item['state']['label'].' · archived' : $item['state']['label']">{{ $item['task']->title }}</x-search.option>
        @endforeach
        @if ($tasks['more'])
            <x-search.option id="search-tasks-more" :href="route('tasks.index', ['scope' => 'all', 'q' => $term])" icon="lucide:list-checks">See every task that matches “{{ $term }}”</x-search.option>
        @endif
    </x-search.group>
@endif
<div data-search-tickets-slot class="contents"></div>
@if ($repositories->isNotEmpty())
    <x-search.group id="search-repositories" title="Repositories">
        @foreach ($repositories as $repository)
            <x-search.option :id="'search-repository-'.$repository->id" :href="route('projects.repositories.index', ['project' => $repository->project_id, 'repository' => $repository->id])" icon="lucide:folder-git-2">{{ $repository->full_name }}</x-search.option>
        @endforeach
    </x-search.group>
@endif
@if ($settings->isNotEmpty())
    <x-search.group id="search-settings" title="Settings">
        @foreach ($settings as $page)
            <x-search.option :id="'search-setting-'.$page['key']" :href="$page['url']" :icon="$page['icon']">{{ $page['label'] }}</x-search.option>
        @endforeach
    </x-search.group>
@endif
