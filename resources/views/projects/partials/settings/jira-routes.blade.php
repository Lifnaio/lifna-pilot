{{--
    Which repository a ticket is worked on in, read top to bottom as JiraIssueImporter decides it: the ticket's labels,
    its Jira project, then the team's default. Every repository has a row in the form, hidden until it has a label, so
    adding a rule only fills one in. Only shown for teams with more than one repository.
--}}
@php
    $default = $project->repositories->firstWhere('jira_default', true) ?? $project->repositories->sortBy('id')->first();
    $row = 'flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-line px-4 py-3 sm:px-5';
    $chip = 'rounded-control border border-line bg-subtle px-1.5 py-0.5 font-mono text-xs text-fg [overflow-wrap:anywhere]';
@endphp
<section class="space-y-3" data-jira-routes>
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h3 class="text-sm font-semibold text-fg">Which repository tickets go to</h3>
        <x-lifna::button size="sm" variant="secondary" type="button" icon="lucide:plus" data-rule-open aria-expanded="false" aria-controls="jira-new-rule">Add rule</x-lifna::button>
    </div>
    <p class="text-sm text-fg-muted">Labels are checked first, then the Jira project. If two labels match, the first rule listed wins.</p>
    <div class="rounded-card border border-line bg-surface shadow-surface">
        <ul>
            @foreach ($project->repositories as $repository)
                @php
                    $labels = (string) old('routes.'.$project->id.'.'.$repository->id, implode(', ', $repository->jiraLabels()));
                    $refused = $errors->has('routes.'.$project->id.'.'.$repository->id);
                @endphp
                <li class="{{ $row }}" data-label-rule="{{ $repository->id }}" @if (trim($labels) === '') hidden @endif>
                    <div class="flex min-w-0 basis-[calc(100%-3rem)] flex-wrap items-center gap-2 text-sm text-fg-muted sm:w-60 sm:basis-auto">
                        <label for="routes-{{ $repository->id }}">Labelled<span class="sr-only"> for {{ $repository->full_name }}, separated by commas</span></label>
                        <span class="flex min-w-0 flex-wrap gap-1.5" data-rule-shown @if ($refused) hidden @endif>
                            @foreach (array_filter(array_map('trim', explode(',', $labels))) as $label)
                                <span class="{{ $chip }}">{{ $label }}</span>
                            @endforeach
                        </span>
                        <span class="min-w-0 flex-1" data-rule-edit @unless ($refused) hidden @endunless>
                            <x-lifna::input id="routes-{{ $repository->id }}" name="routes[{{ $project->id }}][{{ $repository->id }}]" :value="$labels" maxlength="1000" :invalid="$refused" />
                        </span>
                    </div>
                    <span class="order-last flex w-full min-w-0 items-center gap-2 text-sm text-fg sm:order-none sm:w-auto sm:flex-1">
                        <iconify-icon icon="lucide:arrow-right" class="flex-shrink-0 text-fg-muted" aria-hidden="true"></iconify-icon>
                        <x-lifna::brand-logo :brand="$repository->isGitLab() ? 'gitlab' : 'github'" size="sm" />
                        <span class="truncate">{{ $repository->full_name }}</span>
                    </span>
                    <x-lifna::dropdown :id="'route-'.$repository->id" :ariaLabel="'Actions for the '.$repository->full_name.' rule'" icon="lucide:ellipsis" variant="ghost" size="sm" align="right">
                        <x-lifna::dropdown-item icon="lucide:pencil" data-rule-change>Change labels</x-lifna::dropdown-item>
                        <x-lifna::dropdown-item icon="lucide:trash-2" danger data-rule-remove>Remove</x-lifna::dropdown-item>
                    </x-lifna::dropdown>
                </li>
            @endforeach
            {{-- A Jira project's own repository, which stands in for the team's default (decided 21 Dec 2026). --}}
            @foreach ($project->jiraLinks as $i => $link)
                <li class="{{ $row }}" data-project-rule="{{ $link->jira_project_key }}" data-link-repository @unless ($link->default_repository_id) hidden @endunless>
                    <label for="jira-link-{{ $i }}-repository" class="flex min-w-0 basis-[calc(100%-3rem)] flex-wrap items-center gap-2 text-sm text-fg-muted sm:w-60 sm:basis-auto">
                        <span>From Jira project</span> <span class="{{ $chip }}">{{ $link->jira_project_key }}</span>
                    </label>
                    <span class="order-last flex w-full min-w-0 items-center gap-2 text-sm text-fg sm:order-none sm:w-auto sm:flex-1">
                        <iconify-icon icon="lucide:arrow-right" class="flex-shrink-0 text-fg-muted" aria-hidden="true"></iconify-icon>
                        <x-lifna::select id="jira-link-{{ $i }}-repository" name="links[{{ $project->id }}][{{ $i }}][repository]" class="min-w-0 flex-1">
                            <option value="">The team's default repository</option>
                            @foreach ($repositories as $repository)
                                <option value="{{ $repository->id }}" @selected($link->default_repository_id === $repository->id)>{{ $repository->full_name }}</option>
                            @endforeach
                        </x-lifna::select>
                    </span>
                    <x-lifna::button type="button" size="sm" variant="ghost" icon="lucide:trash-2" :label="'Remove the '.$link->jira_project_key.' rule'" data-rule-remove />
                </li>
            @endforeach
        </ul>
        {{-- These fields have no names: adding fills in the rule's own row, which is what gets saved. --}}
        <div id="jira-new-rule" class="space-y-3 border-b border-line bg-canvas/60 px-4 py-4 sm:px-5" data-new-rule hidden>
            <div class="grid gap-3 sm:grid-cols-3">
                <div>
                    <x-lifna::label for="new-rule-kind">When a ticket</x-lifna::label>
                    <x-lifna::select id="new-rule-kind">
                        <option value="label">Has a label</option>
                        @if ($project->jiraLinks->isNotEmpty())
                            <option value="project">Is from a Jira project</option>
                        @endif
                    </x-lifna::select>
                </div>
                <div data-new-rule-label>
                    <x-lifna::label for="new-rule-label">Labels</x-lifna::label>
                    <x-lifna::input id="new-rule-label" placeholder="Like AUC, or several with commas" maxlength="1000" />
                </div>
                <div data-new-rule-project hidden>
                    <x-lifna::label for="new-rule-project">Jira project</x-lifna::label>
                    <x-lifna::select id="new-rule-project">
                        @foreach ($project->jiraLinks as $link)
                            <option value="{{ $link->jira_project_key }}">{{ $jiraNames[$link->jira_project_key] ?? $link->jira_project_key }}</option>
                        @endforeach
                    </x-lifna::select>
                </div>
                <div>
                    <x-lifna::label for="new-rule-repository">It goes to</x-lifna::label>
                    <x-lifna::select id="new-rule-repository">
                        @foreach ($project->repositories as $repository)
                            <option value="{{ $repository->id }}">{{ $repository->full_name }}</option>
                        @endforeach
                    </x-lifna::select>
                </div>
            </div>
            <div class="flex gap-2">
                <x-lifna::button type="button" size="sm" data-rule-add>Add</x-lifna::button>
                <x-lifna::button type="button" size="sm" variant="ghost" data-rule-cancel>Cancel</x-lifna::button>
            </div>
        </div>
        <div class="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 py-3 sm:px-5">
            <label for="default-repository-{{ $project->id }}" class="text-sm font-medium text-fg sm:w-60">Everything else goes to</label>
            <div class="w-full min-w-0 sm:w-auto sm:flex-1">
                <x-lifna::select id="default-repository-{{ $project->id }}" name="default_repository[{{ $project->id }}]">
                    @foreach ($project->repositories as $repository)
                        <option value="{{ $repository->id }}" @selected($default?->is($repository))>{{ $repository->full_name }}</option>
                    @endforeach
                </x-lifna::select>
            </div>
        </div>
    </div>
    <x-lifna::field-error :messages="collect($errors->get('routes.'.$project->id.'.*'))->flatten()->unique()->all()" />
</section>
