<x-layouts.app :title="'Tickets · '.$project->name">
    <x-lifna::page-header :title="$project->name" :subtitle="$project->description" icon="lucide:folder-git-2"
        :breadcrumbs="[['label' => 'Repositories', 'url' => route('repositories.index')], ['label' => $project->name, 'url' => route('projects.show', $project)], ['label' => 'Tickets']]" />

    @include('projects.partials.tabs', ['current' => 'tickets'])

    @if ($repositories->isEmpty())
        <x-lifna::card>
            <x-lifna::empty-state icon="lucide:git-branch" title="No repositories yet"
                description="Add a GitHub or GitLab repository to this group first. Then tickets from Jira, GitHub and GitLab show up here to pick up." />
        </x-lifna::card>
    @else
        <div class="space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3" data-write-task>
                <p class="text-sm text-fg-muted">Pick up a ticket to start a task, or write one yourself if it isn't in Jira, GitHub or GitLab.</p>
                <x-lifna::button variant="secondary" size="sm" icon="lucide:pencil" :href="route('projects.tasks.create', [$project, 'write' => 1])">Write a task instead</x-lifna::button>
            </div>
            <form method="GET" action="{{ route('projects.tickets', $project) }}" class="flex flex-wrap items-end gap-3" data-ticket-filters>
                <div>
                    <x-lifna::label for="source">Source</x-lifna::label>
                    <select id="source" name="source" class="rounded-control border-line-control text-sm shadow-surface focus:border-accent focus:ring-accent">
                        @foreach (\App\Services\Tasks\TicketBacklog::SOURCES as $value => $label)
                            <option value="{{ $value }}" @selected($filters['source'] === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                @if ($canSeeAll)
                    <div>
                        <x-lifna::label for="scope">Show</x-lifna::label>
                        <select id="scope" name="scope" class="rounded-control border-line-control text-sm shadow-surface focus:border-accent focus:ring-accent">
                            <option value="mine" @selected($filters['scope'] === 'mine')>Assigned to me</option>
                            <option value="all" @selected($filters['scope'] === 'all')>Everyone's tickets</option>
                        </select>
                    </div>
                @endif
                <div>
                    <x-lifna::label for="status">Status</x-lifna::label>
                    <select id="status" name="status" class="rounded-control border-line-control text-sm shadow-surface focus:border-accent focus:ring-accent">
                        <optgroup label="General">
                            @foreach (\App\Services\Tasks\TicketBacklog::STATUSES as $value => $label)
                                <option value="{{ $value }}" @selected($filters['status'] === $value)>{{ $label }}</option>
                            @endforeach
                        </optgroup>
                        @foreach ($jiraStatuses as $key => $statuses)
                            <optgroup label="{{ $key }} workflow">
                                @foreach ($statuses as $status)
                                    <option value="status:{{ $status['id'] }}" @selected($filters['status'] === 'status:'.$status['id'])>{{ $status['name'] }}</option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select>
                </div>
                <div>
                    <x-lifna::label for="text">Search</x-lifna::label>
                    <x-lifna::input id="text" name="text" type="search" :value="$filters['text']" placeholder="Words in the ticket" maxlength="100" class="w-56" />
                </div>
                <div>
                    <x-lifna::label for="label">Label</x-lifna::label>
                    <x-lifna::input id="label" name="label" type="search" :value="$filters['label']" placeholder="For example AUC" maxlength="100" class="w-40" />
                </div>
                @if ($repositories->count() > 1)
                    <div>
                        <x-lifna::label for="repository">{{ $repositories->contains(fn ($option) => $option->jiraLabels() !== []) ? 'Repository when no label matches' : 'Repository for Jira tickets' }}</x-lifna::label>
                        <select id="repository" name="repository" class="rounded-control border-line-control text-sm shadow-surface focus:border-accent focus:ring-accent">
                            @foreach ($repositories as $option)
                                <option value="{{ $option->id }}" @selected($option->id === $repository->id)>{{ $option->full_name }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                @include('jira.partials.saved-filters', ['statusNames' => collect($jiraStatuses)->flatten(1)->pluck('name', 'id')->all(), 'on' => $filters['use_saved']])
                <label class="mb-2 inline-flex items-center gap-2 text-sm text-fg-muted">
                    <input type="checkbox" name="hide_imported" value="1" @checked($filters['hide_imported']) class="rounded border-line-control text-accent-fg focus:ring-accent"> Hide tickets already picked up
                </label>
                <x-lifna::button variant="secondary" icon="lucide:filter">Filter</x-lifna::button>
            </form>

            @if ($jira === 'link_account')
                <x-lifna::alert tone="info">
                    Link your Atlassian account to see Jira tickets here. <a href="{{ route('settings.jira') }}" class="font-medium underline">Jira settings</a>
                </x-lifna::alert>
            @elseif ($jira === 'not_connected')
                <x-lifna::alert tone="info">
                    Jira isn't connected to this team. An owner or admin can connect it in <a href="{{ route('settings.jira') }}" class="font-medium underline">Jira settings</a>.
                </x-lifna::alert>
            @endif

            @if ($gitlab === 'needs_token' && $filters['source'] !== 'jira' && $filters['source'] !== 'github')
                <x-lifna::alert tone="info">
                    To see GitLab issues assigned to you, add your own GitLab token on the <a href="{{ route('projects.repositories.create', $project) }}" class="font-medium underline">Add repository</a> page, or show everyone's tickets.
                </x-lifna::alert>
            @endif

            @if ($github === 'needs_username')
                <x-lifna::card padding="p-4" data-github-username>
                    <form method="POST" action="{{ route('projects.tickets.github-username', $project) }}" class="flex flex-wrap items-end gap-3">
                        @csrf
                        @method('PUT')
                        <div class="min-w-56 flex-1">
                            <x-lifna::label for="github_username">Your GitHub username</x-lifna::label>
                            <x-lifna::input id="github_username" name="github_username" :value="old('github_username')" placeholder="octocat" maxlength="39" />
                            <p class="mt-1 text-xs text-fg-muted">Pilot uses it only to show GitHub issues assigned to you. Or <a href="{{ route('settings.account') }}" class="font-medium text-accent-fg hover:underline">link your GitHub account</a> to confirm it with GitHub.</p>
                            <x-lifna::field-error name="github_username" />
                        </div>
                        <x-lifna::button variant="secondary" icon="lucide:check">Save</x-lifna::button>
                    </form>
                </x-lifna::card>
            @endif

            <x-lifna::card :level="2" :title="$filters['scope'] === 'all' ? 'Tickets to pick up' : 'Your tickets to pick up'"
                :subtitle="'Picking up a ticket starts a task with the ticket as its first message. The agent asks questions and proposes a plan for approval.'.(($github === 'status_unsupported' || $gitlab === 'status_unsupported') && $filters['source'] !== 'jira' ? ' GitHub and GitLab issues are only open or closed, so they show under Not done.' : '')"
                padding="p-0">
                @foreach ($errors as $source => $message)
                    <div class="border-b border-line px-6 py-4"><x-lifna::alert tone="danger">{{ $message }}</x-lifna::alert></div>
                @endforeach

                @forelse ($tickets as $ticket)
                    @include('projects.partials.ticket-row')
                @empty
                    @if ($errors === [])
                        <x-lifna::empty-state icon="lucide:circle-check" title="No tickets to pick up"
                            :description="$filters['scope'] === 'mine' ? 'Nothing assigned to you matches these filters.' : 'No tickets match these filters.'" />
                    @endif
                @endforelse
            </x-lifna::card>

            @if ($more['gitlab'] ?? false)
                <p class="text-right text-xs text-fg-muted">Only the 50 most recently updated GitLab issues of each repository are shown. Search or filter by label to find older ones.</p>
            @endif

            @if (($more['jira'] ?? false) || ($more['github'] ?? false))
                <div class="flex justify-end gap-2 text-sm">
                    @if ($more['jira'] ?? false)
                        <x-lifna::button size="sm" variant="ghost" icon-right="lucide:chevron-right" :href="route('projects.jira.index', array_filter([$project, 'scope' => $filters['scope'], 'text' => $filters['text']]))">More Jira tickets</x-lifna::button>
                    @endif
                    @if ($more['github'] ?? false)
                        <x-lifna::button size="sm" variant="ghost" icon-right="lucide:chevron-right" :href="route('projects.issues.index', $project)">More GitHub issues</x-lifna::button>
                    @endif
                </div>
            @endif
        </div>

        @include('projects.partials.ticket-preview-dialog')
    @endif
</x-layouts.app>
