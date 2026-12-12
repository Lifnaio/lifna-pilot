<x-layouts.app title="Dashboard">
    <x-lifna::page-header title="Dashboard" :subtitle="$organisation?->name" />

    <x-lifna::card>
        <x-lifna::empty-state
            icon="lucide:rocket"
            title="Projects are coming next"
            description="Pilot is in early development. Soon you'll create projects, connect GitHub and hand tasks to an agent here, with your approval at every step." />
    </x-lifna::card>
</x-layouts.app>
