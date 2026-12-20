<x-layouts.app :title="'Repositories · '.$project->name">
    <x-lifna::page-header :title="$project->name" :subtitle="$project->description" icon="lucide:folder-git-2"
        :breadcrumbs="[['label' => 'Repositories', 'url' => route('repositories.index')], ['label' => $project->name, 'url' => route('projects.show', $project)], ['label' => 'Repositories']]" />

    @include('projects.partials.tabs', ['current' => 'repositories'])

    <x-lifna::card :level="2" title="Repositories" padding="p-0">
        @if ($canUpdate && $repositories->isNotEmpty())
            <x-slot:actions>
                <x-lifna::button variant="secondary" size="sm" icon="lucide:plus" :href="route('projects.repositories.create', $project)">Add</x-lifna::button>
            </x-slot:actions>
        @endif

        @forelse ($repositories as $repository)
            <div class="flex items-center gap-3 border-t border-line px-6 py-3 first:border-t-0">
                <iconify-icon icon="{{ $repository->isGitLab() ? 'lucide:gitlab' : 'lucide:github' }}" class="text-fg-muted" title="{{ $repository->providerName() }}"></iconify-icon>
                <div class="min-w-0 flex-1">
                    <p class="truncate text-sm font-medium text-fg">{{ $repository->full_name }}</p>
                    <p class="text-xs text-fg-muted">@if ($repository->isGitLab()){{ $repository->gitlab_host }} · @endif{{ $repository->pullRequestBase() }} · {{ $repository->private ? 'Private' : 'Public' }}@if ($repository->branch_pattern) · branches <code>{{ $repository->branch_pattern }}</code>@endif</p>
                    @if ($repository->isGitLab() && ! $repository->gitlab_connection_id)
                        <p class="text-xs text-warning-fg">Pilot can't read this repository: the GitLab token that linked it was removed. Remove it and add it again with your own token.</p>
                    @endif
                </div>
                <a href="{{ route('projects.repositories.notes', [$project, $repository]) }}" class="rounded-control p-1.5 text-fg-subtle hover:bg-subtle hover:text-fg" title="Repository notes" aria-label="Notes for {{ $repository->full_name }}">
                    <iconify-icon icon="lucide:notebook-pen"></iconify-icon>
                </a>
                @if ($canUpdate)
                    <a href="{{ route('projects.repositories.settings', [$project, $repository]) }}" class="rounded-control p-1.5 text-fg-subtle hover:bg-subtle hover:text-fg" title="Repository settings" aria-label="Settings for {{ $repository->full_name }}">
                        <iconify-icon icon="lucide:settings-2"></iconify-icon>
                    </a>
                    <form method="POST" action="{{ route('projects.repositories.destroy', [$project, $repository]) }}" data-confirm="Remove {{ $repository->full_name }} from this project? Nothing changes in the repository itself.">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="rounded-control p-1.5 text-fg-subtle hover:bg-subtle hover:text-danger-fg" title="Remove from group" aria-label="Remove {{ $repository->full_name }} from group">
                            <iconify-icon icon="lucide:x"></iconify-icon>
                        </button>
                    </form>
                @endif
            </div>
        @empty
            <x-lifna::empty-state
                icon="lucide:git-branch"
                title="No repositories yet"
                :description="$canUpdate
                    ? 'Add a GitHub or GitLab repository so Pilot can work on it. Pilot only sees repositories you choose.'
                    : 'An owner or admin can add repositories to this group.'">
                @if ($canUpdate)
                    <x-slot:action>
                        <x-lifna::button icon="lucide:plus" :href="route('projects.repositories.create', $project)">Add repository</x-lifna::button>
                    </x-slot:action>
                @endif
            </x-lifna::empty-state>
        @endforelse
    </x-lifna::card>

    @foreach ($repositories->where('watch_site', true) as $repository)
        <x-lifna::card :level="2" class="mt-6" :title="'Live site · '.($repository->hosting_site_name ?: $repository->full_name)" data-site-findings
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
                        <li class="flex flex-wrap items-start gap-3 py-3">
                            <iconify-icon icon="lucide:triangle-alert" class="mt-0.5 text-lg text-warning-fg"></iconify-icon>
                            <div class="min-w-0 flex-1">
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
        </x-lifna::card>
    @endforeach

    @foreach ($repositories->reject->isGitLab() as $repository)
        @php($open = $repository->vulnerabilities->sortBy(fn ($each) => array_search($each->severity, \App\Models\RepositoryVulnerability::SEVERITIES, true))->values())
        <x-lifna::card :level="2" class="mt-6" :title="'Security updates · '.$repository->full_name" padding="p-0" data-security-updates="{{ $repository->id }}"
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
        </x-lifna::card>
    @endforeach

    @foreach ($repositories as $repository)
        @php($checks = collect($repository->health_report['checks'] ?? []))
        @php($gaps = $checks->where('status', '!=', \App\Services\Repositories\RepositoryHealthScanner::STATUS_PASS))
        <x-lifna::card :level="2" class="mt-6" :title="'Repository health · '.$repository->full_name"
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
                            <li class="flex flex-wrap items-start gap-3 py-3">
                                <iconify-icon icon="{{ $check['status'] === 'risk' ? 'lucide:shield-alert' : 'lucide:circle-dashed' }}" @class(['mt-0.5 text-lg', 'text-danger-fg' => $check['status'] === 'risk', 'text-warning-fg' => $check['status'] !== 'risk'])></iconify-icon>
                                <div class="min-w-0 flex-1">
                                    <p class="text-sm font-medium text-fg">{{ $check['status'] === 'risk' ? 'A .env file is committed' : 'Missing: '.$suggestion['label'] }}</p>
                                    <p class="text-sm text-fg-muted">{{ $suggestion['why'] }}</p>
                                </div>
                                @if ($canCreateTask)
                                    <form method="POST" action="{{ route('projects.repositories.suggestions.task', [$project, $repository, $check['key']]) }}">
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
        </x-lifna::card>
    @endforeach
</x-layouts.app>
