{{-- One folded row per repository, so a team with many can find the one it came for: its live site, its open
     vulnerabilities and its good-practice checks. The Repositories page links straight to a row. --}}
<x-layouts.app title="Site and health">
    <x-lifna::page-header title="Site and health" subtitle="The live site, security updates and good-practice checks of each repository."
        :breadcrumbs="[['label' => 'Repositories', 'url' => route('repositories.index')], ['label' => 'Site and health']]">
        @if ($canUpdate && $repositories->isNotEmpty())
            <x-slot:actions>
                <x-lifna::button size="sm" icon="lucide:plus" :href="route('projects.repositories.create', $project)">Add repository</x-lifna::button>
            </x-slot:actions>
        @endif
    </x-lifna::page-header>

    <div class="space-y-3">
    @forelse ($repositories as $repository)
        @php($open = $repository->vulnerabilities->sortBy(fn ($each) => array_search($each->severity, \App\Models\RepositoryVulnerability::SEVERITIES, true))->values())
        @php($checks = collect($repository->health_report['checks'] ?? []))
        @php($gaps = $checks->where('status', '!=', \App\Services\Repositories\RepositoryHealthScanner::STATUS_PASS))
        @php($disconnected = $repository->isGitLab() && ! $repository->gitlab_connection_id)
        @php($summary = array_filter([
            $repository->watch_site ? ($repository->siteFindings->isEmpty() ? 'Live site OK' : trans_choice('{1} :count site problem|[2,*] :count site problems', $repository->siteFindings->count())) : null,
            $repository->isGitLab() ? null : match (true) {
                $repository->security_scanned_at === null => 'Security not scanned',
                $open->isEmpty() => 'No open vulnerabilities',
                default => $open->count().' open '.Str::plural('vulnerability', $open->count()),
            },
            $repository->scanned_at ? $checks->where('status', 'pass')->count().' of '.$checks->count().' checks pass' : 'Health not scanned',
        ]))
        <x-lifna::disclosure :id="'repository-'.$repository->id" :title="$repository->full_name" :level="2" :summary="implode(' · ', $summary)" data-repository-health
            :open="$repositories->count() === 1 || request()->integer('repository') === $repository->id || $disconnected || $repository->watch_error">
            <x-slot:aside>
                @if ($open->whereIn('severity', ['critical', 'high'])->isNotEmpty())
                    <x-lifna::badge :tone="$open->first()->severityTone()">{{ ucfirst($open->first()->severity) }}</x-lifna::badge>
                @endif
            </x-slot:aside>
            @if ($disconnected)
                <p class="border-b border-line px-4 py-3 text-sm text-warning-fg sm:px-5">Pilot can't read this repository: the GitLab token that linked it was removed. Remove it and add it again with your own token.</p>
            @endif
            @if ($watching)
                @include('projects.repositories.monitoring')
            @endif
            @if ($repository->watch_site)
            <x-repository-section :title="'Live site · '.($repository->hosting_site_name ?: $repository->full_name)" data-site-findings
                :subtitle="$repository->watch_checked_at ? 'Checked '.$repository->watch_checked_at->diffForHumans().' · every 15 minutes' : 'Waiting for the first check.'">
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

                @if ($repository->siteFindings->isEmpty())
                    <p class="text-sm text-success-fg">No problems on the live site right now.</p>
                @else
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
            @endif
            @unless ($repository->isGitLab())
            <x-repository-section title="Security updates" flush data-security-updates="{{ $repository->id }}"
                :subtitle="$repository->security_scanned_at
                    ? ($open->isEmpty() ? 'No open vulnerabilities' : $open->count().' open '.Str::plural('vulnerability', $open->count())).' · scanned '.$repository->security_scanned_at->diffForHumans()
                    : 'Reads GitHub\'s Dependabot alerts and starts a task to update each vulnerable package.'">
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
                    <div class="flex flex-col gap-2 border-t border-line px-4 py-3 sm:flex-row sm:items-center sm:gap-4 sm:px-5" data-vulnerability="{{ $vulnerability->id }}">
                        <div class="min-w-0 flex-1">
                            <p class="flex flex-wrap items-center gap-2 text-sm">
                                <x-lifna::badge :tone="$vulnerability->severityTone()">{{ ucfirst($vulnerability->severity) }}</x-lifna::badge>
                                <span class="break-all font-mono font-medium text-fg">{{ $vulnerability->package }}</span>
                                <a href="{{ $vulnerability->url }}" target="_blank" rel="noopener noreferrer" class="font-mono text-xs text-accent-fg hover:underline">{{ $vulnerability->reference() }}</a>
                            </p>
                            <p class="mt-1 break-words text-xs text-fg-muted">
                                {{ $vulnerability->summary }}
                                {{ $vulnerability->patched_version ? 'Fixed in '.$vulnerability->patched_version.'.' : 'No patched version yet.' }}
                            </p>
                            @if ($vulnerability->ticket_key)
                                <p class="mt-1 text-xs text-fg-muted" data-vulnerability-ticket>
                                    Ticket
                                    @if ($vulnerability->ticket_url)
                                        <a href="{{ $vulnerability->ticket_url }}" target="_blank" rel="noopener noreferrer" class="font-mono text-accent-fg hover:underline">{{ $vulnerability->ticket_key }}</a>
                                    @else
                                        <span class="font-mono">{{ $vulnerability->ticket_key }}</span>
                                    @endif
                                </p>
                            @elseif ($vulnerability->ticket_state === \App\Models\RepositoryVulnerability::TICKET_SUGGESTED && $canCreateTask)
                                <form method="POST" action="{{ route('projects.repositories.security.ticket', [$project, $repository, $vulnerability]) }}" class="mt-2 flex flex-wrap items-center gap-2" data-ticket-suggestion>
                                    @csrf
                                    <span class="text-xs text-fg-muted">Create a ticket for this vulnerability?</span>
                                    <x-lifna::button size="sm" variant="secondary" name="decision" value="create">Create ticket</x-lifna::button>
                                    <x-lifna::button size="sm" variant="ghost" name="decision" value="decline">Not needed</x-lifna::button>
                                </form>
                            @endif
                        </div>
                        <div class="flex-shrink-0">
                            @if ($vulnerability->task)
                                <x-lifna::button size="sm" variant="secondary" :href="route('projects.tasks.show', [$vulnerability->task->project_id, $vulnerability->task])">{{ $vulnerability->task->statusLabel() }}</x-lifna::button>
                            @elseif ($canCreateTask)
                                <form method="POST" action="{{ route('projects.repositories.security.task', [$project, $repository, $vulnerability]) }}">
                                    @csrf
                                    <x-lifna::button size="sm" icon="lucide:wrench">Start the update</x-lifna::button>
                                </form>
                            @endif
                        </div>
                    </div>
                @endforeach
            </x-repository-section>
            @endunless
            <x-repository-section title="Repository health"
                :subtitle="$repository->scanned_at
                    ? $checks->where('status', 'pass')->count().' of '.$checks->count().' checks pass · scanned '.$repository->scanned_at->diffForHumans()
                    : 'Not scanned yet. Pilot checks the file list for good practice, at no Claude cost.'">
                @if ($canCreateTask)
                    <x-slot:actions>
                        <form method="POST" action="{{ route('projects.repositories.scan', [$project, $repository]) }}">
                            @csrf
                            <x-lifna::button variant="secondary" size="sm" icon="lucide:scan-search">{{ $repository->scanned_at ? 'Rescan' : 'Scan now' }}</x-lifna::button>
                        </form>
                    </x-slot:actions>
                @endif

                @if ($repository->scanned_at)
                    @if ($gaps->isEmpty())
                        <p class="text-sm text-success-fg">Everything Pilot checks for is in place.</p>
                    @else
                        <ul class="-my-2 divide-y divide-line">
                            @foreach ($gaps as $check)
                                @php($suggestion = \App\Services\Repositories\RepositoryHealthScanner::suggestion($check['key']))
                                @continue(! $suggestion)
                                <li class="flex flex-wrap items-start gap-x-3 gap-y-1 py-3">
                                    <iconify-icon icon="{{ $check['status'] === 'risk' ? 'lucide:shield-alert' : 'lucide:circle-dashed' }}" @class(['mt-0.5 text-lg', 'text-danger-fg' => $check['status'] === 'risk', 'text-warning-fg' => $check['status'] !== 'risk'])></iconify-icon>
                                    <div class="min-w-0 flex-1 basis-[calc(100%-3rem)] sm:basis-0">
                                        <p class="text-sm font-medium text-fg">{{ $check['status'] === 'risk' ? 'A .env file is committed' : 'Missing: '.$suggestion['label'] }}</p>
                                        <p class="text-sm text-fg-muted">{{ $suggestion['why'] }}</p>
                                    </div>
                                    @if ($canCreateTask)
                                        <form method="POST" action="{{ route('projects.repositories.suggestions.task', [$project, $repository, $check['key']]) }}" class="max-sm:pl-5">
                                            @csrf
                                            <x-lifna::button size="sm" variant="ghost" icon="lucide:sparkles">Create task</x-lifna::button>
                                        </form>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                        @if ($checks->where('status', 'pass')->isNotEmpty())
                            <p class="mt-4 text-xs text-fg-muted">In place: {{ $checks->where('status', 'pass')->pluck('label')->implode(', ') }}.</p>
                        @endif
                    @endif
                @endif
            </x-repository-section>
            <div class="flex flex-wrap items-center gap-x-4 gap-y-2 border-t border-line bg-subtle px-4 py-2.5 text-xs text-fg-muted sm:px-5">
                <x-lifna::brand-logo :brand="$repository->isGitLab() ? 'gitlab' : 'github'" size="sm" :label="$repository->providerName()" />
                <span class="min-w-0 flex-1 [overflow-wrap:anywhere]">@if ($repository->isGitLab()){{ $repository->gitlab_host }} · @else GitHub · @endif<span class="font-mono">{{ $repository->pullRequestBase() }}</span> · {{ $repository->private ? 'Private' : 'Public' }}@if ($repository->branch_pattern) · branches <span class="font-mono">{{ $repository->branch_pattern }}</span>@endif</span>
                <x-lifna::button variant="ghost" size="sm" icon="lucide:notebook-pen" :href="route('projects.repositories.notes', [$project, $repository])">Notes</x-lifna::button>
                @if ($canUpdate)
                    <x-lifna::button variant="ghost" size="sm" icon="lucide:settings-2" :href="route('projects.repositories.settings', [$project, $repository])">Settings</x-lifna::button>
                    <form method="POST" action="{{ route('projects.repositories.destroy', [$project, $repository]) }}" data-confirm="Remove {{ $repository->full_name }} from Pilot? Nothing changes in the repository itself.">
                        @csrf
                        @method('DELETE')
                        <x-lifna::button variant="ghost" size="sm" icon="lucide:trash-2">Remove<span class="sr-only"> {{ $repository->full_name }}</span></x-lifna::button>
                    </form>
                @endif
            </div>
        </x-lifna::disclosure>
    @empty
        <x-lifna::card padding="p-0">
            <x-lifna::empty-state
                icon="lucide:git-branch"
                title="No repositories yet"
                :description="$canUpdate
                    ? 'Add a GitHub or GitLab repository so Pilot can work on it. Pilot only sees repositories you choose.'
                    : 'An owner or admin can add repositories.'">
                @if ($canUpdate)
                    <x-slot:action>
                        <x-lifna::button icon="lucide:plus" :href="route('projects.repositories.create', $project)">Add repository</x-lifna::button>
                    </x-slot:action>
                @endif
            </x-lifna::empty-state>
        </x-lifna::card>
    @endforelse
    </div>
</x-layouts.app>
