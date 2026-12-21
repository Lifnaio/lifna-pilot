{{-- Which repository a Jira ticket is worked on in, by its labels. Only shown for projects with more than one repository. --}}
@php($default = $project->repositories->firstWhere('jira_default', true) ?? $project->repositories->sortBy('id')->first())
<fieldset class="space-y-3 rounded-control border border-line px-4 py-3" data-jira-routes>
    <legend class="px-1 text-xs font-medium text-fg-muted">Send tickets to a repository by label</legend>
    <p class="text-xs text-fg-muted">For tickets from any of these Jira projects, picked up by hand or automatically. Separate labels with commas. If a ticket matches more than one repository, the first one listed here wins.</p>
    @foreach ($project->repositories as $repository)
        <div class="grid items-center gap-2 sm:grid-cols-[minmax(0,1fr)_14rem]">
            <label for="routes-{{ $repository->id }}" class="flex min-w-0 items-center gap-2 text-sm text-fg-muted">
                <iconify-icon icon="lucide:github" class="shrink-0 text-fg-subtle"></iconify-icon>
                <span class="truncate">{{ $repository->full_name }}</span>
            </label>
            <x-lifna::input id="routes-{{ $repository->id }}" name="routes[{{ $project->id }}][{{ $repository->id }}]" :value="old('routes.'.$project->id.'.'.$repository->id, implode(', ', $repository->jiraLabels()))" placeholder="Labels, like AUC" maxlength="1000" />
        </div>
    @endforeach
    <div class="flex flex-wrap items-center gap-2 border-t border-line pt-3 text-sm text-fg-muted">
        <label for="default-repository-{{ $project->id }}">Tickets with none of these labels go to</label>
        <x-lifna::select class="!w-auto" id="default-repository-{{ $project->id }}" name="default_repository[{{ $project->id }}]" class="rounded-control border-line-control text-sm shadow-surface focus:border-accent focus:ring-accent">
            @foreach ($project->repositories as $repository)
                <option value="{{ $repository->id }}" @selected($default?->is($repository))>{{ $repository->full_name }}</option>
            @endforeach
        </x-lifna::select>
    </div>
    <x-lifna::field-error :messages="collect($errors->get('routes.'.$project->id.'.*'))->flatten()->unique()->all()" />
</fieldset>
