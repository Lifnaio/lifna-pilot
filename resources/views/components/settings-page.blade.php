{{--
    A settings page: the You/Team list on the left from lg up, and a Back link to the Settings index below it.
    As the Settings index itself ($settingsIndex), phones get the full-width list and desktops this page with
    Account chosen, so the list never stands alone on a wide screen.
--}}
@props(['current', 'title', 'subtitle' => null, 'pageTitle' => null])
@php($index = $settingsIndex ?? false)
<x-layouts.app :title="$index ? 'Settings' : ($pageTitle ?? $title)" width="max-w-5xl">
    @if ($index)
        <div class="lg:hidden" data-settings-index>
            <x-lifna::page-header title="Settings" />
            @include('settings.partials.nav', ['current' => '', 'phone' => true])
        </div>
    @endif
    <div @class(['flex gap-10', 'max-lg:hidden' => $index])>
        @include('settings.partials.nav', ['current' => $current])
        <div class="min-w-0 flex-1" data-settings-page="{{ $current }}">
            <a href="{{ route('settings.index') }}" class="mb-3 inline-flex min-h-11 items-center gap-1 text-sm text-fg-muted hover:text-fg lg:hidden" data-settings-back>
                <iconify-icon icon="lucide:chevron-left" class="text-base" aria-hidden="true"></iconify-icon>Settings
            </a>
            <x-lifna::page-header :title="$title" :subtitle="$subtitle">
                @isset($actions)
                    <x-slot:actions>{{ $actions }}</x-slot:actions>
                @endisset
            </x-lifna::page-header>
            {{ $slot }}
        </div>
    </div>
</x-layouts.app>
