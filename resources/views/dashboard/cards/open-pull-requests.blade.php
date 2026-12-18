<x-lifna::card title="Open pull requests" padding="p-0" data-open-pull-requests>
    @forelse ($dashboard['pullRequests'] as $task)
        <a href="{{ route('projects.tasks.show', [$task->project_id, $task]) }}" class="flex items-center gap-3 border-t border-slate-100 px-5 py-3 first:border-t-0 hover:bg-slate-50">
            <iconify-icon icon="lucide:git-pull-request" class="text-emerald-600"></iconify-icon>
            <div class="min-w-0 flex-1">
                <p class="truncate text-sm font-medium text-slate-800">{{ $task->title }}</p>
                <p class="text-xs text-slate-500">#{{ $task->pull_request_number }} · {{ $task->statusLabel() }} · {{ $task->project->name }} · updated {{ $task->updated_at->diffForHumans() }}</p>
            </div>
            <iconify-icon icon="lucide:chevron-right" class="text-slate-300"></iconify-icon>
        </a>
    @empty
        <p class="px-5 pb-5 text-sm text-slate-500">No pull requests waiting to be merged.</p>
    @endforelse
</x-lifna::card>
