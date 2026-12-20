@php
    // One line under the title: what is happening and whether it needs this person. Nothing else repeats it.
    $reason = $attention['state']['reason'];
    $tone = match (true) {
        $task->isArchived() => 'neutral',
        in_array($reason, ['failed', 'checks'], true) => 'danger',
        $attention['mine'] => 'warning',
        $attention['state']['group'] === \App\Services\Tasks\TaskAttention::WORKING => 'running',
        $attention['state']['group'] === \App\Services\Tasks\TaskAttention::DONE => 'success',
        default => 'neutral',
    };
    $label = match (true) {
        $task->isArchived() => 'Archived',
        $task->isWaitingForPickup() => $task->statusLabel(),
        default => $attention['state']['label'],
    };
@endphp
<p id="task-status" class="mt-0.5 flex min-w-0 flex-wrap items-center gap-x-2 gap-y-0.5 text-xs text-fg-muted" data-task-status-line="{{ $reason }}">
    <span class="inline-flex items-center gap-1.5 font-medium text-fg">
        <x-lifna::status-dot :tone="$tone" :pulse="$tone === 'running'" aria-hidden="true" />
        {{ $label }}
    </span>
    @if ($attention['mine'] && ! $task->isArchived())
        <span>Needs you</span>
    @endif
    @if ($task->ticketRef())
        <span class="font-mono">{{ $task->ticketRef() }}</span>
    @endif
    <span class="min-w-0 truncate font-mono max-sm:hidden">{{ $task->repository?->full_name ?? 'No repository' }}@if ($repositories->count() > 1) +{{ $repositories->count() - 1 }}@endif</span>
</p>
