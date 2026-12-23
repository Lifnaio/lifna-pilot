<x-layouts.app :title="$ticket['key']">
    <x-lifna::page-header :title="$ticket['key'].' '.$ticket['summary']" :subtitle="$ticket['type'].' · '.$ticket['priority'].' priority · simulated Jira'"
        :breadcrumbs="[['label' => 'Simulated Jira', 'url' => route('demo.jira.site')], ['label' => $ticket['key']]]" />

    <div class="grid gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
            <x-lifna::card :level="2" title="Description">
                <p class="whitespace-pre-line text-sm text-fg">{{ $ticket['description'] }}</p>
            </x-lifna::card>
            <x-lifna::card :level="2" title="Comments">
                <ul class="space-y-3 text-sm">
                    @forelse ($ticket['comments'] as $comment)
                        <li class="border-b border-line pb-3 last:border-0"><p class="text-xs text-fg-muted">{{ $comment['author'] ?? 'Lifna Pilot' }}</p><p class="mt-1 whitespace-pre-line text-fg">{{ $comment['body'] ?? '' }}</p></li>
                    @empty
                        <li class="text-fg-muted">No comments yet.</li>
                    @endforelse
                </ul>
                <form method="POST" action="{{ route('demo.jira.ticket.comment', $ticket['key']) }}" class="mt-4 space-y-3 border-t border-line pt-4">
                    @csrf
                    <div>
                        <x-lifna::label for="author">Comment as</x-lifna::label>
                        <x-lifna::select id="author" name="author">
                            @foreach ($people as $key => $person)
                                <option value="{{ $key }}">{{ $person['name'] }}</option>
                            @endforeach
                        </x-lifna::select>
                    </div>
                    <div>
                        <x-lifna::label for="comment">Comment</x-lifna::label>
                        <x-lifna::textarea id="comment" name="comment" rows="3" required maxlength="2000" />
                    </div>
                    <x-lifna::button variant="secondary">Add comment</x-lifna::button>
                </form>
            </x-lifna::card>
        </div>
        <x-lifna::card :level="2" title="Details">
            <form method="POST" action="{{ route('demo.jira.ticket.update', $ticket['key']) }}" class="space-y-4">
                @csrf
                <div>
                    <x-lifna::label for="status">Status</x-lifna::label>
                    <x-lifna::select id="status" name="status">
                        @foreach ($statuses as $status)
                            <option value="{{ $status }}" @selected($status === $ticket['status'])>{{ $status }}</option>
                        @endforeach
                    </x-lifna::select>
                </div>
                <div>
                    <x-lifna::label for="assignee">Assignee</x-lifna::label>
                    <x-lifna::select id="assignee" name="assignee">
                        <option value="">Unassigned</option>
                        @foreach ($people as $key => $person)
                            <option value="{{ $key }}" @selected($key === $ticket['assignee'])>{{ $person['name'] }}</option>
                        @endforeach
                    </x-lifna::select>
                </div>
                <x-lifna::button variant="secondary">Save</x-lifna::button>
            </form>
        </x-lifna::card>
    </div>
</x-layouts.app>
