@php
    $state = $site?->state($key);
    $S = \App\Enums\MonitorState::class;
    $live = ! app(\App\Services\Monitoring\Monitoring::class)->simulated();
@endphp
<x-monitoring.page :title="$capability['label']" :subtitle="$capability['description']"
    :breadcrumbs="[['label' => 'Monitoring', 'url' => route('monitoring.overview')], ['label' => $category->label(), 'url' => route('monitoring.section', $category)], ['label' => $capability['label']]]">
    @if ($canManage)
        <x-slot:actions><x-lifna::button size="sm" variant="secondary" icon="lucide:settings-2" :href="route('settings.monitoring').'#'.$key">Settings</x-lifna::button></x-slot:actions>
    @endif

    <x-lifna::tabs :label="$category->label().' checks'" select class="mb-5">
        @foreach ($siblings as $sibling => $about)
            <x-lifna::tab :href="route('monitoring.capability', array_filter([$category, $sibling, 'site' => $site?->key]))" :active="$sibling === $key">{{ $about['label'] }}</x-lifna::tab>
        @endforeach
    </x-lifna::tabs>

    @if (! $site)
        <x-lifna::card padding="p-0"><x-lifna::empty-state :icon="$category->icon()" title="No websites to check yet" :level="2" description="Link a repository to its hosting and its website appears here." /></x-lifna::card>
    @else
        <form method="GET" action="{{ route('monitoring.capability', [$category, $key]) }}" class="mb-6 flex flex-wrap items-end gap-x-6 gap-y-3">
            <div class="w-full sm:w-64"><x-lifna::label for="site">Website</x-lifna::label>
                <x-lifna::select id="site" name="site" data-submit-on-change>@foreach ($sites as $each)<option value="{{ $each->key }}" @selected($each->key === $site->key)>{{ $each->name }}</option>@endforeach</x-lifna::select></div>
            <noscript><x-lifna::button variant="secondary">Show</x-lifna::button></noscript>
            <p class="pb-1.5 text-sm" data-state="{{ $state->value }}"><x-monitoring.status :of="$state" /> @if ($panel)<span class="ml-2 text-fg-muted">{{ $panel['environment'] }} · checked {{ $panel['updated'] }}</span>@endif</p>
        </form>

        @if (! $panel)
            {{-- The one place every state that isn't reporting is explained: what it means, why it is so here, and what would change it. --}}
            <x-lifna::card padding="p-0" class="mb-8">
                <x-lifna::empty-state :icon="$state->isReporting() ? 'lucide:activity' : $state->icon()" :level="2" :title="$state->isReporting() ? 'Nothing to chart' : $capability['label'].': '.lcfirst($state->label())"
                    :description="$site->reasons[$key] ?? match (true) {
                        $state->isReporting() => 'This check records problems as findings. It doesn\'t keep figures to chart.',
                        $live && ! $capability['built'] => 'Pilot can\'t run this check yet.',
                        default => $state->explanation(),
                    }">
                    @if ($canManage && in_array($state, [$S::NotConfigured, $S::Paused, $S::Disconnected], true))
                        <x-slot:action><x-lifna::button variant="secondary" :href="route('settings.monitoring').'#'.$key">{{ $state === $S::Disconnected ? 'See what it needs' : 'Open settings' }}</x-lifna::button></x-slot:action>
                    @endif
                </x-lifna::empty-state>
            </x-lifna::card>
        @endif

        @if ($findings->isNotEmpty())
            <section class="mb-8" aria-labelledby="capability-findings">
                <x-monitoring.heading id="capability-findings" title="Open findings" :count="$findings->count()" />
                <x-monitoring.finding-list :findings="$findings" caption="Open findings from this check" compact />
            </section>
        @endif

        @if ($panel)<x-monitoring.blocks :blocks="$panel['blocks']" />@endif

        <p class="mt-8 max-w-3xl text-xs text-fg-muted">Reads from: {{ implode(', ', $capability['sources']) }}.@isset($capability['note']) {{ $capability['note'] }}@endisset</p>
    @endif
</x-monitoring.page>
