<x-lifna::card :level="2" title="Open pull requests" padding="p-0" data-open-pull-requests>
    @forelse ($dashboard['pullRequests'] as $task)
        <a href="{{ route('projects.tasks.show', [$task->project_id, $task]) }}" class="flex items-center gap-3 border-t border-line px-5 py-3 first:border-t-0 hover:bg-subtle">
            <iconify-icon icon="lucide:git-pull-request" class="text-success-fg"></iconify-icon>
            <div class="min-w-0 flex-1">
                <p class="truncate text-sm font-medium text-fg">{{ $task->title }}</p>
                <p class="text-xs text-fg-muted">{{ $task->open_pull_requests > 1 ? $task->open_pull_requests.' pull requests' : '#'.$task->pull_request_number }} · {{ $task->statusLabel() }} · {{ $task->repository?->full_name ?? $task->project->name }} · updated {{ $task->updated_at->diffForHumans() }}</p>
            </div>
            <iconify-icon icon="lucide:chevron-right" class="text-fg-subtle"></iconify-icon>
        </a>
    @empty
        <p class="px-5 pb-5 text-sm text-fg-muted">No pull requests waiting to be merged.</p>
    @endforelse
</x-lifna::card>
