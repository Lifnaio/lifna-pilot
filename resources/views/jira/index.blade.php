<x-layouts.app title="Pick up a Jira ticket">
    <x-lifna::page-header title="Pick up a Jira ticket" :subtitle="$project->name"
        :breadcrumbs="[['label' => 'Repositories', 'url' => route('repositories.index')], ['label' => $project->name, 'url' => route('projects.show', $project)], ['label' => 'Jira']]" />

    <div class="max-w-4xl space-y-4">
        @if (! $configured || ! $organisation->hasJiraSite() || ! $connection)
            <x-lifna::card>
                <x-lifna::empty-state icon="lucide:ticket"
                    :title="! $organisation->hasJiraSite() ? 'Jira isn\'t connected to this team' : 'Link your Atlassian account'"
                    :description="! $organisation->hasJiraSite() ? 'An owner or admin connects the team\'s Jira site first. Then each person links their own Atlassian account.' : 'Pilot searches Jira as you, so you only see tickets your Jira account can see.'" />
                <div class="-mt-6 pb-8 text-center">
                    <x-lifna::button :href="route('settings.jira')" icon="lucide:settings">Jira settings</x-lifna::button>
                </div>
                @if ($error)
                    <div class="px-6 pb-6"><x-lifna::alert tone="danger">{{ $error }}</x-lifna::alert></div>
                @endif
            </x-lifna::card>
        @elseif (! $repository)
            <x-lifna::card>
                <x-lifna::empty-state icon="lucide:github" title="No repositories yet" description="Add a GitHub repository to this group first, then pick up Jira tickets as tasks." />
            </x-lifna::card>
        @else
            <form method="GET" action="{{ route('projects.jira.index', $project) }}" class="flex flex-wrap items-end gap-3">
                @if ($canSeeAll)
                    <div>
                        <x-lifna::label for="scope">Show</x-lifna::label>
                        <select id="scope" name="scope" class="rounded-control border-line-control text-sm shadow-surface focus:border-accent focus:ring-accent">
                            @foreach (\App\Services\Tasks\JiraIssueImporter::SCOPES as $value => $label)
                                <option value="{{ $value }}" @selected($filters['scope'] === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <div>
                    <x-lifna::label for="jira-project">Jira project</x-lifna::label>
                    @if ($jiraProjects !== [])
                        {{-- Submits straight away so the Status list below shows this project's own workflow. --}}
                        <select id="jira-project" name="jira_project" data-auto-submit class="max-w-56 rounded-control border-line-control text-sm shadow-surface focus:border-accent focus:ring-accent">
                            <option value="" @selected($filters['jira_project'] === '')>All projects</option>
                            @php($linked = collect($jiraProjects)->filter(fn ($option) => in_array($option['key'], $linkedKeys, true)))
                            @if ($linked->isNotEmpty())
                                <optgroup label="Linked to {{ $project->name }}">
                                    @foreach ($linked as $option)
                                        <option value="{{ $option['key'] }}" @selected($filters['jira_project'] === $option['key'])>{{ $option['name'] }} ({{ $option['key'] }})</option>
                                    @endforeach
                                </optgroup>
                            @endif
                            <optgroup label="{{ $linked->isNotEmpty() ? 'Other Jira projects' : 'Jira projects' }}">
                                @foreach (collect($jiraProjects)->reject(fn ($option) => in_array($option['key'], $linkedKeys, true)) as $option)
                                    <option value="{{ $option['key'] }}" @selected($filters['jira_project'] === $option['key'])>{{ $option['name'] }} ({{ $option['key'] }})</option>
                                @endforeach
                            </optgroup>
                        </select>
                    @else
                        <x-lifna::input id="jira-project" name="jira_project" :value="$filters['jira_project']" placeholder="SHOP" maxlength="50" class="w-28 font-mono uppercase" />
                    @endif
                </div>
                <div>
                    <x-lifna::label for="status">Status</x-lifna::label>
                    <select id="status" name="status" class="max-w-48 rounded-control border-line-control text-sm shadow-surface focus:border-accent focus:ring-accent">
                        @if ($statuses !== [])
                            <optgroup label="General">
                        @endif
                        @foreach (\App\Services\Tasks\JiraIssueImporter::STATUSES as $value => $label)
                            <option value="{{ $value }}" @selected($filters['status'] === $value)>{{ $label }}</option>
                        @endforeach
                        @if ($statuses !== [])
                            </optgroup>
                            <optgroup label="{{ $filters['jira_project'] }} workflow">
                                @foreach ($statuses as $status)
                                    <option value="status:{{ $status['id'] }}" @selected($filters['status'] === 'status:'.$status['id'])>{{ $status['name'] }}</option>
                                @endforeach
                            </optgroup>
                        @endif
                    </select>
                </div>
                <div class="min-w-40 flex-1">
                    <x-lifna::label for="text">Search</x-lifna::label>
                    <x-lifna::input id="text" name="text" type="search" :value="$filters['text']" placeholder="Words in the ticket" maxlength="100" />
                </div>
                <div>
                    <x-lifna::label for="label">Label</x-lifna::label>
                    <x-lifna::input id="label" name="label" type="search" :value="$filters['label']" placeholder="For example AUC" maxlength="100" class="w-40" />
                </div>
                <label class="mb-2 inline-flex items-center gap-2 text-sm text-fg-muted">
                    <input type="checkbox" name="sprint" value="1" @checked($filters['sprint']) class="rounded border-line-control text-accent-fg focus:ring-accent"> Current sprint
                </label>
                @include('jira.partials.saved-filters', ['statusNames' => collect($statuses)->pluck('name', 'id')->all(), 'on' => $filters['use_saved']])
                @if ($repositories->count() > 1)
                    <div>
                        <x-lifna::label for="repository">{{ $repositories->contains(fn ($option) => $option->jiraLabels() !== []) ? 'Repository when no label matches' : 'Repository for new tasks' }}</x-lifna::label>
                        <select id="repository" name="repository" class="rounded-control border-line-control text-sm shadow-surface focus:border-accent focus:ring-accent">
                            @foreach ($repositories as $option)
                                <option value="{{ $option->id }}" @selected($option->id === $repository->id)>{{ $option->full_name }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <x-lifna::button variant="secondary" icon="lucide:search">Filter</x-lifna::button>
            </form>

            <x-lifna::card :level="2" :title="($filters['scope'] === 'all' ? 'Tickets' : 'Your tickets').' · '.$organisation->jira_site_name" subtitle="Picking up a ticket starts a task with the ticket as its first message. The agent then asks questions and proposes a plan for approval." padding="p-0">
                @if ($error)
                    <div class="px-6 py-4"><x-lifna::alert tone="danger">{{ $error }}</x-lifna::alert></div>
                @endif

                @forelse ($issues as $issue)
                    <div class="flex items-center gap-3 border-t border-line px-6 py-3 first:border-t-0">
                        <x-lifna::badge :tone="match ($issue['status_category']) { 'done' => 'success', 'indeterminate' => 'info', default => 'neutral' }">{{ $issue['status'] ?: 'Unknown' }}</x-lifna::badge>
                        <div class="min-w-0 flex-1">
                            <a href="{{ $organisation->jira_site_url }}/browse/{{ $issue['key'] }}" target="_blank" rel="noopener" class="block truncate text-sm font-medium text-fg hover:text-fg">{{ $issue['summary'] ?: $issue['key'] }}</a>
                            <p class="text-xs text-fg-muted">
                                <span class="font-mono">{{ $issue['key'] }}</span>
                                @if ($issue['type']) · {{ $issue['type'] }} @endif
                                @if ($filters['scope'] === 'all') · {{ $issue['assignee'] ?? 'Unassigned' }} @endif
                                @if ($issue['priority']) · {{ $issue['priority'] }} @endif
                            </p>
                        </div>
                        @if ($ahead = $issue['planned_ahead'] ?? null)
                            @if ($ahead->needs_design !== null)
                                <x-lifna::badge tone="warning">Needs design</x-lifna::badge>
                            @elseif ($ahead->status === \App\Models\Task::STATUS_PLAN_READY)
                                <x-lifna::badge tone="info">Plan ready</x-lifna::badge>
                            @else
                                <x-lifna::badge tone="neutral">Planning overnight</x-lifna::badge>
                            @endif
                            <x-lifna::button size="sm" variant="ghost" icon="lucide:eye" :href="route('projects.tasks.show', [$project, $ahead])">View</x-lifna::button>
                            <form method="POST" action="{{ route('projects.jira.store', $project) }}">
                                @csrf
                                <input type="hidden" name="repository_id" value="{{ $repository->id }}">
                                <input type="hidden" name="key" value="{{ $issue['key'] }}">
                                <x-lifna::button size="sm" icon="lucide:hand">Pick up</x-lifna::button>
                            </form>
                        @elseif ($issue['task_id'])
                            <x-lifna::button size="sm" variant="secondary" icon="lucide:message-square-text" :href="route('projects.tasks.show', [$project, $issue['task_id']])">Open task</x-lifna::button>
                        @else
                            <form method="POST" action="{{ route('projects.jira.store', $project) }}" class="flex items-center gap-1">
                                @csrf
                                <input type="hidden" name="repository_id" value="{{ $repository->id }}">
                                <input type="hidden" name="key" value="{{ $issue['key'] }}">
                                <x-lifna::button size="sm" icon="lucide:hand">Pick up</x-lifna::button>
                                <x-lifna::button size="sm" variant="ghost" icon="lucide:moon" name="overnight" value="1" title="Pick up now and plan overnight at half price">Overnight</x-lifna::button>
                            </form>
                        @endif
                    </div>
                @empty
                    @unless ($error)
                        <x-lifna::empty-state icon="lucide:circle-check" title="No tickets match"
                            :description="$filters['scope'] === 'mine' ? 'Nothing assigned to you matches these filters.' : 'No tickets match these filters.'" />
                    @endunless
                @endforelse
            </x-lifna::card>

            @if ($next)
                <div class="flex justify-end">
                    <x-lifna::button size="sm" variant="ghost" :href="route('projects.jira.index', [$project, ...array_filter($filters), 'jira_project' => $filters['jira_project'], 'use_saved' => (int) $filters['use_saved'], 'repository' => $repository->id, 'page' => $next])">More <iconify-icon icon="lucide:chevron-right"></iconify-icon></x-lifna::button>
                </div>
            @endif
        @endif
    </div>
</x-layouts.app>
