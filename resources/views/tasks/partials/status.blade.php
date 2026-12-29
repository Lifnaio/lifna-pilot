@php
    // One line under the title, as designed: who holds the task, then what they are doing. Nothing else repeats it;
    // the ticket and repositories are in the task details.
    $reason = $attention['state']['reason'];
    $group = $attention['state']['group'];
    $tone = match (true) {
        $task->isArchived() => 'neutral',
        in_array($reason, ['failed', 'checks'], true) => 'danger',
        $attention['mine'] => 'warning',
        $group === \App\Services\Tasks\TaskAttention::WORKING => 'running',
        $group === \App\Services\Tasks\TaskAttention::DONE => 'success',
        default => 'neutral',
    };
    $holder = match (true) {
        $task->isArchived() => 'Archived',
        $task->isWaitingForPickup() => 'Waiting to be picked up',
        $attention['mine'] => 'Needs you',
        $reason === 'someone_else' => \Illuminate\Support\Str::before($attention['state']['label'], ' · '),
        $group === \App\Services\Tasks\TaskAttention::WORKING => 'Pilot is working',
        $group === \App\Services\Tasks\TaskAttention::DONE => 'Done',
        default => \App\Services\Tasks\TaskAttention::NAMES[\App\Services\Tasks\TaskAttention::IN_REVIEW],
    };
    $label = match (true) {
        $task->isWaitingForPickup() => $task->statusLabel(),
        $reason === 'someone_else' => \Illuminate\Support\Str::contains($attention['state']['label'], ' · ') ? \Illuminate\Support\Str::after($attention['state']['label'], ' · ') : (str_starts_with($attention['state']['label'], 'In UAT') ? 'testing' : 'has the ticket in Jira'),
        default => $attention['state']['label'],
    };
@endphp
<div id="task-status" class="mt-0.5 text-xs text-fg-muted lg:text-sm" data-task-status-line="{{ $reason }}" role="status">
<p class="flex min-w-0 items-center gap-2">
    <x-lifna::status-dot :tone="$tone" :pulse="$tone === 'running'" aria-hidden="true" />
    <span class="min-w-0 truncate"><span class="font-medium text-fg">{{ $holder }}</span>@if (filled($label) && $label !== $holder) · {{ str_starts_with($label, 'Jira') ? $label : \Illuminate\Support\Str::lcfirst($label) }}@endif</span>
</p>
@if ($nextAction['after'] ?? null)
    <p class="mt-0.5" data-what-happens-next>{{ $nextAction['after'] }}</p>
@endif
</div>
