@if ($tickets['items'] !== [] || $tickets['failed'])
    <x-search.group id="search-tickets" title="Tickets to pick up">
        @foreach ($tickets['items'] as $ticket)
            <x-search.option :id="'search-ticket-'.$loop->index" :href="route('tasks.new', ['source' => $ticket['source'], 'q' => $ticket['reference']])" icon="lucide:ticket"
                :hint="$ticket['source'] === 'jira' ? $ticket['reference'] : '#'.$ticket['number']"
                :detail="implode(' · ', array_filter([$ticket['pickup_blocked']['label'] ?? $ticket['status'], $ticket['source'] === 'jira' ? null : $ticket['repository']]))">{{ $ticket['title'] }}</x-search.option>
        @endforeach
        @if ($tickets['failed'])
            <p class="px-2.5 py-1.5 text-xs text-fg-muted">Some tickets couldn't be searched. Open New task to see why.</p>
        @endif
        @if ($tickets['more'] || $tickets['failed'])
            <x-search.option id="search-tickets-more" :href="route('tasks.new', ['q' => $term])" icon="lucide:search">Search tickets for “{{ $term }}” in New task</x-search.option>
        @endif
    </x-search.group>
@endif
