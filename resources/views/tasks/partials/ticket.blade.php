{{-- The ticket and its own status, kept apart from Pilot's state: the two can differ, and neither overwrites the other. --}}
<x-task.details-card :title="$task->external_url ? 'Ticket' : 'Source'" data-task-ticket>
    @if ($task->ticket_status)
        <x-slot:verdict><x-lifna::badge tone="neutral" data-ticket-status>{{ $task->ticket_status }}</x-lifna::badge></x-slot:verdict>
    @endif
    <dl class="space-y-3 px-3.5 py-2.5 text-sm">
        <div>
            <dt class="sr-only">Source</dt>
            <dd class="text-fg">
                @if ($task->external_url)
                    <a href="{{ $task->external_url }}" class="inline-flex items-center gap-1.5 font-medium text-accent-fg hover:underline" target="_blank" rel="noopener"><iconify-icon icon="lucide:external-link" aria-hidden="true"></iconify-icon> {{ $task->sourceLabel() }}</a>
                @else
                    {{ $task->sourceLabel() }}
                @endif
            </dd>
            @if ($task->ticket_assignee)
                <dd class="mt-0.5 text-xs text-fg-muted">Assigned to {{ $task->ticket_assignee }}{{ $task->ticket_in_uat ? ', in UAT' : '' }}</dd>
            @endif
            @if ($task->external_url)
                <dd class="mt-1 text-xs text-fg-muted">The ticket keeps its own state. Pilot only suggests updates.</dd>
            @endif
        </div>
        @if ($ticketSuggestions->isNotEmpty())
            <div class="border-t border-line pt-3" data-ticket-suggestions-count="{{ $ticketSuggestions->count() }}">
                <dt class="text-xs font-medium text-fg-muted">Suggested updates</dt>
                <dd class="mt-1 text-fg">
                    @foreach ($ticketSuggestions as $suggestion)
                        <p class="flex items-start gap-1.5"><x-lifna::status-dot tone="warning" class="mt-1.5" /> <span>{{ $suggestion->summary() }}.</span></p>
                    @endforeach
                    <a href="#ticket-suggestions" data-lifna-drawer-close class="mt-1 inline-block text-xs font-medium text-accent-fg hover:underline">Answer in the conversation</a>
                </dd>
            </div>
        @endif
        @if ($jiraUpdate)
            <div data-jira-update="{{ $jiraUpdate['state'] }}" class="border-t border-line pt-3">
                <dt class="text-xs font-medium text-fg-muted">Jira updates</dt>
                <dd class="mt-1 text-fg">
                    @switch ($jiraUpdate['state'])
                        @case ('unlinked')
                            <p>Pilot won't change this ticket: the {{ $jiraUpdate['key'] }} Jira project isn't linked to this project.</p>
                            @break
                        @case ('off')
                            <p>Pilot won't change this ticket: no status moves or comments are chosen for {{ $jiraUpdate['key'] }}.</p>
                            @break
                        @case ('waiting')
                            <p>Nothing sent to Jira yet.</p>
                            @break
                        @case ('failed')
                            <p class="flex items-start gap-1.5 text-danger-fg"><iconify-icon icon="lucide:triangle-alert" class="mt-0.5 shrink-0" aria-hidden="true"></iconify-icon> <span>{{ $jiraUpdate['text'] }}</span></p>
                            <p class="text-xs text-fg-muted">{{ $jiraUpdate['at']->diffForHumans() }}</p>
                            @break
                        @default
                            <p class="flex items-start gap-1.5"><iconify-icon icon="lucide:check" class="mt-0.5 shrink-0 text-success-fg" aria-hidden="true"></iconify-icon> <span>{{ $jiraUpdate['text'] }}</span></p>
                            <p class="text-xs text-fg-muted">{{ $jiraUpdate['at']->diffForHumans() }}</p>
                    @endswitch
                    @if (in_array($jiraUpdate['state'], ['unlinked', 'off'], true) && auth()->user()->can('update', $project))
                        <a href="{{ route('projects.settings', $project) }}#jira" class="text-xs font-medium text-accent-fg hover:underline">Choose Jira updates in Settings</a>
                    @endif
                    @if ($canMoveToUat && $canApprove)
                        <form method="POST" action="{{ route('projects.tasks.jira.uat', [$project, $task]) }}" class="mt-3" data-move-to-uat>
                            @csrf
                            <x-lifna::button type="submit" size="sm" icon="lucide:flask-conical">Move to UAT</x-lifna::button>
                            <p class="mt-1 text-xs text-fg-muted">Moves {{ $task->external_id }} on for testers when you're ready. Pilot doesn't do this on its own.</p>
                        </form>
                    @endif
                    @if (in_array($jiraUpdate['state'], ['waiting', 'done', 'failed'], true) && $canApprove)
                        <form method="POST" action="{{ route('projects.tasks.jira', [$project, $task]) }}" class="mt-3">
                            @csrf
                            <x-lifna::button type="submit" variant="secondary" size="sm" icon="lucide:send">Send to Jira</x-lifna::button>
                            <p class="mt-1 text-xs text-fg-muted">Brings the ticket up to date with this task. Comments already posted aren't posted again.</p>
                        </form>
                    @endif
                </dd>
            </div>
        @endif
    </dl>
</x-task.details-card>
