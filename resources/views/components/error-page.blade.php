@props(['code', 'title', 'description', 'icon' => 'lucide:circle-alert'])
{{-- One error page for every status. A signed-in person who hits a 403 or 404 keeps the app around them, as in the
     approved mockup; everything else (signed out, expired forms, rate limits, server errors, maintenance) gets a
     standalone page that touches neither the database nor the session, so it still renders when those are the
     problem. Nothing here repeats the exception's message, so a page never says what exists behind it. --}}
@php
    $inApp = false;
    if (in_array((int) $code, [403, 404], true)) {
        try {
            $inApp = auth()->check();
        } catch (\Throwable) {
            $inApp = false;
        }
    }
    $signedIn = $inApp;
@endphp
@if ($inApp)
    <x-layouts.app :title="$title">
        <div class="mx-auto max-w-md pt-10" data-error-page="{{ $code }}">
            <h1 class="sr-only">{{ $title }}</h1>
            <x-lifna::empty-state :icon="$icon" :level="2" :title="$title" :description="$description">
                <x-slot:action>
                    @isset($actions)
                        {{ $actions }}
                    @else
                        <x-lifna::button :href="route('dashboard')" size="sm">Go to the overview</x-lifna::button>
                        <x-lifna::button :href="route('help.index')" variant="secondary" size="sm">Help</x-lifna::button>
                    @endisset
                </x-slot:action>
            </x-lifna::empty-state>
            <p class="mt-4 text-center font-mono text-xs text-fg-muted">{{ $code }}</p>
        </div>
    </x-layouts.app>
@else
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $title }} · Lifna Pilot</title>
    <x-lifna::theme-script />
    <x-favicon />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-dvh bg-canvas font-sans text-fg antialiased">
    <main id="main" class="flex min-h-dvh flex-col items-center px-4 pb-8 pt-10 sm:pt-20" data-error-page="{{ $code }}">
        <a href="{{ url('/') }}" aria-label="Lifna Pilot, home" class="rounded-control focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-accent">
            <x-lifna-brand::logo product="pilot" size="lg" />
        </a>
        <div class="mt-10 w-full max-w-md">
            <h1 class="sr-only">{{ $title }}</h1>
            <x-lifna::empty-state :icon="$icon" :level="2" :title="$title" :description="$description">
                <x-slot:action>
                    @isset($actions)
                        {{ $actions }}
                    @else
                        <x-lifna::button :href="url('/dashboard')" size="sm">Go to Pilot</x-lifna::button>
                    @endisset
                </x-slot:action>
            </x-lifna::empty-state>
            <p class="mt-4 text-center font-mono text-xs text-fg-muted">{{ $code }}</p>
        </div>
    </main>
</body>
</html>
@endif
