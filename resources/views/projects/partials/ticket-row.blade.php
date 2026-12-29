{{--
    One ticket, the same wherever tickets are listed: the Overview, Tickets and New task. It says what the ticket is, and
    offers one action: pick it up, open the task it already is, or why it can't be picked up. Picking up opens New task's
    check first, so the repository is always seen before planning starts. Needs $ticket, $project and $repository.
--}}
@php
    $names = ['jira' => 'Jira', 'github' => 'GitHub', 'gitlab' => 'GitLab'];
    $task = $ticket['task'];
    $waiting = (bool) $task?->isWaitingForPickup();
    $number = $ticket['source'] === 'jira' ? $ticket['reference'] : '#'.$ticket['number'];
    $details = $ticket['source'] === 'jira'
        ? [$ticket['type'], $ticket['assignee'] ?? 'Unassigned', $ticket['priority'], $ticket['repository'] ?? null]
        : [$ticket['repository'], $ticket['assignees'] === [] ? 'Unassigned' : '@'.implode(', @', $ticket['assignees']), implode(', ', array_slice($ticket['labels'], 0, 3))];
    $pickUp = array_filter(['source' => $ticket['source'], 'q' => $ticket['reference'], 'repository' => $repository?->id]);
@endphp
{{-- The title keeps at least 14rem, so on a narrow screen the status and action wrap below it instead of squeezing it away. --}}
<div class="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 py-3 sm:px-5" data-ticket="{{ $ticket['reference'] }}">
    <x-lifna::brand-logo :brand="$ticket['source']" :label="$names[$ticket['source']]" />
    <div class="min-w-0 flex-1 basis-56">
        <a href="{{ $ticket['url'] }}" target="_blank" rel="noopener noreferrer" class="block text-sm font-medium text-fg [overflow-wrap:anywhere] hover:underline sm:truncate"
            @if ($ticket['source'] === 'jira') data-jira-preview="{{ route('projects.jira.preview', array_filter([$project, $ticket['key'], 'repository' => $repository?->id])) }}" @endif>{{ $ticket['title'] }}</a>
        <p class="mt-0.5 text-xs text-fg-muted [overflow-wrap:anywhere] sm:truncate">
            <span class="font-mono">{{ $number }}</span>@foreach (array_filter($details) as $detail) · {{ $detail }}@endforeach
            @if ($ticket['updated']) · <span class="whitespace-nowrap">updated {{ $ticket['updated']->diffForHumans() }}</span>@endif
        </p>
    </div>
    <div class="flex flex-wrap items-center gap-x-3 gap-y-2 max-sm:w-full max-sm:pl-8">
        @if ($waiting)
            <a href="{{ route('projects.tasks.show', [$project, $task]) }}" class="text-xs text-fg-muted max-sm:w-full underline underline-offset-2 hover:text-fg" data-planned-ahead>{{ $task->needs_design !== null ? 'Needs design' : ($task->status === \App\Models\Task::STATUS_PLAN_READY ? 'Plan ready' : 'Planning overnight') }}</a>
        @elseif ($task)
            <span class="text-xs text-fg-muted max-sm:w-full">Pilot: {{ lcfirst($task->statusLabel()) }}</span>
        @endif
        <x-lifna::badge>{{ $ticket['status'] }}</x-lifna::badge>
        {{-- The same width in every row, so the statuses line up whatever the action is. --}}
        <div class="flex items-center gap-1 max-sm:ml-auto sm:w-32">
            @if ($task && ! $waiting)
                <x-lifna::button size="sm" variant="secondary" class="max-sm:h-10 sm:w-24" :href="route('projects.tasks.show', [$project, $task])" :aria-label="'Open task: '.$ticket['title']">Open task</x-lifna::button>
            @elseif ($ticket['pickup_blocked'] ?? null)
                <span class="text-xs text-fg-muted" title="{{ $ticket['pickup_blocked']['title'] }}" data-pickup-blocked>{{ $ticket['pickup_blocked']['label'] }}<span class="sr-only">. {{ $ticket['pickup_blocked']['title'] }}</span></span>
            @else
                <x-lifna::button size="sm" class="max-sm:h-10 sm:w-24" :href="route('tasks.new', $pickUp)" :aria-label="'Pick up: '.$ticket['title']">Pick up</x-lifna::button>
                @unless ($waiting)
                    <x-lifna::dropdown :id="'ticket-'.md5($ticket['source'].$ticket['reference'])" icon="lucide:ellipsis" :ariaLabel="'More for '.$number" variant="ghost" size="sm" align="right" width="lg">
                        <x-lifna::dropdown-item icon="lucide:moon" :href="route('tasks.new', [...$pickUp, 'overnight' => 1])">Plan overnight at half price</x-lifna::dropdown-item>
                    </x-lifna::dropdown>
                @endunless
            @endif
        </div>
    </div>
</div>
