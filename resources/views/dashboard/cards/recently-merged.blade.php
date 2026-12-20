<x-lifna::card :level="2" title="Recently merged" padding="p-0">
    @forelse ($dashboard['merged'] as $task)
        <a href="{{ route('projects.tasks.show', [$task->project_id, $task]) }}" class="flex items-center gap-3 border-t border-line px-5 py-3 first:border-t-0 hover:bg-subtle">
            <iconify-icon icon="lucide:git-merge" class="text-success-fg"></iconify-icon>
            <div class="min-w-0 flex-1">
                <p class="truncate text-sm font-medium text-fg">{{ $task->title }}</p>
                <p class="text-xs text-fg-muted">#{{ $task->pull_request_number }} · {{ $task->merged_at?->diffForHumans() }}</p>
            </div>
        </a>
    @empty
        <p class="px-5 pb-5 text-sm text-fg-muted">Nothing merged in the last two weeks.</p>
    @endforelse
</x-lifna::card>
