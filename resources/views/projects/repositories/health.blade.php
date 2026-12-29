@php
    $checks = collect($repository->health_report['checks'] ?? []);
    $risks = $checks->where('status', \App\Services\Repositories\RepositoryHealthScanner::STATUS_RISK);
    $missing = $checks->where('status', \App\Services\Repositories\RepositoryHealthScanner::STATUS_MISSING);
    $passed = $checks->where('status', \App\Services\Repositories\RepositoryHealthScanner::STATUS_PASS);
@endphp
<x-repository-workspace :repository="$repository" :project="$project" tab="health" title="Health">
    <div class="max-w-4xl space-y-8" data-repository-health>
        @if ($disconnected)
            <x-lifna::alert tone="warning" title="Pilot can't read this repository">
                The GitLab token that linked it was removed. Remove the repository under Settings and add it again with your own token.
            </x-lifna::alert>
        @endif

        {{-- What could be hurting the site or its users comes first. Advice about the files is kept apart, below. --}}
        <section aria-labelledby="health-risks">
            <h2 id="health-risks" class="mb-2 text-sm font-semibold text-fg">Risks</h2>
            <div class="rounded-card border border-line bg-surface shadow-surface">
                @if ($risks->isNotEmpty())
                    <x-repository-section title="Secrets in the code" :badge="$status['practice']" data-health-risks>
                        @include('projects.repositories.partials.checks', ['items' => $risks])
                    </x-repository-section>
                @endif
                @if ($repository->isGitLab())
                    <x-repository-section title="Security updates" :badge="$status['security']" :subtitle="$status['security']['detail']" />
                @else
                    <x-repository-section title="Security updates" flush data-security-updates="{{ $repository->id }}" :badge="$status['security']"
                            :subtitle="$repository->security_scanned_at ? $status['security']['detail'] : 'Reads GitHub\'s Dependabot alerts and starts a task to update each vulnerable package.'">
                        @if ($canCreateTask)
                            <x-slot:actions>
                                <form method="POST" action="{{ route('projects.repositories.security.scan', [$project, $repository]) }}">
                                    @csrf
                                    <x-lifna::button size="sm" variant="secondary" icon="lucide:shield-check">Scan now</x-lifna::button>
                                </form>
                            </x-slot:actions>
                        @endif
                        @if ($repository->security_scan_error)
                            <div class="border-t border-line px-4 py-3 sm:px-5">
                                <x-lifna::alert tone="warning" title="The last scan didn't finish" data-security-scan-error>{{ $repository->security_scan_error }}</x-lifna::alert>
                            </div>
                        @endif
                        @foreach ($open as $vulnerability)
                            <x-security.vulnerability class="border-t border-line" :vulnerability="$vulnerability" :repository="$repository" :can-create-task="$canCreateTask" />
                        @endforeach
                    </x-repository-section>
                @endif
                @if ($repository->watch_site)
                    <x-repository-section title="Live site" data-site-findings :badge="$status['site']"
                            :subtitle="($repository->hosting_site_name ?: $repository->full_name).' · '.($repository->watch_checked_at ? 'checked '.$repository->watch_checked_at->diffForHumans().', every 15 minutes' : 'waiting for the first check')">
                        @if ($canCreateTask)
                            <x-slot:actions>
                                <form method="POST" action="{{ route('projects.repositories.watch.check', [$project, $repository]) }}">
                                    @csrf
                                    <x-lifna::button variant="secondary" size="sm" icon="lucide:activity">Check now</x-lifna::button>
                                </form>
                            </x-slot:actions>
                        @endif

                        @if ($repository->watch_error)
                            <p class="mb-3 text-sm text-danger-fg">{{ $repository->watch_error }}</p>
                        @endif

                        {{-- A check that failed, or hasn't run, hasn't found the site healthy. --}}
                        @if ($repository->siteFindings->isEmpty() && ! $repository->watch_error && $repository->watch_checked_at)
                            <p class="text-sm text-success-fg">No problems on the live site right now.</p>
                        @elseif ($repository->siteFindings->isNotEmpty())
                            <ul class="-my-2 divide-y divide-line">
                                @foreach ($repository->siteFindings as $finding)
                                    <li class="flex flex-wrap items-start gap-x-3 gap-y-1 py-3">
                                        <iconify-icon icon="lucide:triangle-alert" class="mt-0.5 text-lg text-warning-fg"></iconify-icon>
                                        <div class="min-w-0 flex-1 basis-[calc(100%-3rem)] sm:basis-0">
                                            <p class="text-sm font-medium text-fg">{{ $finding->title }}</p>
                                            <p class="text-sm text-fg-muted">{{ $finding->summary }}</p>
                                            <p class="mt-1 text-xs text-fg-subtle">Since {{ $finding->opened_at->diffForHumans() }} on {{ $finding->environment }}</p>
                                        </div>
                                        @if ($canCreateTask)
                                            <div class="flex items-center gap-1">
                                                @if ($finding->task_id)
                                                    <x-lifna::button size="sm" variant="ghost" icon="lucide:arrow-right" :href="route('projects.tasks.show', [$project, $finding->task_id])">Open task</x-lifna::button>
                                                @else
                                                    <form method="POST" action="{{ route('projects.findings.task', [$project, $finding]) }}">
                                                        @csrf
                                                        <x-lifna::button size="sm" variant="ghost" icon="lucide:sparkles">Start a task</x-lifna::button>
                                                    </form>
                                                @endif
                                                <form method="POST" action="{{ route('projects.findings.dismiss', [$project, $finding]) }}">
                                                    @csrf
                                                    <x-lifna::button size="sm" variant="ghost" icon="lucide:x">Dismiss</x-lifna::button>
                                                </form>
                                            </div>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </x-repository-section>
                @else
                    <x-repository-section title="Live site" :badge="$status['site']" :subtitle="$status['site']['detail']">
                        @if ($canUpdate)
                            <x-slot:actions><x-lifna::button size="sm" variant="secondary" :href="route('projects.settings', $project).'#site-watch'">Set up</x-lifna::button></x-slot:actions>
                        @endif
                    </x-repository-section>
                @endif
            </div>
        </section>

        <section aria-labelledby="health-suggestions">
            <h2 id="health-suggestions" class="text-sm font-semibold text-fg">Suggestions</h2>
            <p class="mb-2 mt-0.5 text-sm text-fg-muted">Good practice Pilot looks for in the file list. Nothing here is broken.</p>
            <div class="rounded-card border border-line bg-surface shadow-surface">
                <x-repository-section title="Good practice"
                    :subtitle="$repository->scanned_at
                        ? $passed->count().' of '.$checks->count().' in place · checked '.$repository->scanned_at->diffForHumans()
                        : 'Not scanned yet. Pilot checks the file list, at no Claude cost.'">
                    @if ($canCreateTask)
                        <x-slot:actions>
                            <form method="POST" action="{{ route('projects.repositories.scan', [$project, $repository]) }}">
                                @csrf
                                <x-lifna::button variant="secondary" size="sm" icon="lucide:scan-search">{{ $repository->scanned_at ? 'Rescan' : 'Scan now' }}</x-lifna::button>
                            </form>
                        </x-slot:actions>
                    @endif
                    @if ($repository->scanned_at)
                        @if ($missing->isEmpty())
                            <p class="text-sm text-success-fg">Everything Pilot checks for is in place.</p>
                        @else
                            @include('projects.repositories.partials.checks', ['items' => $missing])
                        @endif
                        @if ($passed->isNotEmpty() && $missing->isNotEmpty())
                            <p class="mt-3 text-xs text-fg-muted">In place: {{ $passed->pluck('label')->implode(', ') }}.</p>
                        @endif
                    @endif
                </x-repository-section>
            </div>
        </section>
    </div>
</x-repository-workspace>
