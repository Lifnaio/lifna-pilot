@php
    $github = $repositories->reject->isGitLab();
    $scanned = $github->whereNotNull('security_scanned_at');
    $failed = $github->whereNotNull('security_scan_error');
    $complete = $github->isNotEmpty() && $scanned->count() === $github->count() && $failed->isEmpty();
    $narrowed = $severity !== null || $repository !== null || $show !== \App\Services\Security\Radar::OPEN;
@endphp
<x-layouts.app title="Radar">
    <x-lifna::page-header title="Radar" :subtitle="'Security alerts GitHub reports for '.$organisation->name.'\'s repositories.'">
        @if ($canCreateTask && $github->isNotEmpty())
            <x-slot:actions>
                <form method="POST" action="{{ route('radar.scan') }}">
                    @csrf
                    <x-lifna::button size="sm" variant="secondary" icon="lucide:shield-check">Scan every repository</x-lifna::button>
                </form>
            </x-slot:actions>
        @endif
    </x-lifna::page-header>

    @if ($repositories->isEmpty())
        <x-lifna::card padding="p-0">
            <x-lifna::empty-state icon="lucide:radar" title="No repositories yet" :level="2" description="Radar shows the security alerts of the repositories you can see in Pilot.">
                <x-slot:action><x-lifna::button variant="secondary" :href="route('repositories.index')">Go to Repositories</x-lifna::button></x-slot:action>
            </x-lifna::empty-state>
        </x-lifna::card>
    @else
        @if ($scanned->isNotEmpty())
            <x-lifna::stats class="mb-6" data-radar-counts :items="collect($counts)->reject(fn ($count, $level) => $level === 'unknown' && $count === 0)->map(fn ($count, $level) => ['label' => ucfirst($level), 'value' => (string) $count, 'hint' => 'open'])->values()->all()" />
        @endif

        @if ($failed->isNotEmpty())
            <x-lifna::alert tone="warning" class="mb-6" :title="trans_choice('{1} The last scan of :count repository didn\'t finish|[2,*] The last scans of :count repositories didn\'t finish', $failed->count())" data-radar-failed>
                What you see for {{ $failed->count() === 1 ? 'it' : 'them' }} may be out of date. <a href="#scans" class="font-medium underline">See why</a>.
            </x-lifna::alert>
        @endif

        <section aria-labelledby="vulnerabilities">
            <h2 id="vulnerabilities" class="mb-2 text-sm font-semibold text-fg">Vulnerable packages</h2>
            @if ($scanned->isNotEmpty())
                <form method="GET" action="{{ route('radar') }}" role="search" aria-label="Filter vulnerabilities" class="mb-3 grid gap-2 sm:grid-cols-3" data-radar-filters>
                    <div>
                        <label for="radar-show" class="mb-1 block text-xs text-fg-muted">Show</label>
                        <x-lifna::select id="radar-show" name="show" data-submit-on-change>
                            @foreach (\App\Services\Security\Radar::SHOWS as $value => $label)<option value="{{ $value }}" @selected($show === $value)>{{ $label }}</option>@endforeach
                        </x-lifna::select>
                    </div>
                    <div>
                        <label for="radar-severity" class="mb-1 block text-xs text-fg-muted">Severity</label>
                        <x-lifna::select id="radar-severity" name="severity" data-submit-on-change>
                            <option value="">Every severity</option>
                            @foreach (array_keys($counts) as $level)<option value="{{ $level }}" @selected($severity === $level)>{{ ucfirst($level) }}</option>@endforeach
                        </x-lifna::select>
                    </div>
                    <div>
                        <label for="radar-repository" class="mb-1 block text-xs text-fg-muted">Repository</label>
                        <x-lifna::select id="radar-repository" name="repository" data-submit-on-change>
                            <option value="">Every repository</option>
                            @foreach ($github as $each)<option value="{{ $each->id }}" @selected($repository?->is($each))>{{ $each->full_name }}</option>@endforeach
                        </x-lifna::select>
                    </div>
                    <noscript><x-lifna::button size="sm" variant="secondary">Apply</x-lifna::button></noscript>
                </form>
                @if ($narrowed)
                    <p class="mb-3 text-sm text-fg-muted">{{ trans_choice('{0} Nothing matches|{1} :count match|[2,*] :count matches', $vulnerabilities->total()) }} · <a href="{{ route('radar') }}" class="font-medium text-fg underline underline-offset-2">Clear filters</a></p>
                @endif
            @endif

            @if ($vulnerabilities->isNotEmpty())
                <ul class="divide-y divide-line rounded-card border border-line bg-surface shadow-surface">
                    @foreach ($vulnerabilities as $vulnerability)
                        <li><x-security.vulnerability :vulnerability="$vulnerability" :repository="$vulnerability->repository" :can-create-task="$canCreateTask" show-repository /></li>
                    @endforeach
                </ul>
                @include('admin.partials.pager', ['paginator' => $vulnerabilities])
            @else
                <x-lifna::card padding="p-0">
                    @if ($scanned->isEmpty())
                        <x-lifna::empty-state icon="lucide:radar" title="Nothing scanned yet" data-radar-unscanned
                            :description="$github->isEmpty() ? 'Radar reads GitHub\'s Dependabot alerts, so it can\'t check GitLab repositories yet.' : ($canCreateTask ? 'Scan your repositories to see the vulnerable packages GitHub knows about.' : 'An owner, admin or developer can scan the repositories.')" />
                    @elseif ($narrowed)
                        <x-lifna::empty-state icon="lucide:search" title="Nothing matches these filters" />
                    @elseif ($complete)
                        <x-lifna::empty-state icon="lucide:shield-check" title="No open vulnerabilities" description="GitHub reported none at the last scan of every GitHub repository." data-radar-clear />
                    @else
                        <x-lifna::empty-state icon="lucide:shield-check" title="None found so far" description="Some repositories haven't been scanned, or their last scan didn't finish. They're listed below." data-radar-partial />
                    @endif
                </x-lifna::card>
            @endif
        </section>

        <section class="mt-8" aria-labelledby="scans">
            <h2 id="scans" class="scroll-mt-20 text-sm font-semibold text-fg">Scans</h2>
            <p class="mb-2 mt-0.5 max-w-2xl text-sm text-fg-muted">A repository is scanned when someone asks, and every day if its <a href="{{ route('settings.workflows') }}" class="font-medium text-fg underline underline-offset-2">workflow</a> says so. A daily scan also starts tasks for the worst alerts.</p>
            <ul class="divide-y divide-line rounded-card border border-line bg-surface shadow-surface">
                @foreach ($repositories as $each)
                    <li class="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3 sm:px-5" data-radar-repository="{{ $each->id }}">
                        <div class="min-w-0 flex-[1_1_16rem]">
                            <p class="break-all font-mono text-sm text-fg">{{ $each->full_name }}</p>
                            <p class="mt-0.5 text-xs text-fg-muted">
                                @if ($each->isGitLab())
                                    GitLab repositories can't be scanned yet
                                @else
                                    {{ $each->security_scanned_at ? $each->open_vulnerabilities_count.' open · scanned '.$each->security_scanned_at->diffForHumans() : 'Not scanned yet' }}
                                    · {{ in_array($each->id, $daily, true) ? 'every day' : 'only when someone asks' }}
                                @endif
                            </p>
                            @if ($each->security_scan_error)
                                <p class="mt-1 text-xs text-warning-fg" data-security-scan-error>{{ $each->security_scan_error }}</p>
                            @endif
                        </div>
                        @if ($canCreateTask && $each->canBeScanned())
                            <form method="POST" action="{{ route('projects.repositories.security.scan', [$each->project_id, $each]) }}">
                                @csrf
                                <x-lifna::button size="sm" variant="ghost" icon="lucide:shield-check" :aria-label="'Scan now: '.$each->full_name">Scan now</x-lifna::button>
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</x-layouts.app>
