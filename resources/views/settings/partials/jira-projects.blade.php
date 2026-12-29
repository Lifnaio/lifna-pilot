{{-- Every connected Jira project with the repository and workflow its tickets end up with. Each opens on its own page. --}}
@php
    $refused = collect($errors->get('links.*'))->flatten()->unique()->all();
    $adding = $rows->isEmpty() || $refused !== [];
    $field = "links[{$project->id}][0]";
    $typed = old("links.{$project->id}.0", []);
    $searchable = $rows->count() > 6;
@endphp
<section id="projects" aria-labelledby="projects-heading" class="scroll-mt-20" data-jira-project-list>
    <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
        <h2 id="projects-heading" class="text-sm font-semibold text-fg">Connected Jira projects @if ($rows->isNotEmpty())<span class="font-normal text-fg-muted">{{ $rows->count() }}</span>@endif</h2>
        <x-lifna::button size="sm" variant="secondary" type="button" icon="lucide:plus" class="max-sm:h-11" data-link-add aria-controls="jira-new-link" :aria-expanded="$adding ? 'true' : 'false'" :hidden="$adding">Connect a Jira project</x-lifna::button>
    </div>
    <div class="rounded-card border border-line bg-surface shadow-surface">
        <form id="jira-new-link" method="POST" action="{{ route('projects.jira', $project) }}" class="space-y-4 border-b border-line bg-canvas/60 p-4 last:border-b-0 sm:p-5" data-new-link @unless ($adding) hidden @endunless>
            @csrf
            @method('PUT')
            <input type="hidden" name="{{ $field }}[new]" value="1">
            <div class="grid gap-4 sm:grid-cols-2">
                @if ($jiraProjects !== [])
                    <x-lifna::combobox id="new-jira-project" name="{{ $field }}[key]" label="Jira project" placeholder="Search by name or key" emptyLabel="No Jira projects match" :value="$typed['key'] ?? null" :error="$refused" :options="\App\Services\Jira\JiraSettings::options($jiraProjects, $rows->pluck('link.jira_project_key')->all())" />
                @else
                    <div>
                        <x-lifna::label for="new-jira-project-input">Jira project key</x-lifna::label>
                        <x-lifna::input id="new-jira-project-input" name="{{ $field }}[key]" :value="$typed['key'] ?? ''" placeholder="Like SHOP" maxlength="50" class="font-mono uppercase" :invalid="$refused !== []" />
                        <x-lifna::field-error :messages="$refused" />
                    </div>
                @endif
                @if ($repositories->count() > 1)
                    <div>
                        <x-lifna::label for="new-jira-repository">Its tickets go to</x-lifna::label>
                        <x-lifna::select id="new-jira-repository" name="{{ $field }}[repository]">
                            <option value="">The team's default ({{ $defaultRepository->full_name }})</option>
                            @foreach ($repositories as $repository)
                                <option value="{{ $repository->id }}" @selected((string) ($typed['repository'] ?? '') === (string) $repository->id)>{{ $repository->full_name }}</option>
                            @endforeach
                        </x-lifna::select>
                    </div>
                @endif
            </div>
            <div class="flex gap-2">
                <x-lifna::button icon="lucide:plus" class="max-sm:h-11">Connect</x-lifna::button>
                @if ($rows->isNotEmpty())
                    <x-lifna::button variant="ghost" type="button" class="max-sm:h-11" data-link-cancel>Cancel</x-lifna::button>
                @endif
            </div>
        </form>
        @if ($searchable)
            <div class="border-b border-line p-3 sm:px-5">
                <label for="jira-project-search" class="sr-only">Search connected Jira projects</label>
                <x-lifna::input type="search" id="jira-project-search" placeholder="Search projects, repositories or workflows" autocomplete="off" aria-controls="jira-project-rows" data-link-search />
                <p class="sr-only" role="status" data-link-count></p>
            </div>
        @endif
        @if ($rows->isNotEmpty())
            <ul id="jira-project-rows" class="divide-y divide-line">
                @foreach ($rows as $row)
                    @php($key = $row['link']->jira_project_key)
                    <li class="group/project relative flex items-center gap-3 px-4 py-3 hover:bg-subtle/60 sm:px-5" data-jira-route="{{ $key }}" data-search="{{ mb_strtolower(implode(' ', [$key, $row['name'], $row['repository']?->full_name, $row['support'] ? 'support' : $row['workflow']->name])) }}">
                        <div class="grid min-w-0 flex-1 gap-x-6 gap-y-1 sm:grid-cols-[minmax(0,4fr)_minmax(0,5fr)_minmax(0,4fr)] sm:items-center">
                            <p class="min-w-0 text-sm font-medium text-fg">
                                {{-- The whole row opens the project. --}}
                                <a href="{{ route('settings.jira.project', $row['link']) }}" class="outline-none after:absolute after:inset-0 focus-visible:after:rounded-control focus-visible:after:ring-2 focus-visible:after:ring-inset focus-visible:after:ring-accent">{{ $row['name'] }}</a>
                                @if ($row['name'] !== $key)<span class="font-mono text-xs font-normal text-fg-muted">{{ $key }}</span>@endif
                            </p>
                            <p class="min-w-0 text-sm text-fg-muted">
                                <span class="block truncate text-fg"><span class="sr-only">Tickets go to </span>{{ $row['repository']?->full_name ?? 'No repository yet' }}</span>
                                <span class="block text-xs">{{ $row['chosen'] ? 'Chosen for this project' : 'Team default' }}</span>
                            </p>
                            <p class="min-w-0 text-sm text-fg-muted">
                                @if ($row['support'])
                                    <span class="block text-fg">Triages support</span><span class="block text-xs">No workflow</span>
                                @else
                                    <span class="block truncate text-fg">{{ $row['workflow']->name }}<span class="sr-only"> workflow</span></span>
                                    <span class="block text-xs">{{ $row['own_workflow'] ? 'Repository\'s own workflow' : 'Team default workflow' }}</span>
                                @endif
                            </p>
                        </div>
                        @if ($row['paused'])
                            <x-lifna::badge tone="warning" class="flex-shrink-0">Paused</x-lifna::badge>
                        @elseif ($row['link']->picksUp())
                            <x-lifna::badge tone="success" class="flex-shrink-0">Automatic</x-lifna::badge>
                        @endif
                        <iconify-icon icon="lucide:chevron-right" class="flex-shrink-0 text-base text-fg-muted" aria-hidden="true"></iconify-icon>
                    </li>
                @endforeach
            </ul>
            <p class="px-4 py-6 text-center text-sm text-fg-muted" data-link-none hidden>No connected projects match.</p>
        @endif
    </div>
</section>
