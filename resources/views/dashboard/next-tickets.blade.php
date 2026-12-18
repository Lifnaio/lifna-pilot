{{-- Loaded into the Overview by resources/js/lazy-fragment.js. --}}
<div data-next-tickets>
    @foreach ($errors as $message)
        <div class="border-b border-slate-100 px-6 py-4"><x-lifna::alert tone="danger">{{ $message }}</x-lifna::alert></div>
    @endforeach

    @if ($jira === 'link_account')
        <p class="border-b border-slate-100 px-6 py-3 text-sm text-slate-600">
            Link your Atlassian account in <a href="{{ route('settings.jira') }}" class="font-medium text-purple-700 hover:underline">Jira settings</a> to see your Jira tickets here.
        </p>
    @endif
    @if ($github)
        <p class="border-b border-slate-100 px-6 py-3 text-sm text-slate-600">
            Add your GitHub username on the <a href="{{ route('projects.tickets', $github) }}" class="font-medium text-purple-700 hover:underline">Tickets tab</a> to see GitHub issues assigned to you.
        </p>
    @endif

    @forelse ($tickets as $ticket)
        @include('projects.partials.ticket-row', ['project' => $ticket['project'], 'repository' => $ticket['repository']])
    @empty
        @if ($errors === [])
            <p class="px-6 py-4 text-sm text-slate-500">
                {{ $projects === 0 ? 'Add a repository to a project to see tickets you can pick up.' : 'Nothing assigned to you is waiting to be picked up.' }}
            </p>
        @endif
    @endforelse

    @if ($total > count($tickets))
        <p class="border-t border-slate-100 px-6 py-3 text-center text-sm text-slate-500" data-more-tickets>
            {{ trans_choice('{1} 1 more ticket|[2,*] :count more tickets', $total - count($tickets)) }} on your projects' Tickets tabs
        </p>
    @endif
</div>
