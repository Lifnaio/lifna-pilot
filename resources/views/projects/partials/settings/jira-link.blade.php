{{-- One linked Jira project, or the blank row behind "Add a Jira project" when $link is null. --}}
@php($field = "links[{$project->id}][{$index}]")
@php($purpose = $link?->purpose ?? \App\Models\JiraProjectLink::PURPOSE_WORK)
<div @class(['group/link space-y-3 rounded-lg px-4 py-3', 'border border-slate-200 has-[[data-remove]:checked]:opacity-50' => $link])>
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
                    <input type="radio" name="{{ $field }}[purpose]" value="{{ $value }}" @checked($purpose === $value) @if ($value === \App\Models\JiraProjectLink::PURPOSE_SUPPORT) data-purpose-support @endif class="mt-0.5 text-purple-700 focus:ring-purple-700">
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
            {{-- The input fills its box, so the box sets the width. --}}
            <div class="w-40"><x-lifna::input id="{{ $field }}-label" name="{{ $field }}[filter_label]" :value="$link?->filter_label" placeholder="Any label" maxlength="100" /></div>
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

    @php($moves = $link?->statusMoves() ?? [])
    <fieldset class="space-y-2" data-status-moves>
        <legend class="mb-1.5 text-xs font-medium text-slate-500">Update the Jira ticket as the task moves on <span class="font-normal">({{ $organisation->usesJiraApp() ? 'as the Pilot app' : 'as whoever picked the ticket up' }})</span></legend>
        @if ($statuses)
            {{-- Both sets are on the page so switching "What Pilot does" shows the right stages before saving. --}}
            <div class="space-y-2">
                @foreach (\App\Models\JiraProjectLink::MOVE_STAGES as $stage)
                    @php($stageLabel = $stage === \App\Models\JiraProjectLink::STAGE_UAT ? 'Move to UAT button' : \App\Models\JiraProjectLink::STAGES[$stage])
                    @php($forSupport = $stage !== \App\Models\JiraProjectLink::STAGE_UAT)
                    @php($forWork = $stage !== \App\Models\JiraProjectLink::STAGE_COMMENT_POSTED)
                    <label @class([
                        'flex items-center gap-3 text-sm text-slate-700',
                        'group-has-[[data-purpose-support]:checked]/link:hidden' => ! $forSupport,
                        'hidden group-has-[[data-purpose-support]:checked]/link:flex' => ! $forWork,
                    ]) data-stage="{{ $stage }}">
                        <span class="w-40 shrink-0">{{ $stageLabel }}</span>
                        <select name="{{ $field }}[moves][{{ $stage }}]" class="min-w-0 flex-1 rounded-lg border-slate-300 py-1 text-sm sm:max-w-xs shadow-sm focus:border-purple-700 focus:ring-purple-700">
                            <option value="">Leave as it is</option>
                            @foreach ($statuses as $status)
                                <option value="{{ $status['id'] }}" @selected(($moves[$stage] ?? null) === $status['id'])>Move to {{ $status['name'] }}</option>
                            @endforeach
                        </select>
                    </label>
                @endforeach
            </div>
            <p class="text-xs text-slate-500 group-has-[[data-purpose-support]:checked]/link:hidden">Pilot only moves tickets on its own when it picks them up. Moving to UAT waits for someone to press Move to UAT on the task.</p>
        @elseif ($link)
            @foreach ($moves as $stage => $id)
                <input type="hidden" name="{{ $field }}[moves][{{ $stage }}]" value="{{ $id }}">
            @endforeach
            <p class="text-xs text-slate-500">
                {{ $moves === [] ? 'Tickets are left as they are.' : 'Moves tickets at '.count($moves).' '.\Illuminate\Support\Str::plural('stage', count($moves)).'.' }}
                {{ $connection ? 'Pilot couldn\'t load this project\'s statuses from Jira just now.' : 'Link your Atlassian account to choose statuses.' }}
            </p>
        @else
            <p class="text-xs text-slate-500">Save first, then choose which statuses to move tickets to.</p>
        @endif
        <label class="flex items-start gap-2 text-sm text-slate-700 group-has-[[data-purpose-support]:checked]/link:hidden">
            <input type="checkbox" name="{{ $field }}[comment_on_pr]" value="1" @checked($link?->comment_on_pull_request) class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
            <span>Comment on the ticket with the pull request link when one opens</span>
        </label>
        <label class="flex items-start gap-2 text-sm text-slate-700 group-has-[[data-purpose-support]:checked]/link:hidden">
            <input type="checkbox" name="{{ $field }}[comment_on_plan]" value="1" @checked($link?->comment_on_plan_approved) class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
            <span>Comment with the plan once someone approves it</span>
        </label>
        <label class="flex items-start gap-2 text-sm text-slate-700 group-has-[[data-purpose-support]:checked]/link:hidden">
            <input type="checkbox" name="{{ $field }}[comment_test_steps]" value="1" @checked($link?->comment_test_steps) class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
            <span>Comment with plain-English test steps when someone moves the ticket to UAT</span>
        </label>
    </fieldset>

    <div class="group space-y-1.5 text-sm text-slate-700">
        <label class="flex items-start gap-2">
            <input type="checkbox" name="{{ $field }}[pickup]" value="1" @checked($link?->pickup_by) data-pickup class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
            <span>Pick up tickets automatically <span class="text-slate-500">(skipping hidden statuses)</span></span>
        </label>
        @php($trigger = $link?->pickupTrigger() ?? \App\Models\JiraProjectLink::TRIGGER_LABEL)
        {{-- The trigger and its statuses only matter once pickup is on. --}}
        <div class="group/trigger ml-6 hidden space-y-2 group-has-[[data-pickup]:checked]:block" data-pickup-trigger>
            <div class="flex flex-wrap gap-x-4 gap-y-1">
                @foreach ([
                    \App\Models\JiraProjectLink::TRIGGER_LABEL => new \Illuminate\Support\HtmlString('When labelled <span class="font-mono text-xs">'.e($pickupLabel).'</span>'),
                    \App\Models\JiraProjectLink::TRIGGER_STATUS => 'When they reach a status',
                    \App\Models\JiraProjectLink::TRIGGER_EITHER => 'Either',
                ] as $value => $label)
                    <label class="inline-flex items-center gap-1.5">
                        <input type="radio" name="{{ $field }}[trigger]" value="{{ $value }}" @checked($trigger === $value) @if ($value === \App\Models\JiraProjectLink::TRIGGER_LABEL) data-trigger-label @endif class="text-purple-700 focus:ring-purple-700">
                        {{ $label }}
                    </label>
                @endforeach
            </div>
            @php($pickupStatuses = $link?->pickupStatusIds() ?? [])
            <div class="group-has-[[data-trigger-label]:checked]/trigger:hidden" data-pickup-statuses>
                @if ($statuses)
                    <p class="mb-1.5 text-xs text-slate-500">Start a task when a ticket that isn't a task yet reaches one of these statuses</p>
                    <div class="flex flex-wrap gap-1.5">
                        @foreach ($statuses as $status)
                            <label class="inline-flex cursor-pointer items-center gap-1.5 rounded-full border border-slate-200 px-2.5 py-1 text-xs text-slate-700 has-[:checked]:border-purple-300 has-[:checked]:bg-purple-50 has-[:checked]:text-purple-800">
                                <input type="checkbox" name="{{ $field }}[pickup_statuses][]" value="{{ $status['id'] }}" @checked(in_array($status['id'], $pickupStatuses, true)) class="sr-only">
                                {{ $status['name'] }}
                            </label>
                        @endforeach
                    </div>
                @else
                    @foreach ($pickupStatuses as $id)
                        <input type="hidden" name="{{ $field }}[pickup_statuses][]" value="{{ $id }}">
                    @endforeach
                    <p class="text-xs text-slate-500">{{ $link ? 'Pilot can\'t show this project\'s statuses right now.' : 'Save first, then choose the statuses.' }}</p>
                @endif
            </div>
        </div>
        {{-- Overnight planning only means something once pickup is on, so it stays out of the way until then. --}}
        <label class="ml-6 hidden items-start gap-2 group-has-[[data-pickup]:checked]:flex">
            <input type="checkbox" name="{{ $field }}[overnight]" value="1" @checked($link?->pickup_overnight) class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
            <span>Plan them overnight at half price <span class="text-slate-500">(slower, but costs less)</span></span>
        </label>
        @if ($link && ($blocker = $pickupBlockers[$link->id] ?? null))
            <p class="ml-6 flex items-center gap-1.5 text-xs text-amber-700"><iconify-icon icon="lucide:pause-circle"></iconify-icon> Pickup is paused. {{ $blocker }}</p>
        @elseif ($link?->picksUp())
            <p class="ml-6 flex items-center gap-1.5 text-xs text-slate-500"><iconify-icon icon="lucide:radar"></iconify-icon> Checks every 5 minutes as {{ $organisation->usesJiraApp() ? 'the Pilot app' : $link->pickupUser->name }}, up to {{ config('pilot.jira.pickup_per_run') }} tickets at a time.</p>
        @else
            <p class="ml-6 text-xs text-slate-500">When this is on, Pilot checks every 5 minutes and starts a task for each new ticket that matches.</p>
        @endif
    </div>

    {{-- Workflow automations. Planning ahead writes code plans, so triage projects don't offer it. --}}
    <fieldset class="group/ahead space-y-1.5 text-sm text-slate-700 group-has-[[data-purpose-support]:checked]/link:hidden" data-plan-ahead>
        <legend class="mb-1.5 text-xs font-medium text-slate-500">Automations</legend>
        <label class="flex items-start gap-2">
            <input type="checkbox" name="{{ $field }}[plan_ahead]" value="1" @checked($link?->plan_ahead_by) data-plan-ahead-on class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
            <span>Plan To Do tickets overnight <span class="text-slate-500">(each ticket once, at half price, ready for whoever picks it up)</span></span>
        </label>
        <div class="ml-6 hidden space-y-1.5 group-has-[[data-plan-ahead-on]:checked]/ahead:block">
            <div class="flex flex-wrap items-center gap-2">
                <label for="{{ $field }}-per-night">Up to</label>
                <div class="w-20"><x-lifna::input type="number" id="{{ $field }}-per-night" name="{{ $field }}[plan_ahead_per_night]" :value="$link?->planAheadPerNight() ?? 10" min="1" max="{{ \App\Models\JiraProjectLink::MAX_PLAN_AHEAD_PER_NIGHT }}" /></div>
                <span>tickets a night</span>
            </div>
            <label class="flex items-start gap-2">
                <input type="checkbox" name="{{ $field }}[plan_ahead_comment]" value="1" @checked($link?->plan_ahead_comment) class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                <span>Comment on the ticket with the draft plan <span class="text-slate-500">(marked as not yet approved)</span></span>
            </label>
            <p class="text-xs text-slate-500">Claude flags tickets that need design first instead of planning them, and Pilot labels them <span class="font-mono">{{ config('pilot.jira.plan_ahead.design_label') }}</span> in Jira.</p>
        </div>
        @if ($link && ($blocker = $planAheadBlockers[$link->id] ?? null))
            <p class="ml-6 flex items-center gap-1.5 text-xs text-amber-700"><iconify-icon icon="lucide:pause-circle"></iconify-icon> Planning ahead is paused. {{ $blocker }}</p>
        @elseif ($link?->plansAhead())
            <p class="ml-6 flex items-center gap-1.5 text-xs text-slate-500"><iconify-icon icon="lucide:moon"></iconify-icon> Runs at {{ \Illuminate\Support\Carbon::parse(config('pilot.jira.plan_ahead.at'))->format('g A') }} UK time as {{ $organisation->usesJiraApp() ? 'the Pilot app' : $link->planAheadUser->name }}.</p>
        @endif
    </fieldset>
</div>
