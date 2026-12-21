<x-layouts.app :title="$title">
    <x-lifna::page-header :title="$title" subtitle="Not available in a demonstration environment." :breadcrumbs="[['label' => 'Demonstration guide', 'url' => route('demo.guide')], ['label' => $title]]" />

    <x-lifna::card :level="2">
        <p class="text-sm text-fg-muted">{{ $text }}</p>
        @if ($ref)
            <p class="mt-3 font-mono text-xs text-fg-muted">{{ $ref }}</p>
        @endif
        <div class="mt-4"><x-lifna::button variant="secondary" :href="url()->previous()" icon="lucide:arrow-left">Back</x-lifna::button></div>
    </x-lifna::card>
</x-layouts.app>
