<x-layouts.app :title="\App\Services\Tasks\TaskWorkspace::SCOPES[$scope]">
    <x-lifna::page-header :title="\App\Services\Tasks\TaskWorkspace::SCOPES[$scope]" :subtitle="$organisation->name">
        @if ($canCreate)
            <x-slot:actions>
                <x-lifna::button icon="lucide:plus" :href="route('tasks.create')">New task</x-lifna::button>
            </x-slot:actions>
        @endif
    </x-lifna::page-header>

    <form method="GET" action="{{ route('tasks.index') }}" class="mb-4 grid gap-2 sm:grid-cols-[minmax(0,1fr)_14rem_14rem_auto]" role="search" aria-label="Filter tasks" data-task-filters>
        <x-lifna::search-input name="q" :value="$search" placeholder="Search by title or ticket" aria-label="Search tasks" />
        <div>
            <label for="filter-scope" class="sr-only">Show</label>
            <x-lifna::select id="filter-scope" name="scope" data-submit-on-change>
                @foreach (\App\Services\Tasks\TaskWorkspace::SCOPES as $key => $label)
                    <option value="{{ $key }}" @selected($scope === $key)>{{ $label }}</option>
                @endforeach
            </x-lifna::select>
        </div>
        <div>
            <label for="filter-repository" class="sr-only">Repository</label>
            <x-lifna::select id="filter-repository" name="repository" data-submit-on-change>
                <option value="">Every repository</option>
                @foreach ($repositories as $option)
                    <option value="{{ $option->id }}" @selected($repository?->is($option))>{{ $option->full_name }}</option>
                @endforeach
            </x-lifna::select>
        </div>
        <x-lifna::button variant="secondary" icon="lucide:filter">Filter</x-lifna::button>
    </form>

    <x-lifna::card padding="p-0" data-task-list="{{ $scope }}">
        @forelse ($items as $item)
            @php($task = $item['task'])
            @php($tone = match (true) {
                in_array($item['state']['reason'], ['failed', 'checks'], true) => 'danger',
                $item['mine'] => 'warning',
                $item['state']['group'] === \App\Services\Tasks\TaskAttention::WORKING => 'running',
                $item['state']['group'] === \App\Services\Tasks\TaskAttention::DONE => 'success',
                default => 'neutral',
            })
            <a href="{{ route('projects.tasks.show', [$task->project_id, $task]) }}" class="flex items-start gap-3 border-t border-line px-4 py-3 first:border-t-0 hover:bg-subtle sm:px-5" data-task-row="{{ $task->id }}">
                <x-lifna::status-dot :tone="$tone" class="mt-1.5" aria-hidden="true" />
                <div class="min-w-0 flex-1">
                    <p class="break-words text-sm font-medium text-fg">{{ $task->title }}</p>
                    <p class="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-0.5 text-xs text-fg-muted">
                        <span @class(['font-medium text-fg' => $item['mine']])>{{ $item['state']['label'] }}</span>
                        @if ($task->ticketRef())
                            <span class="font-mono">{{ $task->ticketRef() }}</span>
                        @endif
                        @if ($task->repository)
                            <span class="font-mono">{{ $task->repository->full_name }}</span>
                        @endif
                        @if ($task->shared_with_count)
                            <span class="inline-flex items-center gap-1" data-shared-task><iconify-icon icon="lucide:users" aria-hidden="true"></iconify-icon> Shared</span>
                        @endif
                    </p>
                </div>
                <span class="flex-shrink-0 font-mono text-xs tabular-nums text-fg-muted" title="{{ $task->updated_at->toDayDateTimeString() }}">{{ $task->updated_at->diffForHumans(short: true, syntax: \Carbon\CarbonInterface::DIFF_ABSOLUTE) }}</span>
            </a>
        @empty
            @if ($search || $repository)
                <x-lifna::empty-state icon="lucide:search-x" title="No tasks match" description="Try another search, or show every repository.">
                    <x-slot:action>
                        <x-lifna::button variant="secondary" :href="route('tasks.index', ['scope' => $scope])">Clear filters</x-lifna::button>
                    </x-slot:action>
                </x-lifna::empty-state>
            @else
                <x-lifna::empty-state icon="lucide:list-checks"
                    :title="match ($scope) { 'feedback' => 'Nothing is waiting on you', 'completed' => 'No completed tasks yet', 'all' => 'No open tasks', default => 'You have no open tasks' }"
                    :description="$canCreate ? 'Describe a change and talk it through with Pilot. You approve the plan before any code is written.' : 'Owners, admins and developers can start tasks.'">
                    @if ($canCreate)
                        <x-slot:action>
                            <x-lifna::button icon="lucide:plus" :href="route('tasks.create')">New task</x-lifna::button>
                        </x-slot:action>
                    @endif
                </x-lifna::empty-state>
            @endif
        @endforelse
    </x-lifna::card>
    @if ($items->count() >= 200)
        <p class="mt-3 text-xs text-fg-muted">Showing the 200 most recently updated. Search or choose a repository to narrow the list.</p>
    @endif
</x-layouts.app>
