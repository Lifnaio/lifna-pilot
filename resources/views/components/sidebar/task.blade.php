@props(['item', 'current' => null])
@php
    $task = $item['task'];
    $state = $item['state'];
    $elsewhere = $state['reason'] === 'someone_else';
    // Amber is the only attention colour; violet marks work in progress; red is kept for failures.
    $status = match (true) {
        in_array($state['reason'], ['failed', 'checks'], true) => 'danger',
        $item['mine'] => 'warning',
        $state['group'] === \App\Services\Tasks\TaskAttention::WORKING => 'running',
        $state['group'] === \App\Services\Tasks\TaskAttention::DONE => 'success',
        default => 'neutral',
    };
@endphp
<x-lifna::task-item :href="route('projects.tasks.show', [$task->project_id, $task])" :title="$task->title" :status="$status" :state="$state['label']"
    :meta="$task->ticketRef()" :time="$task->updated_at?->diffForHumans(short: true, syntax: \Carbon\CarbonInterface::DIFF_ABSOLUTE)" :active="(bool) $current?->is($task)"
    :data-search="implode(' ', array_filter([$task->title, $state['label'], $task->ticketRef()]))" data-task-state="{{ $state['group'] }}" data-task-status="{{ $task->status }}" data-task-reason="{{ $state['reason'] }}"
    :data-shared-task="$task->shared_with_count ? 'true' : null" :data-ticket-ref="$task->ticketRef()" :data-with-someone-else="$elsewhere ? 'true' : null" :data-in-uat="$elsewhere && str_starts_with($state['label'], 'In UAT') ? 'true' : null" />
