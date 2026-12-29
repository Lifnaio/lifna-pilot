<x-repository-workspace :repository="$repository" :project="$project" tab="tasks" title="Tasks" :tasks="$items->count()">
    <div class="mb-2 flex items-baseline justify-between gap-3">
        <h2 class="text-sm font-semibold text-fg">Open tasks</h2>
        <a href="{{ route('tasks.index', ['scope' => 'completed', 'repository' => $repository->id]) }}" class="text-sm font-medium text-accent-fg hover:text-fg">Completed tasks</a>
    </div>
    @if ($items->isEmpty())
        <x-lifna::card padding="p-0">
            <x-lifna::empty-state icon="lucide:list-checks" title="No open tasks"
                :description="$canCreateTask ? 'Choose New task here, or pick up a ticket from the menu beside it.' : 'Owners, admins and developers can start tasks.'" />
        </x-lifna::card>
    @else
        @include('projects.repositories.partials.task-rows')
    @endif
</x-repository-workspace>
