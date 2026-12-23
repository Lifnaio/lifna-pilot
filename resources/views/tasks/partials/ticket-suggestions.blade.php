{{-- Pilot never moves a ticket by itself: each move waits here for a person, and so do comments on most workflows (A46, A69). --}}
@foreach ($ticketSuggestions as $suggestion)
    <x-task.decision kicker="Suggested ticket update" :title="'Update '.$task->external_id.' in Jira?'" :label="'Update '.$task->external_id.' in Jira: '.$suggestion->summary()"
        :lead="$suggestion->summary().'. Suggested for “'.lcfirst(\App\Models\JiraProjectLink::STAGES[$suggestion->stage] ?? $suggestion->stage).'”. Nothing changes in Jira until you accept, and Pilot\'s own state carries on either way.'"
        class="{{ $class ?? '' }}" data-ticket-suggestion="{{ $suggestion->id }}">
        <x-slot:actions>
            @if ($canAnswerSuggestions)
                <form method="POST" action="{{ route('projects.tasks.ticket-suggestions.accept', [$project, $task, $suggestion]) }}">
                    @csrf
                    <x-lifna::button icon="lucide:check" class="max-sm:h-10" data-suggestion-accept>Accept</x-lifna::button>
                </form>
                <x-lifna::button variant="secondary" icon="lucide:pencil" class="max-sm:h-10" :href="route('projects.tasks.ticket-suggestions.edit', [$project, $task, $suggestion])">Change</x-lifna::button>
                <form method="POST" action="{{ route('projects.tasks.ticket-suggestions.decline', [$project, $task, $suggestion]) }}">
                    @csrf
                    <x-lifna::button variant="ghost" class="max-sm:h-10" data-suggestion-decline>Leave it as it is</x-lifna::button>
                </form>
            @else
                <p class="text-xs text-fg-muted">Someone who can start tasks can accept or decline this.</p>
            @endif
        </x-slot:actions>
    </x-task.decision>
@endforeach
