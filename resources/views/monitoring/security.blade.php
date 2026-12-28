@php
    $packages = $findings->filter(fn ($finding) => isset($finding->details['package']));
    $others = $findings->reject(fn ($finding) => isset($finding->details['package']));
    $vulnerabilities = $all->filter(fn ($finding) => isset($finding->details['package']));
    $status = fn (\App\Enums\FindingStatus ...$is) => $vulnerabilities->filter(fn ($finding) => in_array($finding->status, $is, true))->count();
    $S = \App\Enums\FindingStatus::class;
    $severities = collect(\App\Enums\FindingSeverity::cases())->mapWithKeys(fn ($severity) => [$severity->label() => $findings->where('severity', $severity)->count()]);
@endphp
<x-monitoring.page title="Monitoring" pageTitle="Security monitoring" :subtitle="$category->description()" current="security">
    <x-lifna::stats class="mb-8" :items="$severities->reject(fn ($count, $label) => $label === 'Unknown' && $count === 0)->map(fn ($count, $label) => ['label' => $label, 'value' => (string) $count, 'hint' => 'open'])->values()->all()" />

    <section class="mb-8" aria-labelledby="packages">
        <x-monitoring.heading id="packages" title="Vulnerable packages" :count="$packages->count()" :note="$capabilities['dependencies']['note']" />
        @if ($vulnerabilities->isNotEmpty())
            <p class="mb-2 text-sm text-fg-muted" data-remediation>{{ $status($S::Open, $S::Acknowledged, $S::Investigating) }} not started · {{ $status($S::TaskCreated) }} being fixed · {{ $status($S::AwaitingVerification) }} merged, waiting for the next scan · {{ $status($S::Resolved) }} fixed</p>
        @endif
        @if ($packages->isEmpty())
            <p class="rounded-card border border-line bg-surface px-4 py-4 text-sm text-fg-muted">No known vulnerability is reported for the repositories that have been scanned.</p>
        @else
            <x-lifna::table caption="Vulnerable packages">
                <thead class="border-b border-line text-left text-xs text-fg-muted"><tr>
                    @foreach (['Package', 'Severity', 'Affected', 'Fixed in', 'Advisory', 'Repository', 'Task or ticket'] as $column)<th scope="col" class="px-4 py-2 font-medium">{{ $column }}</th>@endforeach
                </tr></thead>
                <tbody class="divide-y divide-line">
                    @foreach ($packages as $finding)
                        @php($package = $finding->details['package'])
                        <tr class="align-top" data-package="{{ $package['name'] }}">
                            <td class="px-4 py-3 sm:min-w-[15rem]" data-primary data-label="Package"><a href="{{ $finding->url() }}" class="font-mono text-xs font-medium text-fg underline-offset-2 hover:underline">{{ $package['name'] }}</a>
                                <span class="mt-0.5 block text-xs text-fg-muted">{{ $finding->title }}</span></td>
                            <td class="px-4 py-3" data-label="Severity"><x-monitoring.severity :of="$finding->severity" /></td>
                            <td class="px-4 py-3 font-mono text-xs text-fg-muted" data-label="Affected">{{ $package['affected'] ?: 'Not given' }}</td>
                            <td class="px-4 py-3 font-mono text-xs text-fg" data-label="Fixed in">{{ $package['patched'] ?: 'No fix yet' }}</td>
                            <td class="px-4 py-3 text-xs" data-label="Advisory"><span>@if ($package['url'])<x-lifna::link :href="$package['url']" external subtle>{{ $package['reference'] }}</x-lifna::link>@else{{ $package['reference'] }}@endif
                                <span class="block text-fg-muted">{{ ucfirst($package['ecosystem']) }}</span></span></td>
                            <td class="px-4 py-3 text-xs text-fg-muted" data-label="Repository">{{ $finding->repositories->first()->shortName() }}</td>
                            <td class="px-4 py-3" data-label="Task or ticket"><x-monitoring.linked :finding="$finding" /></td>
                        </tr>
                    @endforeach
                </tbody>
            </x-lifna::table>
        @endif
    </section>

    <section class="mb-8" aria-labelledby="other">
        <x-monitoring.heading id="other" title="Credentials, settings and activity" :count="$others->count()" />
        @if ($others->isEmpty())
            <p class="rounded-card border border-line bg-surface px-4 py-4 text-sm text-fg-muted">No open findings from the checks that are reporting.</p>
        @else
            <x-monitoring.finding-list :findings="$others" caption="Other security findings" />
        @endif
    </section>

    @if ($sites->isNotEmpty())
        <section class="mb-8" aria-labelledby="checks">
            <x-monitoring.heading id="checks" title="Checks" note="Choose a result to see what the check collected, or why it isn't reporting." />
            <x-monitoring.matrix :category="$category" :capabilities="$capabilities" :sites="$sites" />
        </section>
    @endif

    <section aria-labelledby="scans">
        <x-monitoring.heading id="scans" title="Repository scans" note="Scans read GitHub's Dependabot alerts. Automatic scans are set in each repository's workflow, as before." />
        <ul class="divide-y divide-line rounded-card border border-line bg-surface shadow-surface">
            @forelse ($repositories as $repository)
                <li class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 px-4 py-2.5 text-sm">
                    <a href="{{ route('projects.repositories.index', ['project' => $repository->project_id, 'repository' => $repository->id]) }}#repository-{{ $repository->id }}" class="break-all text-fg underline-offset-2 hover:underline">{{ $repository->full_name }}</a>
                    <span @class(['text-xs', 'text-danger-fg' => $repository->security_scan_error, 'text-fg-muted' => ! $repository->security_scan_error])>
                        {{ $repository->isGitLab() ? 'Not supported on GitLab yet' : ($repository->security_scan_error ? 'The last scan didn\'t finish' : ($repository->security_scanned_at ? 'Scanned '.$repository->security_scanned_at->diffForHumans() : 'Never scanned')) }}</span>
                </li>
            @empty
                <li class="px-4 py-4 text-sm text-fg-muted">No repositories yet.</li>
            @endforelse
        </ul>
    </section>
</x-monitoring.page>
