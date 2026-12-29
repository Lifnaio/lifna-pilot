{{--
    Which repository a ticket goes to when its Jira project's own choice isn't enough. Every repository has a row in the form,
    hidden until it has a label, so adding a rule only fills one in. Only shown for teams with more than one repository.
--}}
@php
    $row = 'flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-line px-4 py-3 sm:px-5';
    $chip = 'rounded-control border border-line bg-subtle px-1.5 py-0.5 font-mono text-xs text-fg [overflow-wrap:anywhere]';
@endphp
<form method="POST" action="{{ route('projects.jira', $project) }}" class="space-y-4" data-project-jira data-jira-routes>
    @csrf
    @method('PUT')
    <div class="flex flex-wrap items-start justify-between gap-3">
        <p class="min-w-0 flex-1 basis-64 text-sm text-fg-muted">A ticket's labels are checked first, then its Jira project's own repository, then the team's default. If two labels match, the first rule listed wins.</p>
        <x-lifna::button size="sm" variant="secondary" type="button" icon="lucide:plus" class="max-sm:h-11" data-rule-open aria-expanded="false" aria-controls="jira-new-rule">Add rule</x-lifna::button>
    </div>
    <div class="rounded-card border border-line bg-surface shadow-surface">
        <ul>
            @foreach ($repositories as $repository)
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
        </ul>
        {{-- These fields have no names: adding fills in the rule's own row, which is what gets saved. --}}
        <div id="jira-new-rule" class="space-y-3 border-b border-line bg-canvas/60 px-4 py-4 sm:px-5" data-new-rule hidden>
            <div class="grid gap-3 sm:grid-cols-2">
                <div>
                    <x-lifna::label for="new-rule-label">Tickets labelled</x-lifna::label>
                    <x-lifna::input id="new-rule-label" placeholder="Like AUC, or several with commas" maxlength="1000" />
                </div>
                <div>
                    <x-lifna::label for="new-rule-repository">It goes to</x-lifna::label>
                    <x-lifna::select id="new-rule-repository">
                        @foreach ($repositories as $repository)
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
            <label for="default-repository-{{ $project->id }}" class="text-sm font-medium text-fg sm:w-60">Team's default repository</label>
            <div class="w-full min-w-0 sm:w-auto sm:flex-1">
                <x-lifna::select id="default-repository-{{ $project->id }}" name="default_repository[{{ $project->id }}]">
                    @foreach ($repositories as $repository)
                        <option value="{{ $repository->id }}" @selected($defaultRepository?->is($repository))>{{ $repository->full_name }}</option>
                    @endforeach
                </x-lifna::select>
            </div>
        </div>
    </div>
    <x-lifna::field-error :messages="collect($errors->get('routes.'.$project->id.'.*'))->flatten()->unique()->all()" />
    <x-lifna::button icon="lucide:check" class="max-sm:h-11">Save routing rules</x-lifna::button>
</form>
