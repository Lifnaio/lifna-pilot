<x-lifna::card :level="2" title="In progress" padding="p-0" data-in-progress>
    @php($groups = ['needs_you' => ['Waiting on a teammate', 'text-warning-fg'], 'working' => ['Pilot is working', 'text-accent-fg'], 'in_review' => ['In review on GitHub', 'text-success-fg']])
    @foreach ($groups as $group => [$heading, $tone])
        @continue(! $dashboard['active']->has($group))
        <p class="border-t border-line bg-subtle/60 px-5 py-1.5 text-[0.6875rem] font-semibold uppercase tracking-wide text-fg-muted first:border-t-0">{{ $heading }}</p>
        @foreach ($dashboard['active'][$group] as $item)
            @php($task = $item['task'])
            <a href="{{ route('projects.tasks.show', [$task->project_id, $task]) }}" class="flex items-center gap-3 border-t border-line px-5 py-3 hover:bg-subtle">
                <iconify-icon icon="{{ $item['state']['icon'] }}" @class(['text-base', $tone, 'animate-spin' => $item['state']['icon'] === 'lucide:loader-circle'])></iconify-icon>
                <div class="min-w-0 flex-1">
                    <p class="truncate text-sm font-medium text-fg">{{ $task->title }}</p>
                    <p class="text-xs text-fg-muted">{{ $item['state']['label'] }} · {{ $task->repository?->full_name ?? $task->project->name }}@if ($task->shared_with_count) · <span class="inline-flex items-center gap-0.5" data-shared-task><iconify-icon icon="lucide:users"></iconify-icon> shared with {{ trans_choice('{1} 1 other|[2,*] :count others', $task->shared_with_count) }}</span>@endif · updated {{ $task->updated_at->diffForHumans() }}</p>
                </div>
            </a>
        @endforeach
    @endforeach
    @if ($dashboard['active']->isEmpty())
        <p class="px-5 pb-5 text-sm text-fg-muted">{{ $dashboard['waiting']->isEmpty() ? 'No tasks in progress. Start one from a project.' : 'Everything else is waiting on you.' }}</p>
    @endif
</x-lifna::card>
