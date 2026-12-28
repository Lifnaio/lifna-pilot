@php
    $counts = $run->counts();
    $failed = array_filter($run->results, fn ($result) => $result[1] === 'failed');
    $words = ['passed' => ['Passed', 'success'], 'failed' => ['Failed', 'danger'], 'skipped' => ['Not run', 'pending'], 'flaky' => ['Passed on retry', 'warning']];
@endphp
<x-monitoring.page area="testing" :title="$run->name" :subtitle="\App\Services\Testing\Suites::label($run->suite).' · '.$run->trigger" :breadcrumbs="[['label' => 'Testing', 'url' => route('testing.overview')], ['label' => 'Test runs', 'url' => route('testing.runs')], ['label' => $run->key]]">
    <x-slot:actions>
        @if ($finding)<x-lifna::button size="sm" icon="lucide:git-compare" :href="$finding->url()">Open the regression</x-lifna::button>@endif
        @if ($run->journey)<x-lifna::button size="sm" variant="secondary" icon="lucide:route" :href="route('testing.journeys.show', $run->journey)">Open the journey</x-lifna::button>@endif
    </x-slot:actions>
    <div class="grid gap-x-10 gap-y-8 lg:grid-cols-[minmax(0,1fr)_18rem]">
        <div class="min-w-0 space-y-8">
            <p class="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm" data-run-status="{{ $run->status }}"><x-monitoring.status :of="$run" class="!text-base font-medium" />@if ($counts['total'])<span class="text-fg-muted">{{ number_format($counts['passed']) }} passed, {{ number_format($counts['failed']) }} failed, {{ number_format($counts['skipped']) }} not run</span>@endif</p>
            @foreach ($failed as [$name, , , $why])
                <x-lifna::alert tone="danger" :title="$name" :live="false">{{ $why }}</x-lifna::alert>
            @endforeach
            @isset($run->details['note'])<p class="text-sm text-fg-muted">{{ $run->details['note'] }}</p>@endisset

            @isset($run->details['visual'])
                @php($visual = $run->details['visual'])
                <section aria-labelledby="visual"><h2 id="visual" class="mb-2 text-sm font-semibold text-fg">Picture comparison</h2>
                    <div class="grid gap-4 sm:grid-cols-2">@foreach (['good' => 'Approved picture', 'now' => 'This run'] as $side => $label)<figure class="overflow-hidden rounded-card border border-line bg-surface shadow-surface"><x-testing.shot :name="$visual[$side]" /><figcaption class="border-t border-line px-4 py-2 text-sm text-fg">{{ $label }}</figcaption></figure>@endforeach</div>
                    <p class="mt-2 text-sm text-fg-muted">{{ $visual['changed'] }} of the page changed. The limit is {{ $visual['limit'] }}. Open the regression to accept the new picture or fix the page.</p></section>
            @endisset

            @if ($run->results)
                <section aria-labelledby="results"><h2 id="results" class="mb-2 text-sm font-semibold text-fg">{{ $run->journey ? 'Steps and checks' : 'Tests' }}</h2>
                    <ol class="divide-y divide-line rounded-card border border-line bg-surface shadow-surface">
                        @foreach ($run->results as $result)
                            <li class="flex flex-wrap items-start gap-x-4 gap-y-0.5 px-4 py-2.5 text-sm"><x-monitoring.status :of="null" :label="$words[$result[1]][0]" :tone="$words[$result[1]][1]" class="w-32 flex-shrink-0" /><span class="min-w-0 flex-[1_1_12rem] text-fg [overflow-wrap:anywhere]">{{ $result[0] }}@if (isset($result[3]) && $result[1] !== 'failed')<span class="block text-xs text-fg-muted">{{ $result[3] }}</span>@endif</span><span class="text-xs text-fg-muted">{{ $result[2] }}</span></li>
                        @endforeach
                    </ol></section>
            @endif
            @foreach ($run->details['shots'] ?? [] as [$shot, $caption])
                <section aria-labelledby="shot-{{ $loop->index }}"><h2 id="shot-{{ $loop->index }}" class="mb-2 text-sm font-semibold text-fg">Screenshot</h2><figure class="max-w-lg overflow-hidden rounded-card border border-line bg-surface shadow-surface"><x-testing.shot :name="$shot" /><figcaption class="border-t border-line px-4 py-2 text-xs text-fg-muted">{{ $caption }}</figcaption></figure></section>
            @endforeach
            @if ($run->details['console'] ?? [])
                <section aria-labelledby="console"><h2 id="console" class="mb-2 text-sm font-semibold text-fg">Browser errors</h2><x-lifna::code-block filename="Sign-in details and addresses removed" :copy="false">{{ implode("\n", $run->details['console']) }}</x-lifna::code-block></section>
            @endif
            @if ($previous)
                @php($before = $previous->counts())
                <section aria-labelledby="previous" data-previous><x-monitoring.heading id="previous" title="Compared with the run before"><a href="{{ route('testing.runs.show', $previous->key) }}" class="font-medium text-fg underline underline-offset-2">Open it</a></x-monitoring.heading>
                    <x-lifna::table caption="This run against the one before" :stack="false"><thead class="border-b border-line text-left text-xs text-fg-muted"><tr><th scope="col" class="px-4 py-2"><span class="sr-only">Figure</span></th><th scope="col" class="px-4 py-2 font-medium">Before</th><th scope="col" class="px-4 py-2 font-medium">This run</th></tr></thead>
                        <tbody class="divide-y divide-line">@foreach (['Result' => [$previous->label(), $run->label()], 'Passed' => [$before['passed'], $counts['passed']], 'Took' => [$previous->duration, $run->duration], 'Commit' => [$previous->commit, $run->commit]] as $label => [$then, $now])<tr><th scope="row" class="px-4 py-2.5 text-left font-normal text-fg-muted">{{ $label }}</th><td class="px-4 py-2.5 text-fg">{{ $then }}</td><td @class(['px-4 py-2.5 text-fg', 'font-medium' => (string) $then !== (string) $now])>{{ $now }}</td></tr>@endforeach</tbody></x-lifna::table></section>
            @endif
        </div>
        <aside aria-label="About this run"><dl class="space-y-3 text-sm">
            @foreach (array_filter(['Started' => $run->startedAt->diffForHumans(), 'Took' => $run->duration, 'Website' => $run->site, 'Environment' => $run->environment, 'Repository' => $run->repository->full_name, 'Branch' => $run->branch, 'Deployment' => $run->deployment, 'Reported by' => $run->details['ci'] ?? null]) as $label => $value)<div><dt class="text-xs text-fg-muted">{{ $label }}</dt><dd class="mt-0.5 text-fg [overflow-wrap:anywhere]">{{ $value }}</dd></div>@endforeach
            <div><dt class="text-xs text-fg-muted">Commit</dt><dd class="mt-0.5 font-mono text-xs text-fg">{{ $run->commit }}</dd></div>
            <div><dt class="text-xs text-fg-muted">Recordings</dt>@forelse ($run->details['files'] ?? [] as [$file, $size])<dd class="mt-0.5 text-fg">{{ $file }}, {{ $size }}</dd>@empty<dd class="mt-0.5 text-fg-muted">None kept</dd>@endforelse
                @if ($run->details['files'] ?? [])<dd class="mt-1 text-xs text-fg-muted">Not downloadable in this demonstration. Real ones will have sign-in details removed.</dd>@endif</div>
        </dl><p class="mt-5 border-t border-line pt-4 text-xs text-fg-muted">An automated result. Testing by a person is recorded on the task.</p></aside>
    </div>
</x-monitoring.page>
