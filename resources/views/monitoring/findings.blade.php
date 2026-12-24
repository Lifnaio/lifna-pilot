<x-monitoring.page title="Monitoring" pageTitle="Findings" subtitle="Everything the checks and tests have raised, in one list." current="findings">
    <x-monitoring.filters :action="route('monitoring.findings')" :filters="$filters" :options="$options" search
        :show="['repository', 'site', 'environment', 'category', 'severity', 'status', 'period', 'sort']" />

    <p role="status" class="mb-2 text-sm text-fg-muted">{{ trans_choice('{0} No findings|{1} :count finding|[2,*] :count findings', $total) }}@if ($total > $findings->count()), showing the first {{ $findings->count() }}@endif</p>

    @if ($findings->isEmpty())
        <x-lifna::card padding="p-0">
            @if ($filters->isNarrowed())
                <x-lifna::empty-state icon="lucide:search" title="No findings match" description="Try another status or period, or clear the filters." :level="2">
                    <x-slot:action><x-lifna::button variant="secondary" :href="route('monitoring.findings')">Clear filters</x-lifna::button></x-slot:action>
                </x-lifna::empty-state>
            @else
                <x-lifna::empty-state icon="lucide:inbox" :title="$any ? 'Nothing needs work' : 'No findings yet'" :level="2"
                    description="This covers only the checks that are reporting. See Overview for the ones that aren't." />
            @endif
        </x-lifna::card>
    @else
        <x-monitoring.finding-list :findings="$findings" caption="Findings" :actions="$actions" />
    @endif
</x-monitoring.page>
