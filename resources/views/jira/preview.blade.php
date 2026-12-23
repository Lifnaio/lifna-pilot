{{-- A Jira ticket preview, loaded into the Tickets tab's dialog. Everything from Jira is untrusted, so it is only ever escaped text. --}}
<div data-jira-preview-body="{{ $key }}">
    @if ($error)
        <div class="p-6">
            <x-lifna::alert tone="danger">{{ $error }}</x-lifna::alert>
        </div>
    @else
        <div class="space-y-5 p-6">
            <div class="flex flex-wrap items-center gap-2 text-xs text-fg-muted">
                <x-lifna::brand-logo brand="jira" size="sm" />
                <span class="font-mono">{{ $issue['key'] }}</span>
                @if ($issue['type'] !== '') <span>· {{ $issue['type'] }}</span> @endif
                <x-lifna::badge :tone="match ($issue['status_category']) { 'done' => 'success', 'indeterminate' => 'info', default => 'neutral' }">{{ $issue['status'] ?: 'Unknown' }}</x-lifna::badge>
            </div>

            <h3 class="text-lg font-semibold text-fg" data-jira-preview-title>{{ $issue['summary'] ?: $issue['key'] }}</h3>

            <dl class="grid grid-cols-2 gap-x-6 gap-y-2 text-sm sm:grid-cols-4">
                <div><dt class="text-xs text-fg-muted">Assignee</dt><dd class="text-fg">{{ $issue['assignee'] ?? 'Unassigned' }}</dd></div>
                <div><dt class="text-xs text-fg-muted">Reporter</dt><dd class="text-fg">{{ $issue['reporter'] ?? 'Unknown' }}</dd></div>
                <div><dt class="text-xs text-fg-muted">Priority</dt><dd class="text-fg">{{ $issue['priority'] ?? 'None' }}</dd></div>
                <div><dt class="text-xs text-fg-muted">Updated</dt><dd class="text-fg">{{ $issue['updated'] ? \Illuminate\Support\Carbon::parse($issue['updated'])->diffForHumans() : 'Unknown' }}</dd></div>
            </dl>

            @if ($issue['labels'] !== [])
                <div class="flex flex-wrap gap-1.5" data-jira-preview-labels>
                    @foreach ($issue['labels'] as $label)
                        <x-lifna::badge tone="neutral">{{ $label }}</x-lifna::badge>
                    @endforeach
                </div>
            @endif

            <div>
                <h3 class="mb-1.5 text-xs font-semibold uppercase tracking-wide text-fg-muted">Description</h3>
                @if ($issue['description'] === '')
                    <p class="text-sm text-fg-muted">The ticket has no description.</p>
                @else
                    <div class="whitespace-pre-line break-words rounded-control bg-subtle p-4 text-sm leading-relaxed text-fg" data-jira-preview-description>{{ $issue['description'] }}</div>
                @endif
            </div>

            @if ($issue['links'] !== [])
                <div data-jira-preview-links>
                    <h3 class="mb-1.5 text-xs font-semibold uppercase tracking-wide text-fg-muted">Links</h3>
                    <ul class="space-y-1 text-sm">
                        @foreach ($issue['links'] as $link)
                            <li class="flex min-w-0 items-center gap-2">
                                <iconify-icon icon="lucide:link-2" class="flex-shrink-0 text-fg-subtle"></iconify-icon>
                                <a href="{{ $link['url'] }}" target="_blank" rel="noopener noreferrer nofollow" class="truncate text-accent-fg hover:underline" title="{{ $link['url'] }}">{{ mb_strlen($link['text']) >= 6 ? $link['text'] : $link['url'] }}</a>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if ($issue['attachments'] !== [])
                <div data-jira-preview-attachments>
                    <h3 class="mb-1.5 text-xs font-semibold uppercase tracking-wide text-fg-muted">Attachments</h3>
                    <ul class="space-y-1 text-sm text-fg-muted">
                        @foreach ($issue['attachments'] as $file)
                            <li class="flex min-w-0 items-center gap-2">
                                <iconify-icon icon="lucide:paperclip" class="flex-shrink-0 text-fg-subtle"></iconify-icon>
                                <a href="{{ $project->organisation->jira_site_url }}/secure/attachment/{{ $file['id'] }}/{{ rawurlencode($file['filename']) }}" target="_blank" rel="noopener noreferrer" class="truncate text-accent-fg hover:underline">{{ $file['filename'] }}</a>
                                <span class="flex-shrink-0 text-xs text-fg-muted">{{ \Illuminate\Support\Number::fileSize($file['size']) }}</span>
                            </li>
                        @endforeach
                    </ul>
                    <p class="mt-1 text-xs text-fg-muted">Files open in Jira. Pilot doesn't keep a copy.</p>
                </div>
            @endif
        </div>

        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line bg-subtle/60 px-6 py-4">
            <x-lifna::button size="sm" variant="ghost" icon="lucide:external-link" :href="$issue['url']" target="_blank" rel="noopener">Open in Jira</x-lifna::button>
            @if ($issue['task']?->isWaitingForPickup())
                <form method="POST" action="{{ route('projects.jira.store', $project) }}" class="flex flex-wrap items-center gap-2" data-jira-preview-pickup>
                    @csrf
                    @if ($repository)<input type="hidden" name="repository_id" value="{{ $repository->id }}">@endif
                    <input type="hidden" name="key" value="{{ $issue['key'] }}">
                    <x-lifna::button size="sm" variant="ghost" icon="lucide:eye" :href="route('projects.tasks.show', [$project, $issue['task']])">{{ $issue['task']->needs_design !== null ? 'Needs design' : 'Planned overnight' }}</x-lifna::button>
                    <x-lifna::button size="sm" icon="lucide:hand">Pick up</x-lifna::button>
                </form>
            @elseif ($issue['task'])
                <x-lifna::button size="sm" variant="secondary" icon="lucide:message-square-text" :href="route('projects.tasks.show', [$project, $issue['task']])">Already a task · {{ $issue['task']->statusLabel() }}</x-lifna::button>
            @else
                <form method="POST" action="{{ route('projects.jira.store', $project) }}" class="flex flex-wrap items-center gap-2" data-jira-preview-pickup>
                    @csrf
                    @if ($repository)<input type="hidden" name="repository_id" value="{{ $repository->id }}">@endif
                    <input type="hidden" name="key" value="{{ $issue['key'] }}">
                    <span class="text-xs text-fg-muted">{{ ($goesTo = $issue['routed'] ?? $repository) ? 'Goes to '.$goesTo->full_name : 'You choose the repository next' }}</span>
                    <x-lifna::button size="sm" icon="lucide:hand">Pick up</x-lifna::button>
                    <x-lifna::button size="sm" variant="ghost" icon="lucide:moon" name="overnight" value="1" title="Pick up now and plan overnight at half price">Overnight</x-lifna::button>
                </form>
            @endif
        </div>
    @endif
</div>
