<x-layouts.app title="Tickets">
    <x-lifna::page-header title="Tickets" :subtitle="($sources === [] ? 'Tickets' : \Illuminate\Support\Arr::join($sources, ', ', ' and ').' tickets').' you can start a task from.'">
        <x-slot:actions>
            <x-lifna::button variant="secondary" icon="lucide:pencil" :href="route('tasks.create')">Describe a task instead</x-lifna::button>
        </x-slot:actions>
    </x-lifna::page-header>

    @if ($repositories->isEmpty())
        <x-lifna::card>
            <x-lifna::empty-state icon="lucide:git-branch" title="No repositories yet"
                description="Add a GitHub or GitLab repository first. Then tickets from Jira, GitHub and GitLab show up here to pick up." />
        </x-lifna::card>
    @else
        <div class="space-y-4">
            @php
                $active = array_filter([
                    \App\Services\Tasks\TicketBacklog::STATUSES[$filters['status']] ?? collect($statusChoices)->firstWhere('value', $filters['status'])['name'] ?? null,
                    $filters['jira_project'] ? $filters['jira_project'].' in Jira' : null,
                    $filters['label'] !== '' ? 'labelled '.$filters['label'] : null,
                    $repository?->full_name ?? 'every repository',
                    $savedLinks->isNotEmpty() ? ($filters['use_saved'] ? 'saved filters on' : 'saved filters off') : null,
                    $filters['hide_imported'] ? 'not picked up yet' : null,
                ]);
                $narrowed = $filters['status'] !== 'open' || $filters['jira_project'] || $filters['label'] !== '' || $repository || $filters['hide_imported'] || ! $filters['use_saved'];
            @endphp
            <form method="GET" action="{{ route('projects.tickets', $project) }}" role="search" aria-label="Find a ticket" class="space-y-2" data-ticket-filters data-ticket-search>
                <div class="flex flex-wrap items-center gap-2">
                    <div class="min-w-0 flex-[1_1_16rem]">
                        <x-lifna::search-input name="text" label="Title, number or link" :value="$filters['text']" maxlength="500" enterkeyhint="search" autocomplete="off" autocapitalize="off" spellcheck="false" />
                    </div>
                    @if (count($sources) > 1)
                        <div class="flex-[1_1_9rem] sm:w-40 sm:flex-none">
                            <label for="source" class="sr-only">Source</label>
                            <x-lifna::select id="source" name="source" data-submit-on-change>
                                <option value="all">Every source</option>
                                @foreach ($sources as $value => $label)
                                    <option value="{{ $value }}" @selected($filters['source'] === $value)>{{ $label }}</option>
                                @endforeach
                            </x-lifna::select>
                        </div>
                    @endif
                    @if ($canSeeAll)
                        <div class="flex-[1_1_9rem] sm:w-44 sm:flex-none">
                            <label for="scope" class="sr-only">Whose tickets</label>
                            <x-lifna::select id="scope" name="scope" data-submit-on-change>
                                <option value="mine" @selected($filters['scope'] === 'mine')>Assigned to me</option>
                                <option value="all" @selected($filters['scope'] === 'all')>Everyone's tickets</option>
                            </x-lifna::select>
                        </div>
                    @endif
                    <noscript><x-lifna::button variant="secondary">Search</x-lifna::button></noscript>
                </div>
                <x-lifna::disclosure id="ticket-more-filters" title="Filters" :level="2" :summary="implode(' · ', $active)" :open="isset($errors['label'])">
                    <div class="grid gap-4 p-4 sm:grid-cols-2 sm:px-5 lg:grid-cols-4">
                        @if ($jiraProjects->count() > 1)
                            <div>
                                <x-lifna::label for="jira_project">Jira project</x-lifna::label>
                                <x-lifna::select id="jira_project" name="jira_project" data-jira-project-filter>
                                    <option value="">Every Jira project</option>
                                    @foreach ($jiraProjects as $key)
                                        <option value="{{ $key }}" @selected($filters['jira_project'] === $key)>{{ $key }}</option>
                                    @endforeach
                                </x-lifna::select>
                            </div>
                        @endif
                        <div>
                            <x-lifna::label for="status">Status</x-lifna::label>
                            <x-lifna::select id="status" name="status">
                                <optgroup label="Any source">
                                    @foreach (\App\Services\Tasks\TicketBacklog::STATUSES as $value => $label)
                                        <option value="{{ $value }}" @selected($filters['status'] === $value)>{{ $label }}</option>
                                    @endforeach
                                </optgroup>
                                {{-- Each name once, however many projects have it. Choosing a Jira project leaves only its own (ticket-search.js). --}}
                                @if ($statusChoices)
                                    <optgroup label="Jira statuses">
                                        @foreach ($statusChoices as $choice)
                                            @php($in = array_keys($choice['projects']))
                                            <option value="{{ $choice['value'] }}" data-jira-projects="{{ implode(' ', $in) }}" @selected($filters['status'] === $choice['value'])>{{ $choice['name'] }}{{ count($in) === $jiraProjects->count() ? '' : (count($in) <= 3 ? ' ('.implode(', ', $in).')' : ' ('.count($in).' projects)') }}</option>
                                        @endforeach
                                    </optgroup>
                                @endif
                            </x-lifna::select>
                        </div>
                        <div>
                            <x-lifna::label for="label">Label</x-lifna::label>
                            <x-lifna::input id="label" name="label" :value="$filters['label']" placeholder="For example AUC" maxlength="100" />
                        </div>
                        @if ($repositories->count() > 1)
                            <div>
                                <x-lifna::label for="repository">Repository</x-lifna::label>
                                <x-lifna::select id="repository" name="repository">
                                    <option value="">Every repository</option>
                                    @foreach ($repositories as $option)
                                        <option value="{{ $option->id }}" @selected($option->id === $repository?->id)>{{ $option->full_name }}</option>
                                    @endforeach
                                </x-lifna::select>
                            </div>
                        @endif
                        <div class="space-y-2 sm:col-span-full">
                            @include('jira.partials.saved-filters', ['statusNames' => $statusNames->all(), 'on' => $filters['use_saved']])
                            <x-lifna::checkbox name="hide_imported" value="1" :checked="$filters['hide_imported']" label="Hide tickets already picked up" />
                        </div>
                        <div class="flex flex-wrap items-center gap-2 sm:col-span-full">
                            <x-lifna::button variant="secondary">Apply filters</x-lifna::button>
                            @if ($narrowed)
                                <x-lifna::button variant="ghost" :href="route('projects.tickets', array_filter([$project, 'text' => $filters['text'], 'source' => $filters['source'] === 'all' ? null : $filters['source'], 'scope' => $filters['scope'] === 'all' ? 'all' : null]))">Clear filters</x-lifna::button>
                            @endif
                        </div>
                    </div>
                </x-lifna::disclosure>
            </form>

            @if ($missingSource && $sources !== [])
                <x-lifna::alert tone="info" data-missing-source>
                    {{ $missingSource }} isn't set up as a ticket source here, so this shows tickets from {{ \Illuminate\Support\Arr::join($sources, ', ', ' and ') }}.
                    @if ($missingSource === 'Jira')
                        An owner or admin can connect it in <a href="{{ route('settings.jira') }}" class="font-medium underline">Jira settings</a>.
                    @endif
                </x-lifna::alert>
            @endif

            @if ($jira === 'link_account')
                <x-lifna::alert tone="info">
                    Link your Atlassian account to see Jira tickets here. <a href="{{ route('settings.jira') }}" class="font-medium underline">Jira settings</a>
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

            <h2 class="sr-only">{{ $filters['scope'] === 'all' ? 'Tickets' : 'Your tickets' }}</h2>
            @if (($github === 'status_unsupported' || $gitlab === 'status_unsupported') && $filters['source'] !== 'jira' && array_diff_key($sources, ['jira' => true]) !== [])
                <p class="text-xs text-fg-muted">GitHub and GitLab issues are only open or closed, so they show under Not done.</p>
            @endif
            <x-lifna::card padding="p-0">
                @foreach ($errors as $source => $message)
                    <div class="border-b border-line px-6 py-4"><x-lifna::alert tone="danger">{{ $message }}</x-lifna::alert></div>
                @endforeach

                @forelse ($tickets as $ticket)
                    <div class="border-t border-line first:border-t-0">@include('projects.partials.ticket-row')</div>
                @empty
                    @if ($errors === [] && $sources === [])
                        <x-lifna::empty-state icon="lucide:ticket" title="No ticket sources set up"
                            description="An owner or admin can connect Jira in the team's settings, or show a repository's issues here from its own settings." />
                    @elseif ($errors === [])
                        <x-lifna::empty-state icon="lucide:circle-check" title="No tickets to pick up"
                            :description="$filters['scope'] === 'mine' ? 'Nothing assigned to you matches these filters.' : 'No tickets match these filters.'" />
                    @endif
                @endforelse
            </x-lifna::card>

            @if ($more['gitlab'] ?? false)
                <p class="text-right text-xs text-fg-muted">Only the 50 most recently updated GitLab issues of each repository are shown. Search, or filter by label, to find older ones.</p>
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
