@php
    $failing = $latest->where('status', 'failed');
    $waiting = $journeys->reject(fn ($journey) => $journey->isApproved());
@endphp
<x-monitoring.page area="testing" title="Testing" subtitle="Automated tests, browser journeys and what has broken since they last passed." current="overview">
    @if (! $available)
        <div class="mb-8"><x-testing.unavailable /></div>
    @else
        <x-lifna::stats class="mb-8" :items="[
            ['label' => 'Failing now', 'value' => (string) $failing->count(), 'hint' => 'latest run of each'],
            ['label' => 'Open regressions', 'value' => (string) $regressions->count(), 'hint' => $regressions->filter(fn ($finding) => $finding->severity->isUrgent())->count().' critical or high'],
            ['label' => 'Browser journeys', 'value' => (string) $journeys->count(), 'hint' => $waiting->count().' waiting for approval'],
            ['label' => 'Suites on', 'value' => collect($suites)->where('state', 'ready')->count().' of '.count($suites)],
        ]" />
        <section class="mb-8" aria-labelledby="failing">
            <x-monitoring.heading id="failing" title="Failing now" :count="$failing->count()"><a href="{{ route('testing.runs') }}" class="font-medium text-fg underline underline-offset-2">See every run</a></x-monitoring.heading>
            @if ($failing->isEmpty())<p class="rounded-card border border-line bg-surface px-4 py-4 text-sm text-fg-muted">{{ $runs->isEmpty() ? 'Nothing has run yet.' : 'The latest run of every suite and journey passed or was cancelled.' }}</p>
            @else<x-testing.run-list :runs="$failing" caption="Failing test runs" />@endif
        </section>
        <section class="mb-8" aria-labelledby="regressions">
            <x-monitoring.heading id="regressions" title="Regressions" :count="$regressions->count()"><a href="{{ route('testing.regressions') }}" class="font-medium text-fg underline underline-offset-2">Compare them</a></x-monitoring.heading>
            @if ($regressions->isEmpty())<p class="rounded-card border border-line bg-surface px-4 py-4 text-sm text-fg-muted">No open regressions.</p>
            @else<x-monitoring.finding-list :findings="$regressions" caption="Open regressions" compact />@endif
        </section>
        @if ($waiting->isNotEmpty())
            <section class="mb-8" aria-labelledby="waiting">
                <x-monitoring.heading id="waiting" title="Journeys waiting for approval" :count="$waiting->count()" />
                <ul class="divide-y divide-line rounded-card border border-line bg-surface shadow-surface">@foreach ($waiting as $journey)<li class="px-4 py-3 text-sm"><a href="{{ route('testing.journeys.show', $journey->key) }}" class="font-medium text-fg underline-offset-2 hover:underline">{{ $journey->name }}</a><p class="text-xs text-fg-muted">{{ $journey->site->name }} · {{ $journey->environment }}. It can't run until someone has read it.</p></li>@endforeach</ul>
            </section>
        @endif
    @endif
    <x-testing.manual :runs="$manual" />
</x-monitoring.page>
