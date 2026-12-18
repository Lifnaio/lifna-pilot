@props(['item', 'project'])
@php($sidebarTask = $item['task'])
@php($state = $item['state'])
@php($sidebarProject = $project)
@php($isCurrentTask = request()->route('task') instanceof \App\Models\Task && request()->route('task')->is($sidebarTask))
<a href="{{ route('projects.tasks.show', [$sidebarProject, $sidebarTask]) }}" title="{{ $sidebarTask->title }} · {{ $state['label'] }}" data-task-state="{{ $state['group'] }}" @if ($isCurrentTask) aria-current="page" @endif @class([
    'flex items-start gap-2.5 rounded-control px-2 py-1.5 transition-colors',
    'bg-surface shadow-surface ring-1 ring-line' => $isCurrentTask,
    'hover:bg-subtle' => ! $isCurrentTask,
])>
    {{-- Amber is the only attention colour; purple pulses only while the agent is busy. --}}
    <x-lifna::status-dot size="sm" class="mt-[0.4375rem]" data-task-status="{{ $sidebarTask->status }}" aria-hidden="true"
        :tone="match ($state['group']) { 'needs_you' => 'warning', 'working' => 'running', default => 'neutral' }"
        :pulse="$state['group'] === 'working'" />
    <span class="min-w-0 flex-1">
        <span class="flex items-start gap-1">
            {{-- Greyed: someone else has the ticket in Jira, so there's nothing for this person to do. --}}
            @php($elsewhere = $state['reason'] === 'someone_else')
            @php($inUat = $elsewhere && $sidebarTask->ticket_in_uat)
            <span @class(['line-clamp-2 text-[0.8125rem] leading-snug', 'font-medium' => $isCurrentTask, 'text-fg-muted' => $elsewhere, 'text-fg' => $isCurrentTask && ! $elsewhere, 'text-fg' => ! $isCurrentTask && ! $elsewhere])>{{ $sidebarTask->title }}</span>
            @if ($inUat)
                <span class="ml-auto mt-px inline-flex flex-shrink-0 items-center gap-0.5 rounded-full bg-info-soft px-1.5 text-[0.6875rem] font-semibold leading-4 text-info-fg" data-uat-pill><iconify-icon icon="lucide:flask-conical" aria-hidden="true"></iconify-icon>UAT</span>
            @endif
            @if ($sidebarTask->shared_with_count)
                <iconify-icon icon="lucide:users" @class(['mt-0.5 flex-shrink-0 text-xs text-fg-subtle', 'ml-auto' => ! $inUat]) title="Shared task" data-shared-task></iconify-icon>
                <span class="sr-only">(shared)</span>
            @endif
        </span>
        @if ($elsewhere)
            <span class="flex items-center gap-1 truncate text-xs text-fg-subtle" data-with-someone-else>@if ($sidebarTask->ticketRef())<span class="flex-shrink-0 font-medium" data-ticket-ref>{{ $sidebarTask->ticketRef() }}</span><span aria-hidden="true">·</span>@endif<span class="truncate">With {{ $sidebarTask->ticket_assignee }}</span></span>
        @else
            <span class="flex items-center gap-1 text-xs text-fg-muted">@if ($sidebarTask->ticketRef())<span class="flex-shrink-0 font-medium" data-ticket-ref>{{ $sidebarTask->ticketRef() }}</span><span aria-hidden="true">·</span>@endif<span class="truncate">{{ $state['label'] }}</span></span>
        @endif
    </span>
</a>
