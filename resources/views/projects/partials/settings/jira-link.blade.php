{{-- One linked Jira project, or the blank one behind "Add a Jira project" when $link is null. --}}
@php
    $field = "links[{$project->id}][{$index}]";
    $dom = "jira-link-{$index}";
    $purpose = $link?->purpose ?? \App\Models\JiraProjectLink::PURPOSE_WORK;
    $statuses = $link ? ($linkStatuses[$link->jira_project_key] ?? null) : null;
    $summary = $link ? new \App\Services\Jira\JiraLinkSummary($link, $statuses) : null;
    $hidden = $link?->hiddenStatusIds() ?? [];
    $moves = $link?->statusMoves() ?? [];
    $trigger = $link?->pickupTrigger() ?? \App\Models\JiraProjectLink::TRIGGER_LABEL;
    $pickupStatuses = $link?->pickupStatusIds() ?? [];
    $pickupBlocker = $link ? ($pickupBlockers[$link->id] ?? null) : null;
    $aheadBlocker = $link ? ($planAheadBlockers[$link->id] ?? null) : null;
    $name = $link ? ($jiraNames[$link->jira_project_key] ?? $link->jira_project_key) : null;
    $asApp = $organisation->usesJiraApp();
    $folds = $link && $project->jiraLinks->count() > 1;
    $legend = 'mb-1 text-sm font-medium text-fg';
    $tag = $folds ? 'details' : 'div';
