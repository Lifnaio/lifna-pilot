<x-layouts.app :title="'Tasks · '.($scope === \App\Services\Tasks\TaskWorkspace::ARCHIVED ? 'Archived tasks' : \App\Services\Tasks\TaskWorkspace::SCOPES[$scope])">
    <x-lifna::page-header title="Tasks" :subtitle="$organisation->name.' · tasks on repositories you can access'">
        @if ($canCreate)
            <x-slot:actions>
                <x-lifna::button icon="lucide:plus" :href="route('tasks.new')">New task</x-lifna::button>
            </x-slot:actions>
        @endif
    </x-lifna::page-header>

    @php
        $tabs = [
            \App\Services\Tasks\TaskWorkspace::MINE => 'My tasks',
            \App\Services\Tasks\TaskWorkspace::FEEDBACK => 'Needs you',
            \App\Services\Tasks\TaskWorkspace::ALL => 'All open',
            \App\Services\Tasks\TaskWorkspace::COMPLETED => 'Completed',
            \App\Services\Tasks\TaskWorkspace::ARCHIVED => 'Archived',
        ];
        $heading = $scope === \App\Services\Tasks\TaskWorkspace::ARCHIVED ? 'Archived tasks' : \App\Services\Tasks\TaskWorkspace::SCOPES[$scope];
        $filters = array_filter(['q' => $search, 'repository' => $repository?->id, 'state' => $state]);
        $filtered = $search || $repository || $state;
    @endphp
    <x-lifna::tabs label="Which tasks">
        @foreach ($tabs as $key => $label)
            <x-lifna::tab :href="route('tasks.index', ['scope' => $key, ...$filters])" :active="$scope === $key" :count="$counts[$key]" :countLabel="trans_choice(':count task|:count tasks', $counts[$key])" data-task-tab="{{ $key }}">{{ $label }}</x-lifna::tab>
        @endforeach
    </x-lifna::tabs>

    <form method="GET" action="{{ route('tasks.index') }}" class="mt-4 flex flex-wrap items-center gap-2" role="search" aria-label="Filter tasks" data-task-filters>
        <input type="hidden" name="scope" value="{{ $scope }}">
        <div class="min-w-0 flex-[1_1_14rem]">
            <x-lifna::search-input name="q" :value="$search" label="Search title or ticket" />
        </div>
        <div class="flex-[1_1_12rem] sm:w-44 sm:flex-none">
            <label for="filter-repository" class="sr-only">Repository</label>
            <x-lifna::select id="filter-repository" name="repository" data-submit-on-change>
                <option value="">Every repository</option>
                @foreach ($repositories as $option)
                    <option value="{{ $option->id }}" @selected($repository?->is($option))>{{ $option->full_name }}</option>
                @endforeach
            </x-lifna::select>
        </div>
        <div class="flex-[1_1_12rem] sm:w-52 sm:flex-none">
            <label for="filter-state" class="sr-only">Status</label>
            <x-lifna::select id="filter-state" name="state" data-submit-on-change>
                <option value="">Every status</option>
                @foreach (\App\Services\Tasks\TaskAttention::NAMES as $key => $label)
                    <option value="{{ $key }}" @selected($state === $key)>{{ $label }}</option>
                @endforeach
            </x-lifna::select>
        </div>
        @if ($filtered && $items->isNotEmpty())
            <x-lifna::button variant="ghost" :href="route('tasks.index', ['scope' => $scope])" data-clear-filters>Clear filters</x-lifna::button>
        @endif
        <noscript><x-lifna::button variant="secondary" icon="lucide:filter">Filter</x-lifna::button></noscript>
    </form>

    <div class="mt-4" data-task-list="{{ $scope }}">
        @if ($items->isEmpty())
            {{-- The empty state's own heading is an h3, so name the list first and keep the heading order. --}}
            <h2 class="sr-only">{{ $heading }}</h2>
            <x-lifna::card padding="p-0">
                @if ($filtered)
                    <x-lifna::empty-state icon="lucide:search-x" title="No tasks match" description="Try another search, or show every repository and status.">
                        <x-slot:action>
                            <x-lifna::button variant="secondary" :href="route('tasks.index', ['scope' => $scope])">Clear filters</x-lifna::button>
                        </x-slot:action>
                    </x-lifna::empty-state>
                @else
                    <x-lifna::empty-state icon="lucide:list-checks"
                        :title="match ($scope) { 'feedback' => 'Nothing is waiting on you', 'completed' => 'No completed tasks yet', 'archived' => 'Nothing is archived', 'all' => 'No open tasks', default => 'You have no open tasks' }"
                        :description="$canCreate ? 'Describe a change and talk it through with Pilot. You approve the plan before any code is written.' : 'Owners, admins and developers can start tasks.'">
                        @if ($canCreate)
                            <x-slot:action>
                                <x-lifna::button icon="lucide:plus" :href="route('tasks.new')">New task</x-lifna::button>
                            </x-slot:action>
                        @endif
                    </x-lifna::empty-state>
                @endif
            </x-lifna::card>
        @else
            <x-lifna::table :caption="$heading">
                <thead class="border-b border-line text-left text-xs text-fg-muted">
                    <tr>
                        <th scope="col" class="px-4 py-2.5 font-medium">Task</th>
                        <th scope="col" class="px-4 py-2.5 font-medium">Status</th>
                        <th scope="col" class="px-4 py-2.5 font-medium">Waiting on</th>
                        <th scope="col" class="px-4 py-2.5 font-medium">Repositories</th>
                        <th scope="col" class="px-4 py-2.5 text-right font-medium">Updated</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @foreach ($items as $item)
                        @php
                            $task = $item['task'];
                            $group = \App\Services\Tasks\TaskAttention::holder($item);
                            $failing = in_array($item['state']['reason'], ['failed', 'checks'], true);
                            $tone = match (true) {
                                $failing => 'danger',
                                $group === \App\Services\Tasks\TaskAttention::NEEDS_YOU => 'warning',
                                $group === \App\Services\Tasks\TaskAttention::WORKING => 'running',
                                $group === \App\Services\Tasks\TaskAttention::DONE => 'success',
                                default => 'info',
                            };
                            $names = $task->repositories->isNotEmpty() ? $task->repositories->pluck('full_name') : collect([$task->repository?->full_name])->filter();
                            $next = $workspace->next($item, auth()->user());
                        @endphp
                        <tr data-task-row="{{ $task->id }}">
                            <td data-primary class="px-4 py-3">
                                <a href="{{ route('projects.tasks.show', [$task->project_id, $task]) }}" class="break-words font-medium text-fg hover:underline">{{ $task->title }}</a>
                                @if ($task->ticketRef())
                                    <span class="ml-2 font-mono text-xs text-fg-muted">{{ $task->ticketRef() }}</span>
                                @endif
                                @if ($task->created_by !== auth()->id() && $task->creator)
                                    <span class="ml-2 text-xs text-fg-muted" data-task-owner>started by {{ $task->creator->name }}</span>
                                @endif
                                @if ($task->isArchived() && $scope !== \App\Services\Tasks\TaskWorkspace::ARCHIVED)
                                    <x-lifna::badge class="ml-2" icon="lucide:archive" data-archived-task>Archived</x-lifna::badge>
                                @endif
                                @if ($task->shared_with_count)
                                    <span class="ml-2 inline-flex items-center gap-1 text-xs text-fg-muted" data-shared-task><iconify-icon icon="lucide:users" aria-hidden="true"></iconify-icon> Shared</span>
                                @endif
                            </td>
                            <td data-label="Status" class="px-4 py-3">
                                <span class="inline-flex items-center gap-2">
                                    <x-lifna::status-dot :tone="$tone" :label="\App\Services\Tasks\TaskAttention::NAMES[$group]" :pulse="false" size="sm" />
                                    <span @class(['text-danger-fg' => $failing])>{{ $item['state']['label'] }}</span>
                                </span>
                            </td>
                            <td data-label="Waiting on" class="px-4 py-3">{{ $next ?? 'Nobody' }}</td>
                            <td data-label="Repositories" class="px-4 py-3 text-fg-muted">{{ $names->map(fn ($name) => \Illuminate\Support\Str::afterLast($name, '/'))->implode(', ') ?: '—' }}</td>
                            <td data-label="Updated" class="px-4 py-3 text-right font-mono text-xs tabular-nums text-fg-muted" title="{{ $task->updated_at->toDayDateTimeString() }}">{{ $task->updated_at->diffForHumans(short: true, syntax: \Carbon\CarbonInterface::DIFF_ABSOLUTE) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-lifna::table>
        @endif
    </div>
    @if ($items->isNotEmpty())
        <p class="mt-3 text-xs text-fg-muted" data-task-count>
            @if ($items->count() >= 200)
                Showing the 200 most recently updated. Search or choose a repository to narrow the list.
            @else
                Showing {{ trans_choice(':count task|:count tasks', $items->count()) }}.
            @endif
            Tasks that include a repository you can't access on GitHub or GitLab are not listed.
        </p>
    @endif
</x-layouts.app>
