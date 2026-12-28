{{-- The ticket and its own status, kept apart from Pilot's state: the two can differ, and neither overwrites the other. --}}
<x-task.details-card :title="$task->external_url ? 'Ticket' : 'Source'" data-task-ticket collapsible :open="$errors->has('ticket')" :summary="$task->ticketRef() ?? $task->sourceLabel()">
    @if ($task->ticket_status)
        <x-slot:verdict><x-lifna::badge tone="neutral" data-ticket-status>{{ $task->ticket_status }}</x-lifna::badge></x-slot:verdict>
    @endif
    <dl class="space-y-3 px-3.5 py-2.5 text-sm">
        <div>
            <dt class="sr-only">Source</dt>
            <dd class="text-fg">
                @if ($task->external_url)
                    <a href="{{ $task->external_url }}" class="inline-flex items-center gap-1.5 font-medium text-accent-fg hover:underline" target="_blank" rel="noopener">@if ($mark = [\App\Models\Task::SOURCE_GITHUB_ISSUE => 'github', \App\Models\Task::SOURCE_GITLAB_ISSUE => 'gitlab', \App\Models\Task::SOURCE_JIRA => 'jira'][$task->source] ?? null)<span class="inline-flex text-fg"><x-lifna::brand-logo :brand="$mark" size="sm" /></span>@else<iconify-icon icon="lucide:external-link" aria-hidden="true"></iconify-icon>@endif {{ $task->sourceLabel() }}</a>
                @else
                    {{ $task->sourceLabel() }}
                @endif
            </dd>
            @if ($task->ticket_assignee)
                <dd class="mt-0.5 text-xs text-fg-muted">Assigned to {{ $task->ticket_assignee }}{{ $task->ticket_in_uat ? ', in UAT' : '' }}</dd>
            @endif
            @if ($task->external_url)
                <dd class="mt-1 text-xs text-fg-muted">The ticket keeps its own state, separate from Pilot's.</dd>
            @endif
            @if ($ticketDestinations['options'] !== [])
                @php($onlyChoice = count($ticketDestinations['options']) === 1 ? array_key_first($ticketDestinations['options']) : null)
                <dd class="mt-3">
                    <form method="POST" action="{{ route('projects.tasks.ticket.draft', [$project, $task]) }}" class="space-y-2" data-create-ticket data-busy-on-submit>
                        @csrf
                        @if ($onlyChoice)
                            <input type="hidden" name="destination" value="{{ $onlyChoice }}">
                        @else
                            <label for="ticket-destination" class="sr-only">Where to create the ticket</label>
                            <x-lifna::select id="ticket-destination" name="destination" required>
                                @foreach ($ticketDestinations['options'] as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </x-lifna::select>
                        @endif
                        <x-lifna::button type="submit" size="sm" variant="secondary" icon="lucide:ticket-plus">{{ $onlyChoice ? 'Create '.$ticketDestinations['options'][$onlyChoice] : 'Create ticket' }}</x-lifna::button>
                        @error('ticket')
                            <p class="text-xs text-danger-fg" role="alert">{{ $message }}</p>
                        @else
                            <p class="text-xs text-fg-muted">Tracks this task with the rest of your tickets. Pilot writes the description from the conversation and plan, and you check it before it's created. Pilot then keeps the ticket up to date as it would for one you picked up.</p>
                        @enderror
                    </form>
                </dd>
            @elseif ($ticketDestinations['link_jira'])
                <dd class="mt-2 text-xs text-fg-muted"><a href="{{ route('settings.jira') }}" class="font-medium text-accent-fg hover:underline">Link your Atlassian account</a> to create a Jira ticket for this task.</dd>
            @endif
        </div>
        @if ($ticketSuggestions->isNotEmpty())
            <div class="border-t border-line pt-3" data-ticket-suggestions-count="{{ $ticketSuggestions->count() }}">
                <dt class="text-xs font-medium text-fg-muted">Suggested updates</dt>
                <dd class="mt-1 text-fg">
                    @foreach ($ticketSuggestions as $suggestion)
                        <p class="flex items-start gap-1.5"><x-lifna::status-dot tone="warning" class="mt-1.5" /> <span>{{ $suggestion->summary() }}.</span></p>
                    @endforeach
                    <a href="#ticket-suggestions" data-lifna-drawer-close class="mt-1 inline-block !h-auto !w-auto text-xs font-medium text-accent-fg hover:underline">Answer in the conversation</a>
                </dd>
            </div>
        @endif
        @if ($jiraUpdate)
            <div data-jira-update="{{ $jiraUpdate['state'] }}" class="border-t border-line pt-3">
                <dt class="text-xs font-medium text-fg-muted">Jira updates</dt>
                <dd class="mt-1 text-fg">
                    @switch ($jiraUpdate['state'])
                        @case ('unlinked')
                            <p>Pilot won't change this ticket: the {{ $jiraUpdate['key'] }} Jira project isn't linked in your team's repository defaults.</p>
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
                    @if ($planNotPosted)
                        <p class="mt-1" data-plan-not-posted>{{ $planNotPosted['text'] }}</p>
                    @endif
                    @if ($testResultNotPosted)
                        <p class="mt-1" data-test-result-not-posted>{{ $testResultNotPosted }}</p>
                    @endif
                    @if ((in_array($jiraUpdate['state'], ['unlinked', 'off'], true) || ($planNotPosted['off'] ?? false)) && auth()->user()->can('update', $project))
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
                            <p class="mt-1 text-xs text-fg-muted">Posts any comments the ticket is missing. Its status isn't changed.</p>
                        </form>
                    @endif
                </dd>
            </div>
        @endif
    </dl>
</x-task.details-card>
