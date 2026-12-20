<x-layouts.app :title="$project->name">
    <x-lifna::page-header :title="$project->name" :subtitle="$project->description" icon="lucide:folder-git-2"
        :breadcrumbs="[['label' => 'Repositories', 'url' => route('repositories.index')], ['label' => $project->name]]">
        @if ($canCreateTask && ! $archived)
            <x-slot:actions>
                <x-lifna::button icon="lucide:plus" :href="route('projects.tasks.create', $project)">New task</x-lifna::button>
            </x-slot:actions>
        @endif
    </x-lifna::page-header>

    @include('projects.partials.tabs', ['current' => 'overview'])

    <div class="space-y-6">
        @unless ($archived)
            <x-lifna::card :level="2" title="Your tasks" subtitle="Tasks you started, picked up or were added to that aren't finished yet." padding="p-0" data-your-tasks>
                @forelse ($yourTasks as $item)
                    @php($task = $item['task'])
                    <a href="{{ route('projects.tasks.show', [$project, $task]) }}" class="flex items-center gap-3 border-t border-line px-6 py-3 first:border-t-0 hover:bg-subtle" data-your-task="{{ $task->id }}">
                        <span @class(['flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-full',
                            'bg-warning-soft text-warning-fg' => $item['mine'],
                            'bg-subtle text-fg-subtle' => ! $item['mine']])>
                            <iconify-icon icon="{{ $item['state']['icon'] }}" @class(['text-base', 'animate-spin text-fg-subtle' => $item['state']['icon'] === 'lucide:loader-circle'])></iconify-icon>
                        </span>
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-medium text-fg">{{ $task->title }}</p>
                            <p class="text-xs text-fg-muted"><span @class(['font-medium text-warning-fg' => $item['mine']])>{{ $item['state']['label'] }}</span>@if ($task->shared_with_count) · <span class="inline-flex items-center gap-0.5" data-shared-task><iconify-icon icon="lucide:users"></iconify-icon> shared with {{ trans_choice('{1} 1 other|[2,*] :count others', $task->shared_with_count) }}</span>@endif · updated {{ $task->updated_at->diffForHumans() }}</p>
                        </div>
                        <iconify-icon icon="lucide:chevron-right" class="text-fg-subtle"></iconify-icon>
                    </a>
                @empty
                    <p class="px-6 pb-5 text-sm text-fg-muted">
                        You aren't working on anything here right now.
                        @if ($canCreateTask)
                            Pick up a ticket below or <a href="{{ route('projects.tasks.create', $project) }}" class="font-medium text-accent-fg hover:underline">write a task</a>.
                        @endif
                    </p>
                @endforelse
            </x-lifna::card>

            @if ($canCreateTask)
                <x-lifna::card :level="2" title="Pick up next" subtitle="Tickets assigned to you in Jira, GitHub and GitLab that nobody has picked up yet." padding="p-0" data-pick-up-next>
                    <x-slot:actions>
                        <x-lifna::button size="sm" variant="ghost" icon-right="lucide:arrow-right" :href="route('projects.tickets', $project)">All tickets</x-lifna::button>
                    </x-slot:actions>
                    @if ($hasRepositories)
                        <div data-lazy-fragment="{{ route('projects.tickets.next', $project) }}" data-lazy-error="Your tickets could not be loaded. Try the Tickets tab.">
                            <p class="flex items-center gap-2 px-6 pb-5 text-sm text-fg-muted" data-lazy-loading>
                                <iconify-icon icon="lucide:loader-circle" class="animate-spin"></iconify-icon> Looking for your tickets…
                            </p>
                        </div>
                    @else
                        <p class="px-6 pb-5 text-sm text-fg-muted">
                            Add a repository on the <a href="{{ route('projects.repositories.index', $project) }}" class="font-medium text-accent-fg hover:underline">Repositories tab</a> to see tickets you can pick up.
                        </p>
                    @endif
                </x-lifna::card>
            @endif
        @endunless

        <x-lifna::card :level="2" :title="$archived ? 'Archived tasks' : 'Everything else in this group'" padding="p-0" data-task-list="{{ $archived ? 'archived' : 'open' }}">
            @if ($archived || $archivedCount > 0)
                <x-slot:actions>
                    @if ($archived)
                        <x-lifna::button size="sm" variant="ghost" icon="lucide:arrow-left" :href="route('projects.show', $project)">Back to tasks</x-lifna::button>
                    @else
                        <x-lifna::button size="sm" variant="ghost" icon="lucide:archive" :href="route('projects.show', [$project, 'archived' => 1])" data-archived-link>Archived ({{ $archivedCount }})</x-lifna::button>
                    @endif
                </x-slot:actions>
            @endif

            @forelse ($tasks as $task)
                <a href="{{ route('projects.tasks.show', [$project, $task]) }}" class="flex items-center gap-3 border-t border-line px-6 py-3 first:border-t-0 hover:bg-subtle">
                    <iconify-icon icon="{{ in_array($task->source, [\App\Models\Task::SOURCE_GITHUB_ISSUE, \App\Models\Task::SOURCE_GITLAB_ISSUE], true) ? 'lucide:circle-dot' : 'lucide:message-square-text' }}" class="text-fg-subtle"></iconify-icon>
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-sm font-medium text-fg">{{ $task->title }}</p>
                        <p class="text-xs text-fg-muted">{{ $task->creator?->name ?? 'A former member' }}@if ($task->shared_with_count) · <span class="inline-flex items-center gap-0.5" data-shared-task><iconify-icon icon="lucide:users"></iconify-icon> shared with {{ trans_choice('{1} 1 other|[2,*] :count others', $task->shared_with_count) }}</span>@endif · updated {{ $task->updated_at->diffForHumans() }}</p>
                    </div>
                    <x-lifna::badge :tone="$task->statusTone()">{{ $task->statusLabel() }}</x-lifna::badge>
                </a>
            @empty
                @if ($archived)
                    <x-lifna::empty-state icon="lucide:archive" title="No archived tasks" description="Archive a task from its page to tidy it out of this list. You can restore it at any time." />
                @elseif ($yourTasks->isEmpty() && $archivedCount === 0)
                    <x-lifna::empty-state
                        icon="lucide:list-checks"
                        title="No tasks yet"
                        :description="$canCreateTask
                            ? 'Describe a change and chat with the agent about it. You approve the plan before any code is written.'
                            : 'Owners, admins and developers can start tasks.'" />
                @else
                    <p class="px-6 pb-5 text-sm text-fg-muted">Nobody else has an open task here.</p>
                @endif
            @endforelse
        </x-lifna::card>
    </div>

    @if ($canCreateTask && $hasRepositories && ! $archived)
        @include('projects.partials.ticket-preview-dialog')
    @endif
</x-layouts.app>