@endphp
<div class="group/link relative rounded-card border border-line bg-surface shadow-surface" data-jira-link="{{ $link?->jira_project_key }}">
    @if ($link)
        <input type="checkbox" name="{{ $field }}[remove]" value="1" data-remove hidden>
        <div class="flex flex-wrap items-center gap-3 px-4 py-3 text-sm sm:px-5" data-link-removed role="status" tabindex="-1" hidden>
            <x-lifna::brand-logo brand="jira" size="sm" />
            <p class="min-w-0 flex-1 basis-48 text-fg-muted"><span class="font-medium text-fg">{{ $name }}</span> will be removed when you save. Its settings go with it. Tasks already started stay.</p>
            <x-lifna::button size="sm" variant="secondary" type="button" icon="lucide:undo-2" data-link-undo>Undo</x-lifna::button>
        </div>
        {{-- Outside the fold, because a summary can't hold another control. --}}
        <div class="absolute right-4 top-3 z-10 sm:right-5" data-link-menu>
            <x-lifna::dropdown :id="$dom.'-menu'" :ariaLabel="$name.' actions'" icon="lucide:ellipsis" variant="ghost" size="sm" align="right">
                <x-lifna::dropdown-item icon="lucide:arrow-left-right" data-link-change>Use another Jira project</x-lifna::dropdown-item>
                <x-lifna::dropdown-separator />
                <x-lifna::dropdown-item icon="lucide:trash-2" danger data-link-remove>Remove</x-lifna::dropdown-item>
            </x-lifna::dropdown>
        </div>
    @endif
    <{{ $tag }} data-link-body class="group/fold" @if ($folds && ($index === 0 || $pickupBlocker || $aheadBlocker)) open @endif>
        @if ($link)
            <{{ $folds ? 'summary' : 'div' }} @class(['flex min-h-[3.25rem] items-center gap-3 py-3 pl-4 pr-14 sm:pl-5 sm:pr-16', 'cursor-pointer list-none rounded-card outline-none hover:bg-subtle/60 focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-accent/40 [&::-webkit-details-marker]:hidden' => $folds])>
                <x-lifna::brand-logo brand="jira" />
                <span class="min-w-0 flex-1">
                    <span class="block text-sm font-semibold text-fg [overflow-wrap:anywhere]">{{ $name }} @if ($name !== $link->jira_project_key)<span class="ml-1 font-mono text-xs font-normal text-fg-muted">{{ $link->jira_project_key }}</span>@endif</span>
                    @if ($folds)
                        <span class="block text-sm text-fg-muted group-open/fold:hidden">{{ $summary->line() }}</span>
                    @endif
                </span>
                @if ($folds)
                    <iconify-icon icon="lucide:chevron-down" class="flex-shrink-0 text-base text-fg-muted transition-transform group-open/fold:rotate-180 motion-reduce:transition-none" aria-hidden="true"></iconify-icon>
                @endif
            </{{ $folds ? 'summary' : 'div' }}>
        @endif
        <div @class(['px-4 pb-4 sm:px-5', 'pt-4' => ! $link]) data-link-key @if ($link) hidden @endif>
            <x-lifna::label for="{{ $dom }}-key">Jira project</x-lifna::label>
            @if ($jiraProjects !== [])
                <x-lifna::select id="{{ $dom }}-key" name="{{ $field }}[key]">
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
                <x-lifna::input id="{{ $dom }}-key" name="{{ $field }}[key]" :value="$link?->jira_project_key" placeholder="{{ $link ? '' : 'Jira project key, like SHOP' }}" maxlength="50" class="font-mono uppercase" />
            @endif
            @if ($link)
                <p class="mt-1 text-xs text-fg-muted">The new project takes these settings when you save. Check its statuses afterwards.</p>
            @elseif ($repositories->count() > 1)
                <div class="mt-4" data-link-repository>
                    <x-lifna::label for="{{ $dom }}-repository">Its tickets go to</x-lifna::label>
                    <x-lifna::select id="{{ $dom }}-repository" name="{{ $field }}[repository]">
                        <option value="">The team's default repository</option>
                        @foreach ($repositories as $repository)
                            <option value="{{ $repository->id }}">{{ $repository->full_name }}</option>
                        @endforeach
                    </x-lifna::select>
                </div>
            @endif
        </div>

        <div class="overflow-hidden rounded-b-card">
        <x-summary-row title="What Pilot does" :summary="$summary?->purpose() ?? 'Builds changes'">
            <fieldset>
                <legend class="sr-only">What Pilot does with its tickets</legend>
                <div class="grid gap-2 sm:grid-cols-2">
                    @foreach (\App\Models\JiraProjectLink::PURPOSES as $value => $label)
                        <x-lifna::choice-card :name="$field.'[purpose]'" :value="$value" :checked="$purpose === $value" :label="$label" :description="\App\Models\JiraProjectLink::PURPOSE_HINTS[$value]" :data-purpose="$value" />
                    @endforeach
                </div>
            </fieldset>
        </x-summary-row>

        <x-summary-row title="Which tickets" :summary="$summary?->tickets() ?? 'Any label'" data-saved-filters>
            <p class="text-sm text-fg-muted">What everyone in the team sees when they look for a ticket to pick up.</p>
            <div class="sm:w-64">
                <x-lifna::label for="{{ $dom }}-label">Only tickets labelled</x-lifna::label>
                <x-lifna::input id="{{ $dom }}-label" name="{{ $field }}[filter_label]" :value="$link?->filter_label" placeholder="Any label" maxlength="100" />
            </div>
            @if ($statuses)
                <fieldset>
                    <legend class="{{ $legend }}">Hide tickets that are in</legend>
                    <div class="grid grid-cols-2 gap-x-4 sm:grid-cols-3">
                        @foreach ($statuses as $status)
                            <x-lifna::checkbox :name="$field.'[hidden_statuses][]'" :value="$status['id']" :checked="in_array($status['id'], $hidden, true)" :label="$status['name']" />
                        @endforeach
                    </div>
                </fieldset>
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
        </x-summary-row>

        <x-summary-row title="Updates to Jira" :summary="$summary?->updates() ?? 'Comments with the plan and test steps'" data-status-moves>
            <fieldset class="space-y-3">
                <legend class="{{ $legend }}">Move the ticket</legend>
                <p class="text-sm text-fg-muted">Pilot always asks first. Nothing moves until someone says so on the task.</p>
                @if ($statuses)
                    {{-- Both sets are on the page so switching "What Pilot does" shows the right stages before saving. --}}
                    @foreach ([
                        \App\Models\JiraProjectLink::STAGE_PICKED_UP => ['When it is picked up, suggest', 'No move', ''],
                        \App\Models\JiraProjectLink::STAGE_UAT => ['When someone presses Move to UAT', 'Leave it where it is', 'group-has-[[data-purpose=support]_:checked]/link:hidden'],
                        \App\Models\JiraProjectLink::STAGE_COMMENT_POSTED => ['When a reply is posted, suggest', 'No move', 'hidden group-has-[[data-purpose=support]_:checked]/link:grid'],
                    ] as $stage => [$stageLabel, $none, $shown])
                        <div class="grid items-center gap-1.5 sm:grid-cols-[15rem_minmax(0,1fr)] sm:gap-3 {{ $shown }}" data-stage="{{ $stage }}">
                            <label for="{{ $dom }}-move-{{ $stage }}" class="text-sm text-fg">{{ $stageLabel }}</label>
                            <div class="sm:max-w-xs">
                                <x-lifna::select id="{{ $dom }}-move-{{ $stage }}" name="{{ $field }}[moves][{{ $stage }}]">
                                    <option value="">{{ $none }}</option>
                                    @foreach ($statuses as $status)
                                        <option value="{{ $status['id'] }}" @selected(($moves[$stage] ?? null) === $status['id'])>Move to {{ $status['name'] }}</option>
                                    @endforeach
                                </x-lifna::select>
                            </div>
                        </div>
                    @endforeach
                @elseif ($link)
                    @foreach ($moves as $stage => $id)
                        <input type="hidden" name="{{ $field }}[moves][{{ $stage }}]" value="{{ $id }}">
                    @endforeach
                    <p class="text-xs text-fg-muted">
                        {{ $moves === [] ? 'Tickets are left as they are.' : 'Moves are chosen for '.count($moves).' '.\Illuminate\Support\Str::plural('stage', count($moves)).'.' }}
                        {{ $connection ? 'Pilot couldn\'t load this project\'s statuses from Jira just now.' : 'Link your Atlassian account to choose statuses.' }}
                    </p>
                @else
                    <p class="text-xs text-fg-muted">Save first, then choose which statuses to move tickets to.</p>
                @endif
            </fieldset>
            <fieldset class="group-has-[[data-purpose=support]_:checked]/link:hidden">
                <legend class="{{ $legend }}">Comment on the ticket with</legend>
                <x-lifna::checkbox :id="$dom.'-comment-pr'" :name="$field.'[comment_on_pr]'" value="1" :checked="$link?->comment_on_pull_request" label="The pull request link" description="When the pull request opens" />
                {{-- Ticked for a project being linked now; a linked one keeps what its team chose (A68). --}}
                <x-lifna::checkbox :id="$dom.'-comment-plan'" :name="$field.'[comment_on_plan]'" value="1" :checked="$link === null || $link->comment_on_plan_approved" label="The plan" description="Once someone approves it" />
                <x-lifna::checkbox :id="$dom.'-comment-steps'" :name="$field.'[comment_test_steps]'" value="1" :checked="$link === null || $link->comment_test_steps" label="Test steps in plain English" description="When someone reviews the pull request or moves the ticket to UAT" />
            </fieldset>
            <p class="text-xs text-fg-muted">Moves and comments show in Jira as {{ $asApp ? 'the Pilot app' : 'whoever picked the ticket up' }}.</p>
        </x-summary-row>

        <x-summary-row title="Automatic pick-up" :summary="$summary?->pickup() ?? 'People pick up tickets themselves'" :badge="$pickupBlocker ? 'Paused' : ($link?->picksUp() ? 'On' : 'Off')" :tone="$pickupBlocker ? 'warning' : ($link?->picksUp() ? 'success' : 'neutral')" :open="(bool) $pickupBlocker">
            @if ($pickupBlocker)
                <p class="flex items-start gap-1.5 text-sm text-warning-fg"><iconify-icon icon="lucide:pause-circle" class="mt-0.5 flex-shrink-0" aria-hidden="true"></iconify-icon><span>Pickup is paused. {{ $pickupBlocker }}</span></p>
            @endif
            <x-lifna::checkbox :id="$dom.'-pickup'" :name="$field.'[pickup]'" value="1" :checked="(bool) $link?->pickup_by" data-pickup label="Pick up tickets automatically"
                :description="'Checks every 5 minutes'.($asApp ? ' as the Pilot app' : ($link?->pickupUser ? ' as '.$link->pickupUser->name : '')).', up to '.config('pilot.jira.pickup_per_run').' tickets at a time.'" />
            {{-- The trigger and its statuses only matter once pickup is on. --}}
            <div class="hidden space-y-5 group-has-[[data-pickup]:checked]/link:block" data-pickup-trigger>
                <fieldset>
                    <legend class="{{ $legend }}">Start a task when a ticket</legend>
                    @foreach ([
                        \App\Models\JiraProjectLink::TRIGGER_LABEL => 'Is labelled '.$pickupLabel,
                        \App\Models\JiraProjectLink::TRIGGER_STATUS => 'Reaches a status you choose',
                        \App\Models\JiraProjectLink::TRIGGER_EITHER => 'Either of these',
                    ] as $value => $label)
                        <x-lifna::radio :name="$field.'[trigger]'" :value="$value" :checked="$trigger === $value" :data-trigger="$value" :label="$label" />
                    @endforeach
                </fieldset>
                <div class="group-has-[[data-trigger=label]:checked]/link:hidden" data-pickup-statuses>
                    @if ($statuses)
                        <fieldset>
                            <legend class="{{ $legend }}">Statuses that start a task</legend>
                            <div class="grid grid-cols-2 gap-x-4 sm:grid-cols-3">
                                @foreach ($statuses as $status)
                                    <x-lifna::checkbox :name="$field.'[pickup_statuses][]'" :value="$status['id']" :checked="in_array($status['id'], $pickupStatuses, true)" :label="$status['name']" />
                                @endforeach
                            </div>
                        </fieldset>
                    @else
                        @foreach ($pickupStatuses as $id)
                            <input type="hidden" name="{{ $field }}[pickup_statuses][]" value="{{ $id }}">
                        @endforeach
                        <p class="text-xs text-fg-muted">{{ $link ? 'Pilot can\'t show this project\'s statuses right now.' : 'Save first, then choose the statuses.' }}</p>
                    @endif
                </div>
                <p class="text-xs text-fg-muted">Tickets in a hidden status are skipped.{{ $link?->filter_label ? " The {$link->filter_label} label isn't needed here." : '' }}</p>
            </div>
        </x-summary-row>

        <x-summary-row title="Overnight planning" :summary="$summary?->overnight() ?? 'Plans straight away, at the normal price'" :badge="$aheadBlocker ? 'Paused' : ($summary?->plansOvernight() ? 'On' : 'Off')" :tone="$aheadBlocker ? 'warning' : ($summary?->plansOvernight() ? 'success' : 'neutral')" :open="(bool) $aheadBlocker" data-plan-ahead>
            @if ($aheadBlocker)
                <p class="flex items-start gap-1.5 text-sm text-warning-fg"><iconify-icon icon="lucide:pause-circle" class="mt-0.5 flex-shrink-0" aria-hidden="true"></iconify-icon><span>Planning ahead is paused. {{ $aheadBlocker }}</span></p>
            @endif
            <p class="text-sm text-fg-muted">Plans at half price. Slower, usually ready within a few hours.</p>
            <fieldset>
                <legend class="{{ $legend }}">Plan this way</legend>
                <x-lifna::checkbox :id="$dom.'-overnight'" :name="$field.'[overnight]'" value="1" :checked="$link?->pickup_overnight" label="Tickets Pilot picks up automatically" description="Unticked, Pilot plans them straight away at the normal price." />
                <p class="ml-6 text-xs text-fg-muted group-has-[[data-pickup]:checked]/link:hidden">Automatic pick-up is off, so this does nothing until you turn it on.</p>
                {{-- Planning ahead writes code plans, so triage projects don't offer it. --}}
                <div class="group-has-[[data-purpose=support]_:checked]/link:hidden">
                    <x-lifna::checkbox :id="$dom.'-ahead'" :name="$field.'[plan_ahead]'" value="1" :checked="(bool) $link?->plan_ahead_by" data-plan-ahead-on label="To Do tickets nobody has picked up"
                        :description="'Each ticket once, from '.\Illuminate\Support\Carbon::parse(config('pilot.jira.plan_ahead.at'))->format('g A').' UK time, ready for whoever picks it up.'.($link?->plansAhead() ? ' Runs as '.($asApp ? 'the Pilot app' : $link->planAheadUser?->name).'.' : '')" />
                    <div class="ml-6 mt-2 hidden space-y-2 group-has-[[data-plan-ahead-on]:checked]/link:block">
                        <div class="flex flex-wrap items-center gap-2 text-sm text-fg">
                            <label for="{{ $dom }}-per-night">Up to</label>
                            <div class="w-20"><x-lifna::input type="number" id="{{ $dom }}-per-night" name="{{ $field }}[plan_ahead_per_night]" :value="$link?->planAheadPerNight() ?? 10" min="1" max="{{ \App\Models\JiraProjectLink::MAX_PLAN_AHEAD_PER_NIGHT }}" /></div>
                            <span>tickets a night</span>
                        </div>
                        <x-lifna::checkbox :id="$dom.'-ahead-comment'" :name="$field.'[plan_ahead_comment]'" value="1" :checked="$link?->plan_ahead_comment" label="Comment on the ticket with the draft plan" description="Marked as not yet approved" />
                        <p class="text-xs text-fg-muted">Tickets that need design first aren't planned. Pilot labels them <span class="font-mono">{{ config('pilot.jira.plan_ahead.design_label') }}</span> in Jira.</p>
                    </div>
                </div>
            </fieldset>
        </x-summary-row>
        </div>
    </{{ $tag }}>
</div>
