{{-- A Jira ticket preview, loaded into the Tickets tab's dialog. Everything from Jira is untrusted, so it is only ever escaped text. --}}
<div data-jira-preview-body="{{ $key }}">
    @if ($error)
        <div class="p-6">
            <x-lifna::alert tone="danger">{{ $error }}</x-lifna::alert>
        </div>
    @else
        <div class="space-y-5 p-6">
            <div class="flex flex-wrap items-center gap-2 pr-10 text-xs text-slate-500">
                <iconify-icon icon="lucide:ticket" class="text-base text-slate-400"></iconify-icon>
                <span class="font-mono">{{ $issue['key'] }}</span>
                @if ($issue['type'] !== '') <span>· {{ $issue['type'] }}</span> @endif
                <x-lifna::badge :tone="match ($issue['status_category']) { 'done' => 'success', 'indeterminate' => 'info', default => 'neutral' }">{{ $issue['status'] ?: 'Unknown' }}</x-lifna::badge>
            </div>

            <h2 class="pr-10 text-lg font-semibold text-slate-900" data-jira-preview-title>{{ $issue['summary'] ?: $issue['key'] }}</h2>

            <dl class="grid grid-cols-2 gap-x-6 gap-y-2 text-sm sm:grid-cols-4">
                <div><dt class="text-xs text-slate-500">Assignee</dt><dd class="text-slate-800">{{ $issue['assignee'] ?? 'Unassigned' }}</dd></div>
                <div><dt class="text-xs text-slate-500">Reporter</dt><dd class="text-slate-800">{{ $issue['reporter'] ?? 'Unknown' }}</dd></div>
                <div><dt class="text-xs text-slate-500">Priority</dt><dd class="text-slate-800">{{ $issue['priority'] ?? 'None' }}</dd></div>
                <div><dt class="text-xs text-slate-500">Updated</dt><dd class="text-slate-800">{{ $issue['updated'] ? \Illuminate\Support\Carbon::parse($issue['updated'])->diffForHumans() : 'Unknown' }}</dd></div>
            </dl>

            @if ($issue['labels'] !== [])
                <div class="flex flex-wrap gap-1.5" data-jira-preview-labels>
                    @foreach ($issue['labels'] as $label)
                        <x-lifna::badge tone="neutral">{{ $label }}</x-lifna::badge>
                    @endforeach
                </div>
            @endif

            <div>
                <h3 class="mb-1.5 text-xs font-semibold uppercase tracking-wide text-slate-500">Description</h3>
                @if ($issue['description'] === '')
                    <p class="text-sm text-slate-500">The ticket has no description.</p>
                @else
                    <div class="whitespace-pre-line break-words rounded-lg bg-slate-50 p-4 text-sm leading-relaxed text-slate-800" data-jira-preview-description>{{ $issue['description'] }}</div>
                @endif
            </div>

            @if ($issue['links'] !== [])
                <div data-jira-preview-links>
                    <h3 class="mb-1.5 text-xs font-semibold uppercase tracking-wide text-slate-500">Links</h3>
                    <ul class="space-y-1 text-sm">
                        @foreach ($issue['links'] as $link)
                            <li class="flex min-w-0 items-center gap-2">
                                <iconify-icon icon="lucide:link-2" class="flex-shrink-0 text-slate-400"></iconify-icon>
                                <a href="{{ $link['url'] }}" target="_blank" rel="noopener noreferrer nofollow" class="truncate text-purple-700 hover:underline" title="{{ $link['url'] }}">{{ mb_strlen($link['text']) >= 6 ? $link['text'] : $link['url'] }}</a>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if ($issue['attachments'] !== [])
                <div data-jira-preview-attachments>
                    <h3 class="mb-1.5 text-xs font-semibold uppercase tracking-wide text-slate-500">Attachments</h3>
                    <ul class="space-y-1 text-sm text-slate-700">
                        @foreach ($issue['attachments'] as $file)
                            <li class="flex min-w-0 items-center gap-2">
                                <iconify-icon icon="lucide:paperclip" class="flex-shrink-0 text-slate-400"></iconify-icon>
                                <a href="{{ $project->organisation->jira_site_url }}/secure/attachment/{{ $file['id'] }}/{{ rawurlencode($file['filename']) }}" target="_blank" rel="noopener noreferrer" class="truncate text-purple-700 hover:underline">{{ $file['filename'] }}</a>
                                <span class="flex-shrink-0 text-xs text-slate-500">{{ \Illuminate\Support\Number::fileSize($file['size']) }}</span>
                            </li>
                        @endforeach
                    </ul>
                    <p class="mt-1 text-xs text-slate-500">Files open in Jira. Pilot doesn't keep a copy.</p>
                </div>
            @endif
        </div>

        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 bg-slate-50/60 px-6 py-4">
            <x-lifna::button size="sm" variant="ghost" icon="lucide:external-link" :href="$issue['url']" target="_blank" rel="noopener">Open in Jira</x-lifna::button>
            @if ($issue['task']?->isWaitingForPickup())
                <form method="POST" action="{{ route('projects.jira.store', $project) }}" class="flex flex-wrap items-center gap-2" data-jira-preview-pickup>
                    @csrf
                    <input type="hidden" name="repository_id" value="{{ $repository->id }}">
                    <input type="hidden" name="key" value="{{ $issue['key'] }}">
                    <x-lifna::button size="sm" variant="ghost" icon="lucide:eye" :href="route('projects.tasks.show', [$project, $issue['task']])">{{ $issue['task']->needs_design !== null ? 'Needs design' : 'Planned overnight' }}</x-lifna::button>
                    <x-lifna::button size="sm" icon="lucide:hand">Pick up</x-lifna::button>
                </form>
            @elseif ($issue['task'])
                <x-lifna::button size="sm" variant="secondary" icon="lucide:message-square-text" :href="route('projects.tasks.show', [$project, $issue['task']])">Already a task · {{ $issue['task']->statusLabel() }}</x-lifna::button>
            @else
                <form method="POST" action="{{ route('projects.jira.store', $project) }}" class="flex flex-wrap items-center gap-2" data-jira-preview-pickup>
                    @csrf
                    <input type="hidden" name="repository_id" value="{{ $repository->id }}">
                    <input type="hidden" name="key" value="{{ $issue['key'] }}">
                    <span class="text-xs text-slate-500">Goes to {{ ($issue['routed'] ?? $repository)->full_name }}</span>
                    <x-lifna::button size="sm" icon="lucide:hand">Pick up</x-lifna::button>
                    <x-lifna::button size="sm" variant="ghost" icon="lucide:moon" name="overnight" value="1" title="Pick up now and plan overnight at half price">Overnight</x-lifna::button>
                </form>
            @endif
        </div>
    @endif
</div>
