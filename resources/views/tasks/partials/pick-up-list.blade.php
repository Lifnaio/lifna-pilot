{{-- Loaded into New task by resources/js/lazy-fragment.js. --}}
@php
    $everyone = $result['scope'] === 'all';
    $me = auth()->user();
    $names = ['jira' => 'Jira', 'github' => 'GitHub', 'gitlab' => 'GitLab'];
@endphp
<div data-pick-up-list>
    @foreach ($result['errors'] as $message)
        <div class="border-b border-line px-4 py-3 sm:px-5"><x-lifna::alert tone="danger">{{ $message }}</x-lifna::alert></div>
    @endforeach
    @if ($result['jira'] === 'link_account')
        <p class="border-b border-line px-4 py-3 text-sm text-fg-muted sm:px-5">Link your Atlassian account in <a href="{{ route('settings.jira') }}" class="font-medium text-fg underline underline-offset-2">Jira settings</a> to see your Jira tickets.</p>
    @endif
    @if ($result['github'] === 'needs_username')
        <p class="border-b border-line px-4 py-3 text-sm text-fg-muted sm:px-5">Link your GitHub account in <a href="{{ route('settings.account') }}" class="font-medium text-fg underline underline-offset-2">Your account</a> to see issues assigned to you.</p>
    @endif
    @if ($result['gitlab'] === 'needs_token')
        <p class="border-b border-line px-4 py-3 text-sm text-fg-muted sm:px-5">Add your own GitLab token in <a href="{{ route('projects.repositories.create', $project) }}" class="font-medium text-fg underline underline-offset-2">Add repository</a> to see GitLab issues assigned to you.</p>
    @endif

    @if ($result['tickets'] !== [])
        <h2 class="px-4 pb-1 pt-3 text-xs font-medium text-fg-muted sm:px-5">{{ $text === '' ? 'Assigned to you' : ($everyone || \App\Services\Tasks\TicketReference::number($text) ? 'Matching tickets' : 'Matching tickets assigned to you') }}</h2>
        <ul class="divide-y divide-line">
            @foreach ($result['tickets'] as $ticket)
                @php
                    $task = $ticket['task']?->isWaitingForPickup() ? null : $ticket['task'];
                    $assignee = match (true) {
                        ! $everyone && $text === '' => 'You',
                        $ticket['source'] === 'jira' => $ticket['assignee'] ?? 'Unassigned',
                        default => $ticket['assignees'] === [] ? 'Unassigned' : '@'.implode(', @', $ticket['assignees']),
                    };
                    $note = match (true) {
                        $task !== null => 'Task: '.$task->statusLabel(),
                        $ticket['pickup_blocked'] !== null => $ticket['pickup_blocked']['label'],
                        $ticket['task'] !== null => $ticket['task']->statusLabel(),
                        default => null,
                    };
                    $href = $task
                        ? route('projects.tasks.show', [$project, $task])
                        : route('tasks.new', array_filter(['source' => $ticket['source'], 'q' => $ticket['reference'], 'repository' => $repository?->id]));
                @endphp
                <li data-ticket="{{ $ticket['reference'] }}">
                    <a href="{{ $href }}" class="flex items-start gap-3 px-4 py-3 hover:bg-subtle focus-visible:outline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-accent sm:items-center sm:px-5">
                        <x-lifna::brand-logo :brand="$ticket['source']" :label="$names[$ticket['source']]" />
                        <span class="min-w-0 flex-1">
                            <span class="block text-sm font-medium text-fg [overflow-wrap:anywhere] sm:truncate">{{ $ticket['title'] }}</span>
                            <span class="mt-0.5 block text-xs text-fg-muted [overflow-wrap:anywhere]"><span class="font-mono">{{ $ticket['source'] === 'jira' ? $ticket['reference'] : '#'.$ticket['number'] }}</span>@if ($ticket['repository']) · {{ $ticket['repository'] }}@endif · {{ $assignee }}@if ($ticket['updated']) · <span class="whitespace-nowrap">{{ $ticket['updated']->diffForHumans() }}</span>@endif</span>
                            <span class="mt-1.5 flex flex-wrap items-center gap-2 sm:hidden"><x-lifna::badge :tone="$ticket['tone']">{{ $ticket['status'] }}</x-lifna::badge>@if ($note)<span class="text-xs text-fg-muted">{{ $note }}</span>@endif</span>
                        </span>
                        <span class="flex flex-shrink-0 items-center gap-3 max-sm:hidden">
                            @if ($note)<span class="text-xs text-fg-muted">{{ $note }}</span>@endif
                            <x-lifna::badge :tone="$ticket['tone']">{{ $ticket['status'] }}</x-lifna::badge>
                        </span>
                        <iconify-icon icon="{{ $task ? 'lucide:message-square-text' : 'lucide:chevron-right' }}" class="mt-0.5 flex-shrink-0 text-base text-fg-muted sm:mt-0" aria-hidden="true"></iconify-icon>
                    </a>
                </li>
            @endforeach
        </ul>
    @elseif ($result['errors'] === [])
        <x-lifna::empty-state icon="{{ $text === '' ? 'lucide:circle-check' : 'lucide:search' }}" :title="$text === '' ? 'Nothing assigned to you' : 'No tickets match'"
            :description="$text === '' ? 'Search for a ticket, or paste a link to one.' : ($everyone ? 'Try other words, or paste a link to the ticket.' : 'Only tickets assigned to you are searched. Paste a link to open another one.')" />
    @endif

    @if ($result['limited'] || array_filter($result['more']))
        <p class="border-t border-line px-4 py-3 text-xs text-fg-muted sm:px-5" data-pick-up-more>
            {{ $result['limited'] ? 'Pilot looks through '.\App\Services\Tasks\TicketBacklog::MAX_REPOSITORIES.' repositories at a time. ' : 'Only the most recent tickets are shown. ' }}Search, or paste a link to find another ticket.
        </p>
    @endif
</div>
