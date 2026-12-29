{{-- Loaded into the Overview by resources/js/lazy-fragment.js. --}}
<div data-next-tickets>
    @foreach ($errors as $message)
        <div class="border-b border-line px-6 py-4"><x-lifna::alert tone="danger">{{ $message }}</x-lifna::alert></div>
    @endforeach

    @php
        $setup = $jira === 'link_account' || $github;
        $pad = $tickets === [] ? 'px-4' : 'px-6'; // lined up with the ticket rows when there are any
    @endphp
    @if ($jira === 'link_account')
        <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-3 border-b border-line {{ $pad }} py-3 last:border-b-0">
            <p class="min-w-0 flex-[1_1_18rem] text-sm text-fg-muted">Link your Atlassian account to see Jira tickets assigned to you.</p>
            <x-lifna::button :href="route('settings.jira')" size="sm" variant="secondary"><x-lifna::brand-logo brand="jira" size="xs" class="-ml-0.5" />Link account</x-lifna::button>
        </div>
    @endif
    @if ($github)
        <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-3 border-b border-line {{ $pad }} py-3 last:border-b-0">
            <p class="min-w-0 flex-[1_1_18rem] text-sm text-fg-muted">Add your GitHub username to see issues assigned to you.</p>
            <x-lifna::button :href="route('projects.tickets', $github)" size="sm" variant="secondary"><x-lifna::brand-logo brand="github" size="xs" class="-ml-0.5" />Add username</x-lifna::button>
        </div>
    @endif

    @forelse ($tickets as $ticket)
        <div class="border-t border-line first:border-t-0">@include('projects.partials.ticket-row', ['project' => $ticket['project'], 'repository' => null])</div>
    @empty
        @if ($errors === [] && ! $setup)
            <p class="px-4 py-3 text-sm text-fg-muted">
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
