<x-monitoring.page title="Monitoring" :subtitle="'How '.$organisation->name.'\'s websites and repositories stand.'" current="overview">
    @can('manageIntegrations', $organisation)
        <x-slot:actions><x-lifna::button :href="route('settings.monitoring')" variant="secondary" size="sm" icon="lucide:settings-2">Settings</x-lifna::button></x-slot:actions>
    @endcan

    <x-monitoring.filters :action="route('monitoring.overview')" :filters="$filters" :options="$options" :show="['repository', 'site', 'environment', 'category', 'severity', 'period']" />

    @if ($sites->isEmpty() && $attention->isEmpty() && $working->isEmpty())
        <x-lifna::card padding="p-0">
            @if ($filters->isNarrowed())
                <x-lifna::empty-state icon="lucide:search" title="Nothing matches these filters" description="Clear them to see every website you can open." :level="2">
                    <x-slot:action><x-lifna::button variant="secondary" :href="route('monitoring.overview')">Clear filters</x-lifna::button></x-slot:action>
                </x-lifna::empty-state>
            @else
                <x-lifna::empty-state icon="lucide:activity" title="No websites to monitor yet" :level="2"
                    description="Link a repository to its hosting, or scan it for vulnerable packages, and it appears here. You only see websites whose repositories you can read.">
                    <x-slot:action><x-lifna::button variant="secondary" :href="route('repositories.index')">Go to repositories</x-lifna::button></x-slot:action>
                </x-lifna::empty-state>
            @endif
        </x-lifna::card>
    @else
        <x-lifna::stats class="mb-8" :items="[
            ['label' => 'Critical and high', 'value' => (string) $urgent->count(), 'hint' => 'unresolved findings'],
            ['label' => 'Need attention', 'value' => (string) $attention->count(), 'hint' => 'nobody has started'],
            ['label' => 'Being worked on', 'value' => (string) $working->count(), 'hint' => $working->whereNotNull('task')->count().' with a task'],
            ['label' => 'Checks reporting', 'value' => $coverage['reporting'].' of '.$coverage['possible'], 'hint' => 'on '.trans_choice('{0} no websites|{1} :count website|[2,*] :count websites', $sites->count())],
        ]" />

        <section class="mb-8" aria-labelledby="attention">
            <x-monitoring.heading id="attention" title="Needs attention" :count="$attention->count()">
                <a href="{{ route('monitoring.findings', $filters->query()) }}" class="font-medium text-fg underline underline-offset-2">See every finding</a>
            </x-monitoring.heading>
            @if ($attention->isEmpty())
                <p class="rounded-card border border-line bg-surface px-4 py-4 text-sm text-fg-muted">Nothing is waiting for someone to pick it up. This covers only the checks that are reporting.</p>
            @else
                <x-monitoring.finding-list :findings="$attention->take(6)" caption="Findings that need attention" compact />
            @endif
        </section>

        <section class="mb-8" aria-labelledby="websites">
            <x-monitoring.heading id="websites" title="Websites" :count="$sites->count()" note="Each word is the worst result among the checks that are set up. The count shows how many are reporting, so a gap never looks like good news." />
            @if ($sites->isEmpty())
                <p class="rounded-card border border-line bg-surface px-4 py-4 text-sm text-fg-muted">No website matches these filters.</p>
            @else
                <x-lifna::table caption="Websites and how each kind of check stands">
                    <thead class="border-b border-line text-left text-xs text-fg-muted">
                        <tr>
                            <th scope="col" class="px-4 py-2 font-medium">Website</th>
                            @foreach ($sections as $section)<th scope="col" class="px-4 py-2 font-medium">{{ $section->label() }}</th>@endforeach
                            <th scope="col" class="px-4 py-2 font-medium">Last checked</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach ($sites as $site)
                            <tr class="align-top" data-site="{{ $site->key }}">
                                <td class="px-4 py-3" data-primary data-label="Website">
                                    <a href="{{ route('monitoring.findings', ['site' => $site->key]) }}" class="font-medium text-fg underline-offset-2 hover:underline">{{ $site->name }}</a>
                                    <span class="mt-0.5 block text-xs text-fg-muted">{{ $site->hosting }} · {{ $site->repositories->map(fn ($repository) => $repository->shortName())->join(', ') }}</span>
                                </td>
                                @foreach ($sections as $section)
                                    @php($cover = $site->coverage($section))
                                    <td class="whitespace-nowrap px-4 py-3" data-label="{{ $section->label() }}">
                                        <span><x-monitoring.status :of="$site->overall($section)" />
                                        @if ($cover['possible'])<span class="block text-xs text-fg-muted">{{ $cover['reporting'] }} of {{ $cover['possible'] }} reporting</span>@endif</span>
                                    </td>
                                @endforeach
                                <td class="whitespace-nowrap px-4 py-3 text-fg-muted" data-label="Last checked">{{ $site->checkedAt?->diffForHumans(short: true) ?? 'Not yet' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-lifna::table>
            @endif
        </section>

        <div class="grid gap-8 lg:grid-cols-2">
            <section aria-labelledby="working">
                <x-monitoring.heading id="working" title="Being worked on" :count="$working->count()" />
                <ul class="divide-y divide-line rounded-card border border-line bg-surface shadow-surface">
                    @forelse ($working->take(5) as $finding)
                        <li class="px-4 py-3 text-sm">
                            <a href="{{ $finding->url() }}" class="font-medium text-fg underline-offset-2 hover:underline">{{ $finding->title }}</a>
                            <div class="mt-1 flex flex-wrap items-center gap-x-4 gap-y-1"><x-monitoring.status :of="$finding->status" class="!text-xs" />
                                @if ($finding->task)<span class="text-xs text-fg-muted">Task: <a href="{{ route('projects.tasks.show', [$finding->task->project_id, $finding->task]) }}" class="text-fg underline underline-offset-2">{{ $finding->task->statusLabel() }}</a></span>@endif
                            </div>
                        </li>
                    @empty
                        <li class="px-4 py-4 text-sm text-fg-muted">Nothing is being worked on.</li>
                    @endforelse
                </ul>
            </section>
            <section aria-labelledby="resolved">
                <x-monitoring.heading id="resolved" title="Recently resolved" :count="$resolved->count()" />
                <ul class="divide-y divide-line rounded-card border border-line bg-surface shadow-surface">
                    @forelse ($resolved->take(5) as $finding)
                        <li class="px-4 py-3 text-sm">
                            <a href="{{ $finding->url() }}" class="font-medium text-fg underline-offset-2 hover:underline">{{ $finding->title }}</a>
                            <p class="mt-1 text-xs text-fg-muted">{{ $finding->where() }} · last seen {{ $finding->lastSeen->diffForHumans() }}</p>
                        </li>
                    @empty
                        <li class="px-4 py-4 text-sm text-fg-muted">Nothing resolved in this period.</li>
                    @endforelse
                </ul>
            </section>
        </div>

        <section class="mt-8" aria-labelledby="sources">
            <x-monitoring.heading id="sources" title="Data sources" note="Where the checks get their figures. Findings from a source that stops answering stay open." />
            @if ($sources === [])
                <p class="rounded-card border border-line bg-surface px-4 py-4 text-sm text-fg-muted">No data source is connected yet.</p>
            @else
                <ul class="divide-y divide-line rounded-card border border-line bg-surface shadow-surface" data-sources>
                    @foreach ($sources as $source)
                        <li class="grid gap-x-6 gap-y-1 px-4 py-3 text-sm sm:grid-cols-[minmax(0,1fr)_9rem_11rem]">
                            <div class="min-w-0"><p class="font-medium text-fg">{{ $source['name'] }}</p><p class="text-xs text-fg-muted">{{ $source['what'] }}@if ($source['note']). {{ $source['note'] }}@endif</p></div>
                            {{-- A source only answers or doesn't; what its data says is up to each check. --}}
                            <x-monitoring.status :of="$source['state']" :label="$source['state'] === \App\Enums\MonitorState::Healthy ? 'Connected' : null" class="sm:self-center" />
                            <p class="text-xs text-fg-muted sm:self-center">{{ $source['last'] ? 'Last worked '.$source['last'] : 'Never read' }}</p>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endif
</x-monitoring.page>
