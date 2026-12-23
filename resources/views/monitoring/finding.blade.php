@php
    $testing = $finding->category === \App\Enums\MonitoringCategory::Testing;
    $details = $finding->details;
    $can = fn (string $action) => in_array($action, $actions, true);
    $act = fn (string $action) => route('monitoring.findings.act', [$finding->key, $action]);
    // The advice decides which action leads: a development task only where code may be the answer.
    $primary = $can('task') ? 'task' : ($can('investigate') ? 'investigate' : null);
@endphp
<x-monitoring.page :title="$finding->title" :subtitle="$finding->summary" :breadcrumbs="$testing
    ? [['label' => 'Testing', 'url' => route('testing.overview')], ['label' => 'Regressions', 'url' => route('testing.regressions')], ['label' => 'Regression']]
    : [['label' => 'Monitoring', 'url' => route('monitoring.overview')], ['label' => 'Findings', 'url' => route('monitoring.findings')], ['label' => $finding->capabilityLabel()]]">

    <div class="mb-6 flex flex-wrap items-center gap-x-4 gap-y-3 border-b border-line pb-5" data-finding-actions>
        <x-monitoring.severity :of="$finding->severity" />
        <x-monitoring.status :of="$finding->status" />
        <div class="flex flex-wrap items-center gap-2 sm:ml-auto">
            @if ($finding->task)
                <x-lifna::button icon="lucide:arrow-right" :href="route('projects.tasks.show', [$finding->task->project_id, $finding->task])">Open task</x-lifna::button>
            @endif
            @foreach (['task' => ['Create task', 'lucide:sparkles'], 'investigate' => ['Investigate with Pilot', 'lucide:search-code']] as $action => [$label, $icon])
                @if ($can($action))
                    <form method="POST" action="{{ $act($action) }}">@csrf<x-lifna::button :variant="$primary === $action ? 'primary' : 'secondary'" :icon="$icon">{{ $label }}</x-lifna::button></form>
                @endif
            @endforeach
            @if ($can('ticket') && $ticketProjects)
                <x-lifna::button type="button" variant="secondary" icon="lucide:ticket" data-lifna-open="create-ticket">Create ticket</x-lifna::button>
            @elseif ($can('ticket'))
                <form method="POST" action="{{ $act('ticket') }}">@csrf<x-lifna::button variant="secondary" icon="lucide:ticket">Create ticket</x-lifna::button></form>
            @endif
            @foreach (['acknowledge' => ['Acknowledge', 'lucide:check'], 'recheck' => ['Check again', 'lucide:refresh-cw'], 'reopen' => ['Open again', 'lucide:undo-2']] as $action => [$label, $icon])
                @if ($can($action))
                    <form method="POST" action="{{ $act($action) }}">@csrf<x-lifna::button variant="secondary" :icon="$icon">{{ $label }}</x-lifna::button></form>
                @endif
            @endforeach
        </div>
    </div>

    <div class="grid gap-x-10 gap-y-8 lg:grid-cols-[minmax(0,1fr)_18rem]">
        <div class="min-w-0 space-y-8">
            @if ($finding->status === \App\Enums\FindingStatus::AwaitingVerification)
                <x-lifna::alert tone="info" title="The fix is merged. It hasn't been confirmed yet." :live="false">Merging isn't proof. The next successful check decides, or check again now.@if ($details['verify'] ?? null) It is fixed when: {{ lcfirst($details['verify']) }}@endif</x-lifna::alert>
            @endif

            @isset($details['comparison'])
                <x-testing.comparison :comparison="$details['comparison']" />
                @if ($details['baseline'] ?? false)
                    <div class="rounded-card border border-line bg-surface px-4 py-4 text-sm shadow-surface" data-baseline>
                        <h2 class="font-semibold text-fg">Was this change meant?</h2>
                        <p class="mt-1 text-fg-muted">Accepting makes the new picture the one later runs are compared with. A person always decides; Pilot never accepts one itself.</p>
                        @if ($can('accept-baseline'))
                            <form method="POST" action="{{ $act('accept-baseline') }}" class="mt-3" data-confirm="Make the new picture the approved one?">@csrf<x-lifna::button size="sm" variant="secondary" icon="lucide:image">Accept the new picture</x-lifna::button></form>
                        @elseif ($finding->status->isActive())
                            <p class="mt-2 text-fg-muted">Someone who approves plans can accept it.</p>
                        @endif
                    </div>
                @endif
            @endisset

            @if ($details['impact'] ?? null)
                <section aria-labelledby="impact"><h2 id="impact" class="mb-1 text-sm font-semibold text-fg">Why it matters</h2><p class="max-w-prose text-sm text-fg">{{ $details['impact'] }}</p></section>
            @endif

            <section aria-labelledby="next">
                <h2 id="next" class="mb-1 text-sm font-semibold text-fg">What to do next</h2>
                <p class="max-w-prose text-sm text-fg-muted">{{ $finding->kind->advice() }}</p>
                @if ($details['steps'] ?? [])
                    <ol class="mt-2 max-w-prose list-decimal space-y-1 pl-5 text-sm text-fg marker:text-fg-muted">@foreach ($details['steps'] as $step)<li>{{ $step }}</li>@endforeach</ol>
                @endif
            </section>

            @if ($details['causes'] ?? [])
                <section aria-labelledby="causes">
                    <h2 id="causes" class="mb-2 text-sm font-semibold text-fg">What may have caused it</h2>
                    <ul class="divide-y divide-line rounded-card border border-line bg-surface shadow-surface">
                        @foreach ($details['causes'] as [$cause, $confidence])
                            <li class="flex items-start justify-between gap-4 px-4 py-2.5 text-sm"><span class="text-fg">{{ $cause }}</span><x-lifna::badge class="flex-shrink-0">{{ $confidence }}</x-lifna::badge></li>
                        @endforeach
                    </ul>
                </section>
            @endif

            <section aria-labelledby="evidence">
                <h2 id="evidence" class="mb-2 text-sm font-semibold text-fg">Evidence</h2>
                @if ($details['evidence'] ?? [])
                    <dl class="divide-y divide-line rounded-card border border-line bg-surface shadow-surface">
                        @foreach ($details['evidence'] as [$label, $value])
                            <div class="grid gap-x-6 px-4 py-2.5 text-sm sm:grid-cols-[11rem_minmax(0,1fr)]"><dt class="text-fg-muted">{{ $label }}</dt><dd class="text-fg [overflow-wrap:anywhere]">{{ $value }}</dd></div>
                        @endforeach
                    </dl>
                @else
                    <p class="text-sm text-fg-muted">This check didn't keep any more detail.</p>
                @endif
                <p class="mt-2 text-xs text-fg-muted">From {{ $finding->source }}, <time datetime="{{ $finding->lastSeen->toIso8601String() }}">{{ $finding->lastSeen->format('j M Y, H:i') }}</time>.</p>
                @isset($details['sample'])
                    <x-lifna::code-block class="mt-3" filename="One example, with personal data removed" :copy="false">{{ $details['sample'] }}</x-lifna::code-block>
                @endisset
            </section>

            @if ($details['history'] ?? [])
                @php($points = count($details['history']))
                <div class="-mx-4 overflow-x-clip px-4">
                    <x-lifna::chart title="Over time" :level="2" type="line" axis height="h-28" :series="[['label' => $finding->capabilityLabel(), 'values' => $details['history'], 'tone' => 'ink']]"
                        :labels="collect(range($points, 1))->map(fn ($n) => $n === 1 ? 'Latest' : ($n - 1).' '.Str::plural('reading', $n - 1).' ago')->all()" description="The last {{ $points }} readings, oldest first." :format="fn ($value) => number_format($value, floor($value) == $value ? 0 : 1)" />
                </div>
            @endif

            @if ($details['deployments'] ?? [])
                <section aria-labelledby="deployments">
                    <h2 id="deployments" class="mb-2 text-sm font-semibold text-fg">Deployed shortly before</h2>
                    <ul class="divide-y divide-line rounded-card border border-line bg-surface shadow-surface">
                        @foreach ($details['deployments'] as $deployment)
                            <li class="flex flex-wrap items-baseline gap-x-3 px-4 py-2.5 text-sm"><code class="font-mono text-xs text-fg-muted">{{ $deployment['ref'] }}</code><span class="text-fg">{{ $deployment['what'] }}</span><span class="text-xs text-fg-muted sm:ml-auto">{{ now()->subMinutes($deployment['when'])->diffForHumans() }}</span></li>
                        @endforeach
                    </ul>
                    <p class="mt-2 text-xs text-fg-muted">Being close in time doesn't prove a deployment caused this.</p>
                </section>
            @endif

            @if ($details['log'] ?? [])
                <section aria-labelledby="history">
                    <h2 id="history" class="mb-3 text-sm font-semibold text-fg">History</h2>
                    <ol class="space-y-3 border-l border-line pl-4">
                        @foreach (array_reverse($details['log']) as $entry)
                            <li class="text-sm"><p class="text-fg">{{ $entry['what'] }}</p>
                                <p class="text-xs text-fg-muted">{{ $entry['who'] }} · <time datetime="{{ $entry['at'] }}">{{ \Illuminate\Support\Carbon::parse($entry['at'])->diffForHumans() }}</time></p>
                                @if ($entry['note'])<p class="mt-1 max-w-prose text-fg-muted">“{{ $entry['note'] }}”</p>@endif
                            </li>
                        @endforeach
                    </ol>
                </section>
            @endif
        </div>

        <aside aria-label="About this finding" class="space-y-6 text-sm">
            <dl class="space-y-3">
                <div><dt class="text-xs text-fg-muted">Finding status</dt><dd class="mt-0.5"><x-monitoring.status :of="$finding->status" /><p class="text-xs text-fg-muted">{{ $finding->status->explanation() }}@if ($finding->snoozedUntil) ({{ $finding->snoozedUntil->format('j F Y') }})@endif</p></dd></div>
                <div><dt class="text-xs text-fg-muted">Task status</dt><dd class="mt-0.5 text-fg">
                    @if ($finding->task)
                        <a href="{{ route('projects.tasks.show', [$finding->task->project_id, $finding->task]) }}" class="underline underline-offset-2">{{ $finding->task->statusLabel() }}</a>
                        @if ($finding->task->pull_request_url)<span class="mt-0.5 block"><x-lifna::link :href="$finding->task->pull_request_url" external subtle>Pull request #{{ $finding->task->pull_request_number }}</x-lifna::link></span>@endif
                    @else {{ $finding->taskStarted ? 'There is a task, but you can\'t open it' : 'No task' }} @endif
                </dd></div>
                @if ($finding->ticket)<div><dt class="text-xs text-fg-muted">Ticket</dt><dd class="mt-0.5"><x-lifna::link :href="$finding->ticket['url']" external subtle>{{ $finding->ticket['id'] }}</x-lifna::link></dd></div>@endif
                <div><dt class="text-xs text-fg-muted">Kind of problem</dt><dd class="mt-0.5 text-fg">{{ $finding->kind->label() }}</dd></div>
                @if ($finding->siteName)<div><dt class="text-xs text-fg-muted">Website</dt><dd class="mt-0.5 text-fg">{{ $finding->siteName }}</dd></div>@endif
                @if ($finding->environment)<div><dt class="text-xs text-fg-muted">Environment</dt><dd class="mt-0.5 text-fg">{{ $finding->environment }}</dd></div>@endif
                <div><dt class="text-xs text-fg-muted">{{ $finding->repositories->count() === 1 ? 'Repository' : 'Repositories' }}</dt>
                    @foreach ($finding->repositories as $repository)<dd class="mt-0.5 break-all"><a class="text-fg underline underline-offset-2" href="{{ route('projects.repositories.index', ['project' => $repository->project_id, 'repository' => $repository->id]) }}#repository-{{ $repository->id }}">{{ $repository->full_name }}</a></dd>@endforeach
                </div>
                @if ($details['components'] ?? [])<div><dt class="text-xs text-fg-muted">Where in the site or code</dt>@foreach ($details['components'] as $component)<dd class="mt-0.5 font-mono text-xs text-fg [overflow-wrap:anywhere]">{{ $component }}</dd>@endforeach</div>@endif
                <div><dt class="text-xs text-fg-muted">First seen</dt><dd class="mt-0.5 text-fg">{{ $finding->firstSeen->diffForHumans() }}</dd></div>
                <div><dt class="text-xs text-fg-muted">Last seen</dt><dd class="mt-0.5 text-fg">{{ $finding->lastSeen->diffForHumans() }}@if ($finding->occurrences > 1), {{ number_format($finding->occurrences) }} times in all @endif</dd></div>
                @if (($details['verify'] ?? null) && $finding->status->isActive())<div><dt class="text-xs text-fg-muted">Fixed when</dt><dd class="mt-0.5 text-fg">{{ $details['verify'] }}</dd></div>@endif
                @isset($details['run'])<div><dt class="text-xs text-fg-muted">Found by</dt><dd class="mt-0.5"><a href="{{ route('testing.runs.show', $details['run']) }}" class="text-fg underline underline-offset-2">The test run</a></dd></div>@endisset
                @isset($details['package']['url'])<div><dt class="text-xs text-fg-muted">Advisory</dt><dd class="mt-0.5"><x-lifna::link :href="$details['package']['url']" external subtle>{{ $details['package']['reference'] }}</x-lifna::link></dd></div>@endisset
            </dl>

            @if ($can('snooze') || $can('dismiss'))
                <section id="decide" class="scroll-mt-20 space-y-4 border-t border-line pt-5" aria-labelledby="decide-title">
                    <h2 id="decide-title" class="text-sm font-semibold text-fg">Not now, or not a problem</h2>
                    @if ($can('snooze'))
                        <form method="POST" action="{{ $act('snooze') }}">@csrf
                            <x-lifna::label for="snooze-days">Snooze for</x-lifna::label>
                            <div class="flex gap-2"><x-lifna::select id="snooze-days" name="days"><option value="1">1 day</option><option value="7" selected>7 days</option><option value="30">30 days</option></x-lifna::select><x-lifna::button variant="secondary" class="h-10 sm:h-8">Snooze</x-lifna::button></div>
                        </form>
                    @endif
                    @if ($can('dismiss'))
                        <form method="POST" action="{{ $act('dismiss') }}">@csrf
                            <x-lifna::label for="dismiss-reason" optional>Why it needs no action</x-lifna::label>
                            <x-lifna::textarea id="dismiss-reason" name="reason" rows="2" maxlength="500" />
                            <x-lifna::button variant="secondary" class="mt-2">Dismiss</x-lifna::button>
                        </form>
                    @endif
                </section>
            @endif
        </aside>
    </div>

    @if ($can('ticket') && $ticketProjects)
        <x-lifna::dialog id="create-ticket" title="Create a ticket" description="The ticket gets this finding's title, summary and a link back. It doesn't start any work.">
            <form method="POST" action="{{ $act('ticket') }}" class="p-5">@csrf
                <x-lifna::label for="ticket-project">Jira project</x-lifna::label>
                <x-lifna::select id="ticket-project" name="project">@foreach ($ticketProjects as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</x-lifna::select>
                <div class="mt-5 flex justify-end"><x-lifna::button>Create ticket</x-lifna::button></div>
            </form>
        </x-lifna::dialog>
    @endif
</x-monitoring.page>
