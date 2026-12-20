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
    $label = $elsewhere ? ($task->ticket_in_uat ? 'In UAT with '.$task->ticket_assignee : 'With '.$task->ticket_assignee) : $state['label'];
@endphp
<x-lifna::task-item :href="route('projects.tasks.show', [$task->project_id, $task])" :title="$task->title" :status="$status" :state="$label"
    :meta="$task->ticketRef()" :time="$task->updated_at?->diffForHumans(short: true, syntax: \Carbon\CarbonInterface::DIFF_ABSOLUTE)" :active="(bool) $current?->is($task)"
    data-task-state="{{ $state['group'] }}" data-task-status="{{ $task->status }}" data-task-reason="{{ $state['reason'] }}"
    :data-shared-task="$task->shared_with_count ? 'true' : null" :data-ticket-ref="$task->ticketRef()" :data-with-someone-else="$elsewhere ? 'true' : null" :data-in-uat="$elsewhere && $task->ticket_in_uat ? 'true' : null" />
