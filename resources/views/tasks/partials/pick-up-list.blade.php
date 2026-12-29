{{-- Loaded into New task by resources/js/lazy-fragment.js. --}}
@php
    $everyone = $result['scope'] === 'all';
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
        <ul>
            @foreach ($result['tickets'] as $ticket)
                <li class="border-t border-line first:border-t-0">@include('projects.partials.ticket-row', ['project' => $project, 'repository' => $repository])</li>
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
