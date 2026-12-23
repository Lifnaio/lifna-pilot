<x-monitoring.page area="testing" title="Testing" pageTitle="Test runs" subtitle="Every automated run, newest first." current="runs">
    @if (! $available)<x-testing.unavailable />
    @elseif (! $any)<x-lifna::card padding="p-0"><x-lifna::empty-state icon="lucide:list-checks" title="Nothing has run yet" :level="2" description="Runs appear here once a suite reports or a journey is run." /></x-lifna::card>
    @else
        <form method="GET" action="{{ route('testing.runs') }}" aria-label="Filter runs" class="mb-6 grid gap-2 sm:grid-cols-3">
            @foreach (['status' => ['Result', 'Any result', collect(\App\Services\Testing\TestRun::STATUSES)->map(fn ($status) => $status[0])], 'suite' => ['Kind', 'Every kind', $suites], 'repository' => ['Repository', 'Every repository', $repositories]] as $key => [$label, $any, $options])
                <div><label for="run-{{ $key }}" class="mb-1 block text-xs text-fg-muted">{{ $label }}</label><x-lifna::select :id="'run-'.$key" :name="$key" data-submit-on-change><option value="">{{ $any }}</option>@foreach ($options as $value => $text)<option value="{{ $value }}" @selected((string) $chosen[$key] === (string) $value)>{{ $text }}</option>@endforeach</x-lifna::select></div>
            @endforeach
            <noscript><x-lifna::button size="sm" variant="secondary">Apply</x-lifna::button></noscript>
        </form>
        @if ($runs->isEmpty())<x-lifna::card padding="p-0"><x-lifna::empty-state icon="lucide:search" title="No runs match" :level="2"><x-slot:action><x-lifna::button variant="secondary" :href="route('testing.runs')">Clear filters</x-lifna::button></x-slot:action></x-lifna::empty-state></x-lifna::card>
        @else<x-testing.run-list :runs="$runs" />@endif
    @endif
</x-monitoring.page>
