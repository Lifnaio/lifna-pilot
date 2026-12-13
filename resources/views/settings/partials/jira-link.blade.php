{{-- One linked Jira project, or the blank row behind "Add a Jira project" when $link is null. --}}
@php($field = "links[{$project->id}][{$index}]")
@php($purpose = $link?->purpose ?? \App\Models\JiraProjectLink::PURPOSE_WORK)
<div @class(['space-y-3 rounded-lg px-4 py-3', 'border border-slate-200 has-[[data-remove]:checked]:opacity-50' => $link])>
    <div class="flex flex-wrap items-center gap-3">
        @if ($jiraProjects !== [])
            <select name="{{ $field }}[key]" aria-label="Jira project" class="min-w-0 flex-1 rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                @unless ($link)
                    <option value="">Choose a Jira project</option>
                @endunless
                @foreach ($jiraProjects as $option)
                    <option value="{{ $option['key'] }}" @selected($link?->jira_project_key === $option['key'])>{{ $option['name'] }} ({{ $option['key'] }})</option>
                @endforeach
                @if ($link && ! in_array($link->jira_project_key, array_column($jiraProjects, 'key'), true))
                    <option value="{{ $link->jira_project_key }}" selected>{{ $link->jira_project_key }}</option>
                @endif
            </select>
        @else
            <x-lifna::input name="{{ $field }}[key]" :value="$link?->jira_project_key" placeholder="{{ $link ? '' : 'Jira project key, like SHOP' }}" aria-label="Jira project key" maxlength="50" class="min-w-0 flex-1 font-mono uppercase" />
        @endif
        @if ($link)
            <label class="inline-flex items-center gap-1.5 text-sm text-slate-600">
                <input type="checkbox" name="{{ $field }}[remove]" value="1" data-remove class="rounded border-slate-300 text-rose-600 focus:ring-rose-600">
                Remove
            </label>
        @endif
    </div>

    <fieldset>
        <legend class="mb-1.5 text-xs font-medium text-slate-500">What Pilot does with its tickets</legend>
        <div class="grid gap-2 sm:grid-cols-2">
            @foreach (\App\Models\JiraProjectLink::PURPOSES as $value => $label)
                <label class="flex cursor-pointer gap-2.5 rounded-lg border border-slate-200 px-3 py-2 text-sm has-[:checked]:border-purple-300 has-[:checked]:bg-purple-50">
                    <input type="radio" name="{{ $field }}[purpose]" value="{{ $value }}" @checked($purpose === $value) class="mt-0.5 text-purple-700 focus:ring-purple-700">
                    <span>
                        <span class="block font-medium text-slate-900">{{ $label }}</span>
                        <span class="block text-xs text-slate-500">{{ \App\Models\JiraProjectLink::PURPOSE_HINTS[$value] }}</span>
                    </span>
                </label>
            @endforeach
        </div>
    </fieldset>

    <fieldset class="space-y-2" data-saved-filters>
        <legend class="mb-1.5 text-xs font-medium text-slate-500">Saved filters <span class="font-normal">(applied whenever anyone in the team lists these tickets)</span></legend>
        <div class="flex flex-wrap items-center gap-2 text-sm text-slate-700">
            <label for="{{ $field }}-label">Only tickets labelled</label>
            <x-lifna::input id="{{ $field }}-label" name="{{ $field }}[filter_label]" :value="$link?->filter_label" placeholder="Any label" maxlength="100" class="w-40" />
        </div>
        @php($statuses = $link ? ($linkStatuses[$link->jira_project_key] ?? null) : null)
        @php($hidden = $link?->hiddenStatusIds() ?? [])
        @if ($statuses)
            <div>
                <p class="mb-1.5 text-sm text-slate-700">Hide tickets in these statuses</p>
                <div class="flex flex-wrap gap-1.5">
                    @foreach ($statuses as $status)
                        <label class="inline-flex cursor-pointer items-center gap-1.5 rounded-full border border-slate-200 px-2.5 py-1 text-xs text-slate-700 has-[:checked]:border-rose-200 has-[:checked]:bg-rose-50 has-[:checked]:text-rose-800 has-[:checked]:line-through">
                            <input type="checkbox" name="{{ $field }}[hidden_statuses][]" value="{{ $status['id'] }}" @checked(in_array($status['id'], $hidden, true)) class="sr-only">
                            {{ $status['name'] }}
                        </label>
                    @endforeach
                </div>
            </div>
        @elseif ($link)
            {{-- Without the workflow to show, keep what was saved rather than clearing it on save. --}}
            @foreach ($hidden as $id)
                <input type="hidden" name="{{ $field }}[hidden_statuses][]" value="{{ $id }}">
            @endforeach
            <p class="text-xs text-slate-500">
                {{ $hidden === [] ? 'No statuses hidden.' : count($hidden).' '.\Illuminate\Support\Str::plural('status', count($hidden)).' hidden.' }}
                {{ $connection ? 'Pilot couldn\'t load this project\'s statuses from Jira just now.' : 'Link your Atlassian account to choose statuses to hide.' }}
            </p>
        @else
            <p class="text-xs text-slate-500">Save first, then choose statuses to hide.</p>
        @endif
    </fieldset>

    <div class="group space-y-1.5 text-sm text-slate-700">
        <label class="flex items-start gap-2">
            <input type="checkbox" name="{{ $field }}[pickup]" value="1" @checked($link?->pickup_by) data-pickup class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
            <span>Pick up tickets labelled <span class="font-mono text-xs">{{ $pickupLabel }}</span> automatically <span class="text-slate-500">(skipping hidden statuses)</span></span>
        </label>
        {{-- Overnight planning only means something once pickup is on, so it stays out of the way until then. --}}
        <label class="ml-6 hidden items-start gap-2 group-has-[[data-pickup]:checked]:flex">
            <input type="checkbox" name="{{ $field }}[overnight]" value="1" @checked($link?->pickup_overnight) class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
            <span>Plan them overnight at half price <span class="text-slate-500">(slower, but costs less)</span></span>
        </label>
        @if ($link && ($blocker = $pickupBlockers[$link->id] ?? null))
            <p class="ml-6 flex items-center gap-1.5 text-xs text-amber-700"><iconify-icon icon="lucide:pause-circle"></iconify-icon> Pickup is paused. {{ $blocker }}</p>
        @elseif ($link?->picksUp())
            <p class="ml-6 flex items-center gap-1.5 text-xs text-slate-500"><iconify-icon icon="lucide:radar"></iconify-icon> Checks every 5 minutes as {{ $link->pickupUser->name }}, up to {{ config('pilot.jira.pickup_per_run') }} tickets at a time.</p>
        @else
            <p class="ml-6 text-xs text-slate-500">When this is on, Pilot checks every 5 minutes and starts a task for each new labelled ticket.</p>
        @endif
    </div>
</div>
