{{-- Loaded into the project overview by resources/js/lazy-fragment.js. --}}
<div data-next-tickets>
    @foreach ($errors as $message)
        <div class="border-b border-line px-6 py-4"><x-lifna::alert tone="danger">{{ $message }}</x-lifna::alert></div>
    @endforeach

    @if ($jira === 'link_account')
        <p class="border-b border-line px-6 py-3 text-sm text-fg-muted">
            Link your Atlassian account in <a href="{{ route('settings.jira') }}" class="font-medium text-accent-fg hover:underline">Jira settings</a> to see your Jira tickets here.
        </p>
    @endif
    @if ($github === 'needs_username')
        <p class="border-b border-line px-6 py-3 text-sm text-fg-muted">
            Add your GitHub username on the <a href="{{ route('projects.tickets', $project) }}" class="font-medium text-accent-fg hover:underline">Tickets tab</a> to see GitHub issues assigned to you.
        </p>
    @endif

    @forelse ($tickets as $ticket)
        @include('projects.partials.ticket-row')
    @empty
        @if ($errors === [])
            <p class="px-6 py-4 text-sm text-fg-muted">
                Nothing assigned to you is waiting to be picked up. <a href="{{ route('projects.tickets', $project) }}" class="font-medium text-accent-fg hover:underline">Browse all tickets</a>
            </p>
        @endif
    @endforelse

    @if ($total > count($tickets))
        <a href="{{ route('projects.tickets', $project) }}" class="flex items-center justify-center gap-1 border-t border-line px-6 py-3 text-sm font-medium text-accent-fg hover:bg-subtle">
            {{ $total - count($tickets) }} more on the Tickets tab <iconify-icon icon="lucide:arrow-right"></iconify-icon>
        </a>
    @endif
</div>
