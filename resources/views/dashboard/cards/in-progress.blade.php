<x-lifna::card title="In progress" padding="p-0" data-in-progress>
    @php($groups = ['needs_you' => ['Waiting on a teammate', 'text-amber-600'], 'working' => ['Pilot is working', 'text-purple-500'], 'in_review' => ['In review on GitHub', 'text-emerald-600']])
    @foreach ($groups as $group => [$heading, $tone])
        @continue(! $dashboard['active']->has($group))
        <p class="border-t border-slate-100 bg-slate-50/60 px-5 py-1.5 text-[0.6875rem] font-semibold uppercase tracking-wide text-slate-500 first:border-t-0">{{ $heading }}</p>
        @foreach ($dashboard['active'][$group] as $item)
            @php($task = $item['task'])
            <a href="{{ route('projects.tasks.show', [$task->project_id, $task]) }}" class="flex items-center gap-3 border-t border-slate-100 px-5 py-3 hover:bg-slate-50">
                <iconify-icon icon="{{ $item['state']['icon'] }}" @class(['text-base', $tone, 'animate-spin' => $item['state']['icon'] === 'lucide:loader-circle'])></iconify-icon>
                <div class="min-w-0 flex-1">
                    <p class="truncate text-sm font-medium text-slate-800">{{ $task->title }}</p>
                    <p class="text-xs text-slate-500">{{ $item['state']['label'] }} · {{ $task->project->name }}@if ($task->shared_with_count) · <span class="inline-flex items-center gap-0.5" data-shared-task><iconify-icon icon="lucide:users"></iconify-icon> shared with {{ trans_choice('{1} 1 other|[2,*] :count others', $task->shared_with_count) }}</span>@endif · updated {{ $task->updated_at->diffForHumans() }}</p>
                </div>
            </a>
        @endforeach
    @endforeach
    @if ($dashboard['active']->isEmpty())
        <p class="px-5 pb-5 text-sm text-slate-500">{{ $dashboard['waiting']->isEmpty() ? 'No tasks in progress. Start one from a project.' : 'Everything else is waiting on you.' }}</p>
    @endif
</x-lifna::card>
