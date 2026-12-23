{{--
    The frame of every Monitoring and Testing page: title, the section's own tabs (a labelled menu on phones) and, in a
    demonstration, one line that says the data is made up. A page inside a section passes breadcrumbs instead of tabs.
--}}
@props(['title', 'subtitle' => null, 'pageTitle' => null, 'current' => null, 'area' => 'monitoring', 'breadcrumbs' => [], 'width' => 'max-w-6xl'])
@inject('monitoring', \App\Services\Monitoring\Monitoring::class)
@php
    $tabs = [];
    if ($current && $area === 'testing') {
        $tabs = ['overview' => ['Overview', route('testing.overview')], 'suites' => ['Test suites', route('testing.suites')], 'journeys' => ['Browser journeys', route('testing.journeys')],
            'regressions' => ['Regressions', route('testing.regressions')], 'runs' => ['Test runs', route('testing.runs')]];
    } elseif ($current) {
        $tabs = ['overview' => ['Overview', route('monitoring.overview')], 'findings' => ['Findings', route('monitoring.findings')]];
        $team = app(\App\Services\CurrentOrganisation::class)->for(auth()->user());
        foreach (\App\Enums\MonitoringCategory::sections() as $section) {
            if ($monitoring->maySee($team, auth()->user(), $section)) {
                $tabs[$section->value] = [$section->label(), route('monitoring.section', $section)];
            }
        }
    }
@endphp
<x-layouts.app :title="$pageTitle ?? $title" :width="$width">
    <x-lifna::page-header :title="$title" :subtitle="$subtitle" :breadcrumbs="$breadcrumbs" class="!mb-4">
        @isset($actions)
            <x-slot:actions>{{ $actions }}</x-slot:actions>
        @endisset
    </x-lifna::page-header>
    @if ($monitoring->simulated())
        <p class="mb-4 flex items-start gap-1.5 text-xs text-fg-muted" data-simulated>
            <iconify-icon icon="lucide:flask-conical" class="mt-px flex-shrink-0 text-sm" aria-hidden="true"></iconify-icon>
            <span>Simulated data. No website is checked and no test is run in this demonstration.</span>
        </p>
    @endif
    @if ($tabs)
        <x-lifna::tabs :label="ucfirst($area)" select class="mb-6">
            @foreach ($tabs as $key => [$label, $href])
                <x-lifna::tab :href="$href" :active="$current === $key">{{ $label }}</x-lifna::tab>
            @endforeach
        </x-lifna::tabs>
    @endif
    {{ $slot }}
</x-layouts.app>
