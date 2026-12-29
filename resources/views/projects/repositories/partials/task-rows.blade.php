{{-- Open tasks on one repository, the ones that need this person first. Needs $items and $workspace (TaskWorkspace). --}}
<ul class="divide-y divide-line rounded-card border border-line bg-surface shadow-surface" data-repository-tasks>
    @foreach ($items as $item)
        @php
            $task = $item['task'];
            $failing = in_array($item['state']['reason'], ['failed', 'checks'], true);
            $tone = match (true) {
                $failing => 'danger',
                $item['state']['group'] === \App\Services\Tasks\TaskAttention::NEEDS_YOU => 'warning',
                $item['state']['group'] === \App\Services\Tasks\TaskAttention::WORKING => 'running',
                default => 'info',
            };
            $next = $workspace->next($item, auth()->user());
        @endphp
        <li class="relative flex items-center gap-3 px-4 py-3 hover:bg-subtle" data-task-row="{{ $task->id }}">
            <span aria-hidden="true" class="inline-flex"><x-lifna::status-dot :tone="$tone" :pulse="false" size="sm" /></span>
            <div class="min-w-0 flex-1">
                <a href="{{ route('projects.tasks.show', [$task->project_id, $task]) }}" class="text-sm font-medium text-fg [overflow-wrap:anywhere] after:absolute after:inset-0">{{ $task->title }}</a>
                <p class="mt-0.5 text-xs text-fg-muted"><span @class(['text-danger-fg' => $failing])>{{ $item['state']['label'] }}</span>@if ($next) · next: {{ $next }}@endif @if ($task->ticketRef()) · <span class="font-mono">{{ $task->ticketRef() }}</span>@endif</p>
            </div>
            <span class="flex-shrink-0 font-mono text-xs text-fg-muted">{{ $task->updated_at->diffForHumans(short: true, syntax: \Carbon\CarbonInterface::DIFF_ABSOLUTE) }}</span>
        </li>
    @endforeach
</ul>
