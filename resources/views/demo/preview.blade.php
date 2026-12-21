<x-layouts.app :title="'Preview '.$environment">
    <x-lifna::page-header :title="$site.' · '.$environment" subtitle="A simulated preview environment." :breadcrumbs="[['label' => 'Demonstration guide', 'url' => route('demo.guide')], ['label' => 'Preview']]" />

    <x-lifna::card :level="2" title="This is where the preview site would open">
        <p class="text-sm text-fg-muted">In a real installation Lifna Cloud builds {{ $repository }} at this branch and this link opens the running site behind its password. In the demonstration nothing is built, so testers can follow the testing instructions here and record a pass or a fail back in the task.</p>
    </x-lifna::card>
</x-layouts.app>
