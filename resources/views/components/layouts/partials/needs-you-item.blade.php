@php($failed = in_array($item['state']['reason'], ['failed', 'checks'], true))
<li>
    <a href="{{ route('projects.tasks.show', [$item['task']->project_id, $item['task']]) }}" class="flex gap-3 px-4 py-3 transition-colors hover:bg-subtle focus-visible:outline-offset-[-2px]">
        <span class="mt-1.5"><x-lifna::status-dot :tone="$failed ? 'danger' : 'warning'" size="sm" :label="$failed ? 'Failed' : 'Needs you'" /></span>
        <span class="min-w-0 flex-1">
            <span class="block break-words text-sm font-medium text-fg">{{ $item['task']->title }}</span>
            <span @class(['mt-0.5 block text-sm', 'text-danger-fg' => $failed, 'text-fg' => ! $failed])>{{ $item['state']['label'] }}</span>
            <span class="mt-0.5 block text-xs text-fg-muted">{{ implode(' · ', array_filter([$item['task']->ticketRef(), $item['task']->updated_at?->diffForHumans(short: true)])) }}</span>
        </span>
    </a>
</li>
