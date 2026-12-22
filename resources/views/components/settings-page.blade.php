{{--
    A settings page, 4xl wide for forms; pages built around a table or a report (Members, Workflows, Usage and
    spend) pass width="max-w-6xl". Its navigation is the settings sidebar, which replaces the task sidebar (and is the
    menu drawer below 64em), so the page itself carries none. As the Settings index ($settingsIndex),
    phones get the plain list of settings and wide screens get this page with Account chosen.
--}}
@props(['current', 'title', 'subtitle' => null, 'pageTitle' => null, 'width' => 'max-w-4xl'])
@php($index = $settingsIndex ?? false)
<x-layouts.app :title="$index ? 'Settings' : ($pageTitle ?? $title)" :width="$width" :settings="$current">
    @if ($index)
        <div class="lg:hidden" data-settings-index>
            <x-lifna::page-header title="Settings" />
            @include('settings.partials.nav')
        </div>
    @endif
    <div @class(['min-w-0', 'max-lg:hidden' => $index]) data-settings-page="{{ $current }}">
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
</x-layouts.app>
