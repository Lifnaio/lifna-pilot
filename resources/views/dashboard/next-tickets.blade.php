{{-- Loaded into the Overview by resources/js/lazy-fragment.js. --}}
<div data-next-tickets>
    @foreach ($errors as $message)
        <div class="border-b border-line px-6 py-4"><x-lifna::alert tone="danger">{{ $message }}</x-lifna::alert></div>
    @endforeach

    @if ($jira === 'link_account')
        <p class="border-b border-line px-6 py-3 text-sm text-fg-muted">
            Link your Atlassian account in <a href="{{ route('settings.jira') }}" class="font-medium text-accent-fg hover:underline">Jira settings</a> to see your Jira tickets here.
        </p>
    @endif
    @if ($github)
        <p class="border-b border-line px-6 py-3 text-sm text-fg-muted">
            Add your GitHub username on the <a href="{{ route('projects.tickets', $github) }}" class="font-medium text-accent-fg hover:underline">Tickets tab</a> to see GitHub issues assigned to you.
        </p>
    @endif

    @forelse ($tickets as $ticket)
        @include('projects.partials.ticket-row', ['project' => $ticket['project'], 'repository' => $ticket['repository']])
    @empty
        @if ($errors === [])
            <p class="px-6 py-4 text-sm text-fg-muted">
                {{ $projects === 0 ? 'Add a repository to see tickets you can pick up.' : 'Nothing assigned to you is waiting to be picked up.' }}
            </p>
        @endif
    @endforelse

    @if ($total > count($tickets))
        <p class="border-t border-line px-6 py-3 text-center text-sm text-fg-muted" data-more-tickets>
            @if ($more ?? null)
                <x-lifna::link :href="$more">{{ trans_choice('{1} See 1 more ticket|[2,*] See :count more tickets', $total - count($tickets)) }}</x-lifna::link>
            @else
                {{ trans_choice('{1} 1 more ticket|[2,*] :count more tickets', $total - count($tickets)) }}
            @endif
        </p>
    @endif
</div>
