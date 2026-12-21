{{-- One linked Jira project, or the blank row behind "Add a Jira project" when $link is null. --}}
@php($field = "links[{$project->id}][{$index}]")
@php($purpose = $link?->purpose ?? \App\Models\JiraProjectLink::PURPOSE_WORK)
<div @class(['group/link space-y-3 rounded-control px-4 py-3', 'border border-line has-[[data-remove]:checked]:opacity-50' => $link])>
    <div class="flex flex-wrap items-center gap-3">
        @if ($jiraProjects !== [])
            <x-lifna::select name="{{ $field }}[key]" aria-label="Jira project" class="min-w-0 flex-1">
                @unless ($link)
                    <option value="">Choose a Jira project</option>
                @endunless
                @foreach ($jiraProjects as $option)
                    <option value="{{ $option['key'] }}" @selected($link?->jira_project_key === $option['key'])>{{ $option['name'] }} ({{ $option['key'] }})</option>
                @endforeach
                @if ($link && ! in_array($link->jira_project_key, array_column($jiraProjects, 'key'), true))
                    <option value="{{ $link->jira_project_key }}" selected>{{ $link->jira_project_key }}</option>
                @endif
            </x-lifna::select>
        @else
            <x-lifna::input name="{{ $field }}[key]" :value="$link?->jira_project_key" placeholder="{{ $link ? '' : 'Jira project key, like SHOP' }}" aria-label="Jira project key" maxlength="50" class="min-w-0 flex-1 font-mono uppercase" />
        @endif
        @if ($link)
            <label class="inline-flex items-center gap-1.5 text-sm text-fg-muted">
                <input type="checkbox" name="{{ $field }}[remove]" value="1" data-remove class="mt-0.5 h-4 w-4 flex-shrink-0 rounded-[4px] border-line-control bg-surface text-accent transition-colors focus:ring-2 focus:ring-accent/25 focus:ring-offset-0">
                Remove
            </label>
        @endif
    </div>

    <fieldset>
        <legend class="mb-1.5 text-xs font-medium text-fg-muted">What Pilot does with its tickets</legend>
        <div class="grid gap-2 sm:grid-cols-2">
            @foreach (\App\Models\JiraProjectLink::PURPOSES as $value => $label)
                <label class="flex cursor-pointer gap-2.5 rounded-control border border-line px-3 py-2 text-sm has-[:checked]:border-accent-line has-[:checked]:bg-accent-soft">
                    <input type="radio" name="{{ $field }}[purpose]" value="{{ $value }}" @checked($purpose === $value) @if ($value === \App\Models\JiraProjectLink::PURPOSE_SUPPORT) data-purpose-support @endif class="mt-0.5 text-accent-fg focus:ring-accent">
                    <span>
                        <span class="block font-medium text-fg">{{ $label }}</span>
                        <span class="block text-xs text-fg-muted">{{ \App\Models\JiraProjectLink::PURPOSE_HINTS[$value] }}</span>
                    </span>
                </label>
            @endforeach
        </div>
    </fieldset>

    @if ($repositories->count() > 1)
        {{-- The per-repository override of the team default (decided 21 Dec 2026). Labels can still send a ticket elsewhere. --}}
        <div class="flex flex-wrap items-center gap-2 text-sm text-fg-muted" data-link-repository>
            <label for="{{ $field }}-repository">Its tickets go to</label>
            <x-lifna::select id="{{ $field }}-repository" name="{{ $field }}[repository]" class="min-w-0">
                <option value="">The team's default repository</option>
                @foreach ($repositories as $repository)
                    <option value="{{ $repository->id }}" @selected($link?->default_repository_id === $repository->id)>{{ $repository->full_name }}</option>
                @endforeach
            </x-lifna::select>
        </div>
    @endif

    <fieldset class="space-y-2" data-saved-filters>
        <legend class="mb-1.5 text-xs font-medium text-fg-muted">Saved filters <span class="font-normal">(applied whenever anyone in the team lists these tickets)</span></legend>
        <div class="flex flex-wrap items-center gap-2 text-sm text-fg-muted">
            <label for="{{ $field }}-label">Only tickets labelled</label>
            {{-- The input fills its box, so the box sets the width. --}}
            <div class="w-40"><x-lifna::input id="{{ $field }}-label" name="{{ $field }}[filter_label]" :value="$link?->filter_label" placeholder="Any label" maxlength="100" /></div>
        </div>
        @php($statuses = $link ? ($linkStatuses[$link->jira_project_key] ?? null) : null)
        @php($hidden = $link?->hiddenStatusIds() ?? [])
        @if ($statuses)
            <div>
                <p class="mb-1.5 text-sm text-fg-muted">Hide tickets in these statuses</p>
                <div class="flex flex-wrap gap-1.5">
                    @foreach ($statuses as $status)
                        <label class="inline-flex cursor-pointer items-center gap-1.5 rounded-full border border-line px-2.5 py-1 text-xs text-fg-muted has-[:checked]:border-danger-line has-[:checked]:bg-danger-soft has-[:checked]:text-danger-fg has-[:checked]:line-through">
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
            <p class="text-xs text-fg-muted">
                {{ $hidden === [] ? 'No statuses hidden.' : count($hidden).' '.\Illuminate\Support\Str::plural('status', count($hidden)).' hidden.' }}
                {{ $connection ? 'Pilot couldn\'t load this project\'s statuses from Jira just now.' : 'Link your Atlassian account to choose statuses to hide.' }}
            </p>
        @else
            <p class="text-xs text-fg-muted">Save first, then choose statuses to hide.</p>
        @endif
    </fieldset>

    @php($moves = $link?->statusMoves() ?? [])
    <fieldset class="space-y-2" data-status-moves>
        <legend class="mb-1.5 text-xs font-medium text-fg-muted">Update the Jira ticket as the task moves on <span class="font-normal">({{ $organisation->usesJiraApp() ? 'as the Pilot app' : 'as whoever picked the ticket up' }})</span></legend>
        @if ($statuses)
            {{-- Both sets are on the page so switching "What Pilot does" shows the right stages before saving. --}}
            <div class="space-y-2">
                @foreach (\App\Models\JiraProjectLink::MOVE_STAGES as $stage)
                    @php($stageLabel = $stage === \App\Models\JiraProjectLink::STAGE_UAT ? 'Move to UAT button' : \App\Models\JiraProjectLink::STAGES[$stage])
                    @php($forSupport = $stage !== \App\Models\JiraProjectLink::STAGE_UAT)
                    @php($forWork = $stage !== \App\Models\JiraProjectLink::STAGE_COMMENT_POSTED)
                    <label @class([
                        'flex items-center gap-3 text-sm text-fg-muted',
                        'group-has-[[data-purpose-support]:checked]/link:hidden' => ! $forSupport,
                        'hidden group-has-[[data-purpose-support]:checked]/link:flex' => ! $forWork,
                    ]) data-stage="{{ $stage }}">
                        <span class="w-40 shrink-0">{{ $stageLabel }}</span>
                        <x-lifna::select name="{{ $field }}[moves][{{ $stage }}]" class="min-w-0 flex-1 sm:max-w-xs">
                            <option value="">Leave as it is</option>
                            @foreach ($statuses as $status)
                                <option value="{{ $status['id'] }}" @selected(($moves[$stage] ?? null) === $status['id'])>Move to {{ $status['name'] }}</option>
                            @endforeach
                        </x-lifna::select>
                    </label>
                @endforeach
            </div>
            <p class="text-xs text-fg-muted group-has-[[data-purpose-support]:checked]/link:hidden">Pilot only moves tickets on its own when it picks them up. Moving to UAT waits for someone to press Move to UAT on the task.</p>
        @elseif ($link)
            @foreach ($moves as $stage => $id)
                <input type="hidden" name="{{ $field }}[moves][{{ $stage }}]" value="{{ $id }}">
            @endforeach
            <p class="text-xs text-fg-muted">
                {{ $moves === [] ? 'Tickets are left as they are.' : 'Moves tickets at '.count($moves).' '.\Illuminate\Support\Str::plural('stage', count($moves)).'.' }}
                {{ $connection ? 'Pilot couldn\'t load this project\'s statuses from Jira just now.' : 'Link your Atlassian account to choose statuses.' }}
            </p>
        @else
            <p class="text-xs text-fg-muted">Save first, then choose which statuses to move tickets to.</p>
        @endif
        <label class="flex items-start gap-2 text-sm text-fg-muted group-has-[[data-purpose-support]:checked]/link:hidden">
            <input type="checkbox" name="{{ $field }}[comment_on_pr]" value="1" @checked($link?->comment_on_pull_request) class="mt-0.5 h-4 w-4 flex-shrink-0 rounded-[4px] border-line-control bg-surface text-accent transition-colors focus:ring-2 focus:ring-accent/25 focus:ring-offset-0">
            <span>Comment on the ticket with the pull request link when one opens</span>
        </label>
        <label class="flex items-start gap-2 text-sm text-fg-muted group-has-[[data-purpose-support]:checked]/link:hidden">
            <input type="checkbox" name="{{ $field }}[comment_on_plan]" value="1" @checked($link?->comment_on_plan_approved) class="mt-0.5 h-4 w-4 flex-shrink-0 rounded-[4px] border-line-control bg-surface text-accent transition-colors focus:ring-2 focus:ring-accent/25 focus:ring-offset-0">
            <span>Comment with the plan once someone approves it</span>
        </label>
        <label class="flex items-start gap-2 text-sm text-fg-muted group-has-[[data-purpose-support]:checked]/link:hidden">
            <input type="checkbox" name="{{ $field }}[comment_test_steps]" value="1" @checked($link?->comment_test_steps) class="mt-0.5 h-4 w-4 flex-shrink-0 rounded-[4px] border-line-control bg-surface text-accent transition-colors focus:ring-2 focus:ring-accent/25 focus:ring-offset-0">
            <span>Comment with plain-English test steps when someone moves the ticket to UAT</span>
        </label>
    </fieldset>

    <div class="group space-y-1.5 text-sm text-fg-muted">
        <label class="flex items-start gap-2">
            <input type="checkbox" name="{{ $field }}[pickup]" value="1" @checked($link?->pickup_by) data-pickup class="mt-0.5 h-4 w-4 flex-shrink-0 rounded-[4px] border-line-control bg-surface text-accent transition-colors focus:ring-2 focus:ring-accent/25 focus:ring-offset-0">
            <span>Pick up tickets automatically <span class="text-fg-muted">(skipping hidden statuses)</span></span>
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
                        <input type="radio" name="{{ $field }}[trigger]" value="{{ $value }}" @checked($trigger === $value) @if ($value === \App\Models\JiraProjectLink::TRIGGER_LABEL) data-trigger-label @endif class="text-accent-fg focus:ring-accent">
                        {{ $label }}
                    </label>
                @endforeach
            </div>
            @php($pickupStatuses = $link?->pickupStatusIds() ?? [])
            <div class="group-has-[[data-trigger-label]:checked]/trigger:hidden" data-pickup-statuses>
                @if ($statuses)
                    <p class="mb-1.5 text-xs text-fg-muted">Start a task when a ticket that isn't a task yet reaches one of these statuses</p>
                    <div class="flex flex-wrap gap-1.5">
                        @foreach ($statuses as $status)
                            <label class="inline-flex cursor-pointer items-center gap-1.5 rounded-full border border-line px-2.5 py-1 text-xs text-fg-muted has-[:checked]:border-accent-line has-[:checked]:bg-accent-soft has-[:checked]:text-accent-fg">
                                <input type="checkbox" name="{{ $field }}[pickup_statuses][]" value="{{ $status['id'] }}" @checked(in_array($status['id'], $pickupStatuses, true)) class="sr-only">
                                {{ $status['name'] }}
                            </label>
                        @endforeach
                    </div>
                @else
                    @foreach ($pickupStatuses as $id)
                        <input type="hidden" name="{{ $field }}[pickup_statuses][]" value="{{ $id }}">
                    @endforeach
                    <p class="text-xs text-fg-muted">{{ $link ? 'Pilot can\'t show this project\'s statuses right now.' : 'Save first, then choose the statuses.' }}</p>
                @endif
            </div>
        </div>
        {{-- Overnight planning only means something once pickup is on, so it stays out of the way until then. --}}
        <label class="ml-6 hidden items-start gap-2 group-has-[[data-pickup]:checked]:flex">
            <input type="checkbox" name="{{ $field }}[overnight]" value="1" @checked($link?->pickup_overnight) class="mt-0.5 h-4 w-4 flex-shrink-0 rounded-[4px] border-line-control bg-surface text-accent transition-colors focus:ring-2 focus:ring-accent/25 focus:ring-offset-0">
            <span>Plan them overnight at half price <span class="text-fg-muted">(slower, but costs less)</span></span>
        </label>
        @if ($link && ($blocker = $pickupBlockers[$link->id] ?? null))
            <p class="ml-6 flex items-center gap-1.5 text-xs text-warning-fg"><iconify-icon icon="lucide:pause-circle"></iconify-icon> Pickup is paused. {{ $blocker }}</p>
        @elseif ($link?->picksUp())
            <p class="ml-6 flex items-center gap-1.5 text-xs text-fg-muted"><iconify-icon icon="lucide:radar"></iconify-icon> Checks every 5 minutes as {{ $organisation->usesJiraApp() ? 'the Pilot app' : $link->pickupUser->name }}, up to {{ config('pilot.jira.pickup_per_run') }} tickets at a time.</p>
        @else
            <p class="ml-6 text-xs text-fg-muted">When this is on, Pilot checks every 5 minutes and starts a task for each new ticket that matches.</p>
        @endif
    </div>

    {{-- Workflow automations. Planning ahead writes code plans, so triage projects don't offer it. --}}
    <fieldset class="group/ahead space-y-1.5 text-sm text-fg-muted group-has-[[data-purpose-support]:checked]/link:hidden" data-plan-ahead>
        <legend class="mb-1.5 text-xs font-medium text-fg-muted">Automations</legend>
        <label class="flex items-start gap-2">
            <input type="checkbox" name="{{ $field }}[plan_ahead]" value="1" @checked($link?->plan_ahead_by) data-plan-ahead-on class="mt-0.5 h-4 w-4 flex-shrink-0 rounded-[4px] border-line-control bg-surface text-accent transition-colors focus:ring-2 focus:ring-accent/25 focus:ring-offset-0">
            <span>Plan To Do tickets overnight <span class="text-fg-muted">(each ticket once, at half price, ready for whoever picks it up)</span></span>
        </label>
        <div class="ml-6 hidden space-y-1.5 group-has-[[data-plan-ahead-on]:checked]/ahead:block">
            <div class="flex flex-wrap items-center gap-2">
                <label for="{{ $field }}-per-night">Up to</label>
                <div class="w-20"><x-lifna::input type="number" id="{{ $field }}-per-night" name="{{ $field }}[plan_ahead_per_night]" :value="$link?->planAheadPerNight() ?? 10" min="1" max="{{ \App\Models\JiraProjectLink::MAX_PLAN_AHEAD_PER_NIGHT }}" /></div>
                <span>tickets a night</span>
            </div>
            <label class="flex items-start gap-2">
                <input type="checkbox" name="{{ $field }}[plan_ahead_comment]" value="1" @checked($link?->plan_ahead_comment) class="mt-0.5 h-4 w-4 flex-shrink-0 rounded-[4px] border-line-control bg-surface text-accent transition-colors focus:ring-2 focus:ring-accent/25 focus:ring-offset-0">
                <span>Comment on the ticket with the draft plan <span class="text-fg-muted">(marked as not yet approved)</span></span>
            </label>
            <p class="text-xs text-fg-muted">Claude flags tickets that need design first instead of planning them, and Pilot labels them <span class="font-mono">{{ config('pilot.jira.plan_ahead.design_label') }}</span> in Jira.</p>
        </div>
        @if ($link && ($blocker = $planAheadBlockers[$link->id] ?? null))
            <p class="ml-6 flex items-center gap-1.5 text-xs text-warning-fg"><iconify-icon icon="lucide:pause-circle"></iconify-icon> Planning ahead is paused. {{ $blocker }}</p>
        @elseif ($link?->plansAhead())
            <p class="ml-6 flex items-center gap-1.5 text-xs text-fg-muted"><iconify-icon icon="lucide:moon"></iconify-icon> Runs at {{ \Illuminate\Support\Carbon::parse(config('pilot.jira.plan_ahead.at'))->format('g A') }} UK time as {{ $organisation->usesJiraApp() ? 'the Pilot app' : $link->planAheadUser->name }}.</p>
        @endif
    </fieldset>
</div>
