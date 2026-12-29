{{-- One connected Jira project. Saved on its own, so nothing here can change another project's settings. --}}
@php
    $field = "links[{$project->id}][0]";
    $dom = 'jira-link';
    $purpose = $link->purpose;
    $summary = new \App\Services\Jira\JiraLinkSummary($link, $statuses);
    $hidden = $link->hiddenStatusIds();
    $moves = $link->statusMoves();
    $trigger = $link->pickupTrigger();
    $pickupStatuses = $link->pickupStatusIds();
    $asApp = $organisation->usesJiraApp();
    $legend = 'mb-1 text-sm font-medium text-fg';
    $chosen = (string) old("links.{$project->id}.0.repository", $repositories->contains('id', $link->default_repository_id) ? $link->default_repository_id : '');
    $now = $followed[$chosen] ?? $followed[''];
    $rules = $repositories->filter(fn ($repository) => $repository->jiraLabels() !== []);
    $options = \App\Services\Jira\JiraSettings::options($jiraProjects, $project->jiraLinks->pluck('jira_project_key')->reject(fn ($key) => $key === $link->jira_project_key)->all());
    $refused = collect($errors->get('links.*'))->flatten()->unique()->all();
@endphp
<x-layouts.app :title="$name.' in Jira'" width="max-w-4xl" settings="integrations">
    <x-lifna::page-header :title="$name" :subtitle="$name === $link->jira_project_key ? null : $link->jira_project_key.' in Jira'" :breadcrumbs="[['label' => 'Jira', 'url' => route('settings.jira')], ['label' => $link->jira_project_key]]">
        <x-slot:actions>
            <form method="POST" action="{{ route('projects.jira', $project) }}" data-confirm="Disconnect {{ $name }}? Its settings go with it. Tasks already started stay, and nothing changes in Jira.">
                @csrf
                @method('PUT')
                <input type="hidden" name="{{ $field }}[key]" value="{{ $link->jira_project_key }}">
                <input type="hidden" name="{{ $field }}[remove]" value="1">
                <x-lifna::button variant="secondary" icon="lucide:unplug" class="max-sm:h-11">Disconnect</x-lifna::button>
            </form>
        </x-slot:actions>
    </x-lifna::page-header>

    <form method="POST" action="{{ route('projects.jira', $project) }}" class="group/link space-y-6" data-project-jira data-jira-link="{{ $link->jira_project_key }}">
        @csrf
        @method('PUT')
        <input type="hidden" name="{{ $field }}[was]" value="{{ $link->jira_project_key }}">
        @if ($refused)
            <x-lifna::alert tone="danger">{{ implode(' ', $refused) }}</x-lifna::alert>
        @endif
        @unless ($connection)
            <x-lifna::alert tone="info"><a href="{{ route('settings.jira') }}#connection" class="font-medium underline">Link your Atlassian account</a> to see this project's name and statuses.</x-lifna::alert>
        @endunless

        <section aria-labelledby="route-heading">
            <h2 id="route-heading" class="mb-2 text-sm font-semibold text-fg">Repository and workflow</h2>
            <div class="space-y-4 rounded-card border border-line bg-surface p-4 shadow-surface sm:p-5">
                @if ($repositories->isEmpty())
                    <p class="text-sm text-fg-muted">No repositories yet. <a href="{{ route('projects.repositories.create', $project) }}" class="font-medium text-fg underline underline-offset-4">Add a repository</a> to choose where tickets go.</p>
                @else
                    <div class="sm:max-w-md">
                        <x-lifna::label for="jira-link-repository">Its tickets go to</x-lifna::label>
                        <x-lifna::select id="jira-link-repository" name="{{ $field }}[repository]" data-link-repository>
                            <option value="" @selected($chosen === '')>The team's default ({{ $defaultRepository->full_name }})</option>
                            @foreach ($repositories as $repository)
                                <option value="{{ $repository->id }}" @selected($chosen === (string) $repository->id)>{{ $repository->full_name }}</option>
                            @endforeach
                        </x-lifna::select>
                    </div>
                @endif
                <div class="flex items-start gap-2 text-sm" data-followed-workflow aria-live="polite">
                    <iconify-icon icon="lucide:workflow" class="mt-0.5 flex-shrink-0 text-base text-fg-muted" aria-hidden="true"></iconify-icon>
                    <p class="min-w-0 text-fg-muted">Follows the <a href="{{ $now['url'] }}" class="font-medium text-fg underline underline-offset-4 hover:no-underline" data-workflow-name>{{ $now['workflow'] }}</a> workflow, <span data-workflow-why>{{ $now['own'] ? 'chosen for that repository' : 'the team default' }}</span>. The workflow decides when tickets move, get a comment or are assigned.</p>
                </div>
                <script type="application/json" data-followed>@json($followed)</script>
                @if ($rules->isNotEmpty())
                    <p class="text-sm text-fg-muted" data-label-rules>A ticket's labels are checked first: {{ $rules->take(3)->map(fn ($repository) => implode(', ', $repository->jiraLabels()).' goes to '.$repository->full_name)->join('; ') }}{{ $rules->count() > 3 ? ' and '.($rules->count() - 3).' more' : '' }}. <a href="{{ route('settings.jira') }}#routing" class="font-medium text-fg underline underline-offset-4 hover:no-underline">Routing rules</a></p>
                @endif
            </div>
        </section>

        <section aria-labelledby="tickets-heading">
            <h2 id="tickets-heading" class="mb-2 text-sm font-semibold text-fg">Tickets</h2>
            <div class="overflow-hidden rounded-card border border-line bg-surface shadow-surface [&>details:first-child]:border-t-0">
        <x-summary-row title="Which tickets" :summary="$summary->tickets()" data-saved-filters>
            <p class="text-sm text-fg-muted">What everyone in the team sees when they look for a ticket to pick up.</p>
            <div class="sm:w-64">
                <x-lifna::label for="{{ $dom }}-label">Only tickets labelled</x-lifna::label>
                <x-lifna::input id="{{ $dom }}-label" name="{{ $field }}[filter_label]" :value="$link->filter_label" placeholder="Any label" maxlength="100" />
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
        <x-summary-row title="Automatic pick-up" :summary="$summary->pickup()" :badge="$pickupBlocker ? 'Paused' : ($link->picksUp() ? 'On' : 'Off')" :tone="$pickupBlocker ? 'warning' : ($link->picksUp() ? 'success' : 'neutral')" :open="(bool) $pickupBlocker">
            @if ($pickupBlocker)
                <p class="flex items-start gap-1.5 text-sm text-warning-fg"><iconify-icon icon="lucide:pause-circle" class="mt-0.5 flex-shrink-0" aria-hidden="true"></iconify-icon><span>Pickup is paused. {{ $pickupBlocker }}</span></p>
            @endif
            <x-lifna::checkbox :id="$dom.'-pickup'" :name="$field.'[pickup]'" value="1" :checked="(bool) $link->pickup_by" data-pickup label="Pick up tickets automatically"
                :description="'Checks every 5 minutes'.($asApp ? ' as the Pilot app' : ($link->pickupUser ? ' as '.$link->pickupUser->name : '')).', up to '.config('pilot.jira.pickup_per_run').' tickets at a time.'" />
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
                <p class="text-xs text-fg-muted">Tickets in a hidden status are skipped.{{ $link->filter_label ? " The {$link->filter_label} label isn't needed here." : '' }}</p>
            </div>
        </x-summary-row>
            </div>
        </section>

        {{-- Rarely changed, so folded; it opens for a problem inside it. --}}
        <x-lifna::disclosure id="advanced" :level="2" title="Advanced" :summary="$summary->purpose().' · '.lcfirst($summary->overnight())" :open="(bool) $aheadBlocker" class="[&>div>details:first-child]:border-t-0">
            <div>
        <x-summary-row title="What Pilot does" :summary="$summary->purpose()">
            <fieldset>
                <legend class="sr-only">What Pilot does with its tickets</legend>
                <div class="grid gap-2 sm:grid-cols-2">
                    @foreach (\App\Models\JiraProjectLink::PURPOSES as $value => $label)
                        <x-lifna::choice-card :name="$field.'[purpose]'" :value="$value" :checked="$purpose === $value" :label="$label" :description="\App\Models\JiraProjectLink::PURPOSE_HINTS[$value]" :data-purpose="$value" />
                    @endforeach
                </div>
            </fieldset>
        </x-summary-row>
        <x-summary-row title="Updates to Jira" :summary="$summary->updates()" class="hidden group-has-[[data-purpose=support]_:checked]/link:block" data-status-moves>
            {{-- Triage has no workflow steps, so its two moves stay here. Shown once "What Pilot does" is support. --}}
            <fieldset class="space-y-3">
                <legend class="{{ $legend }}">Move the ticket</legend>
                <p class="text-sm text-fg-muted">Pilot always asks first. Nothing moves until someone says so on the task.</p>
                @if ($statuses)
                    @foreach ([
                        \App\Models\JiraProjectLink::STAGE_PICKED_UP => 'When it is picked up, suggest',
                        \App\Models\JiraProjectLink::STAGE_COMMENT_POSTED => 'When a reply is posted, suggest',
                    ] as $stage => $stageLabel)
                        <div class="grid items-center gap-1.5 sm:grid-cols-[15rem_minmax(0,1fr)] sm:gap-3" data-stage="{{ $stage }}">
                            <label for="{{ $dom }}-move-{{ $stage }}" class="text-sm text-fg">{{ $stageLabel }}</label>
                            <div class="sm:max-w-xs">
                                <x-lifna::select id="{{ $dom }}-move-{{ $stage }}" name="{{ $field }}[moves][{{ $stage }}]">
                                    <option value="">No move</option>
                                    @foreach ($statuses as $status)
                                        <option value="{{ $status['id'] }}" @selected(($moves[$stage] ?? null) === $status['id'])>Move to {{ $status['name'] }}</option>
                                    @endforeach
                                </x-lifna::select>
                            </div>
                        </div>
                    @endforeach
                @elseif ($link)
                    <p class="text-xs text-fg-muted">
                        {{ $moves === [] ? 'Tickets are left as they are.' : 'Moves are chosen for '.count($moves).' '.\Illuminate\Support\Str::plural('stage', count($moves)).'.' }}
                        {{ $connection ? 'Pilot couldn\'t load this project\'s statuses from Jira just now.' : 'Link your Atlassian account to choose statuses.' }}
                    </p>
                @else
                    <p class="text-xs text-fg-muted">Save first, then choose which statuses to move tickets to.</p>
                @endif
            </fieldset>
            <p class="text-xs text-fg-muted">Moves and comments show in Jira as {{ $asApp ? 'the Pilot app' : 'whoever picked the ticket up' }}.</p>
        </x-summary-row>
        <x-summary-row title="Overnight planning" :summary="$summary->overnight()" :badge="$aheadBlocker ? 'Paused' : ($summary->plansOvernight() ? 'On' : 'Off')" :tone="$aheadBlocker ? 'warning' : ($summary->plansOvernight() ? 'success' : 'neutral')" :open="(bool) $aheadBlocker" data-plan-ahead>
            @if ($aheadBlocker)
                <p class="flex items-start gap-1.5 text-sm text-warning-fg"><iconify-icon icon="lucide:pause-circle" class="mt-0.5 flex-shrink-0" aria-hidden="true"></iconify-icon><span>Planning ahead is paused. {{ $aheadBlocker }}</span></p>
            @endif
            <p class="text-sm text-fg-muted">Plans at half price. Slower, usually ready within a few hours.</p>
            <fieldset>
                <legend class="{{ $legend }}">Plan this way</legend>
                <x-lifna::checkbox :id="$dom.'-overnight'" :name="$field.'[overnight]'" value="1" :checked="$link->pickup_overnight" label="Tickets Pilot picks up automatically" description="Unticked, Pilot plans them straight away at the normal price." />
                <p class="ml-6 text-xs text-fg-muted group-has-[[data-pickup]:checked]/link:hidden">Automatic pick-up is off, so this does nothing until you turn it on.</p>
                {{-- Planning ahead writes code plans, so triage projects don't offer it. --}}
                <div class="group-has-[[data-purpose=support]_:checked]/link:hidden">
                    <x-lifna::checkbox :id="$dom.'-ahead'" :name="$field.'[plan_ahead]'" value="1" :checked="(bool) $link->plan_ahead_by" data-plan-ahead-on label="To Do tickets nobody has picked up"
                        :description="'Each ticket once, from '.\Illuminate\Support\Carbon::parse(config('pilot.jira.plan_ahead.at'))->format('g A').' UK time, ready for whoever picks it up.'.($link->plansAhead() ? ' Runs as '.($asApp ? 'the Pilot app' : $link->planAheadUser?->name).'.' : '')" />
                    <div class="ml-6 mt-2 hidden space-y-2 group-has-[[data-plan-ahead-on]:checked]/link:block">
                        <div class="flex flex-wrap items-center gap-2 text-sm text-fg">
                            <label for="{{ $dom }}-per-night">Up to</label>
                            <div class="w-20"><x-lifna::input type="number" id="{{ $dom }}-per-night" name="{{ $field }}[plan_ahead_per_night]" :value="$link->planAheadPerNight() ?? 10" min="1" max="{{ \App\Models\JiraProjectLink::MAX_PLAN_AHEAD_PER_NIGHT }}" /></div>
                            <span>tickets a night</span>
                        </div>
                        <x-lifna::checkbox :id="$dom.'-ahead-comment'" :name="$field.'[plan_ahead_comment]'" value="1" :checked="$link->plan_ahead_comment" label="Comment on the ticket with the draft plan" description="Marked as not yet approved" />
                        <p class="text-xs text-fg-muted">Tickets that need design first aren't planned. Pilot labels them <span class="font-mono">{{ config('pilot.jira.plan_ahead.design_label') }}</span> in Jira.</p>
                    </div>
                </div>
            </fieldset>
        </x-summary-row>
        <x-summary-row title="Jira project" :summary="$link->jira_project_key" data-link-key>
            <div class="sm:max-w-md">
                @if ($jiraProjects !== [])
                    <x-lifna::combobox id="jira-link-key" name="{{ $field }}[key]" label="Use another Jira project with these settings" :value="$link->jira_project_key" placeholder="Search by name or key" emptyLabel="No Jira projects match" :options="$options" />
                @else
                    <x-lifna::label for="jira-link-key">Use another Jira project with these settings</x-lifna::label>
                    <x-lifna::input id="jira-link-key" name="{{ $field }}[key]" :value="$link->jira_project_key" maxlength="50" class="font-mono uppercase" />
                @endif
            </div>
            <p class="text-xs text-fg-muted">Check its statuses after saving, as each Jira project has its own.</p>
        </x-summary-row>
            </div>
        </x-lifna::disclosure>

        <div class="flex flex-wrap items-center gap-2">
            <x-lifna::button icon="lucide:check" class="max-sm:h-11">Save</x-lifna::button>
            <x-lifna::button variant="ghost" :href="route('settings.jira')" class="max-sm:h-11">Back to Jira</x-lifna::button>
        </div>
    </form>
</x-layouts.app>
