{{-- Pilot never changes a ticket by itself on this workflow: each update waits here for a person (A46). --}}
@foreach ($ticketSuggestions as $suggestion)
    <section class="{{ $class ?? '' }} rounded-card border border-line bg-surface shadow-surface" aria-label="Suggested ticket update" data-ticket-suggestion="{{ $suggestion->id }}">
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 pt-3">
            <h3 class="text-sm font-semibold text-fg">Update {{ $task->external_id }}?</h3>
            <x-lifna::badge tone="warning">Suggestion</x-lifna::badge>
        </div>
        <p class="px-4 pt-1 text-sm text-fg">{{ $suggestion->summary() }}.</p>
        <p class="px-4 pt-0.5 text-xs text-fg-muted">For "{{ lcfirst(\App\Models\JiraProjectLink::STAGES[$suggestion->stage] ?? $suggestion->stage) }}". Nothing changes in Jira until you accept. Pilot's own state carries on either way.</p>
        @if ($canAnswerSuggestions)
            <div class="flex flex-wrap items-center gap-2 px-4 pb-3 pt-3">
                <form method="POST" action="{{ route('projects.tasks.ticket-suggestions.accept', [$project, $task, $suggestion]) }}">
                    @csrf
                    <x-lifna::button size="sm" icon="lucide:check" data-suggestion-accept>Accept</x-lifna::button>
                </form>
                <x-lifna::button size="sm" variant="secondary" icon="lucide:pencil" :href="route('projects.tasks.ticket-suggestions.edit', [$project, $task, $suggestion])">Change</x-lifna::button>
                <form method="POST" action="{{ route('projects.tasks.ticket-suggestions.decline', [$project, $task, $suggestion]) }}">
                    @csrf
                    <x-lifna::button size="sm" variant="ghost" data-suggestion-decline>Decline</x-lifna::button>
                </form>
            </div>
        @else
            <p class="px-4 pb-3 pt-2 text-xs text-fg-muted">Someone who can start tasks can accept or decline this.</p>
        @endif
    </section>
@endforeach
