@props(['title' => null, 'wide' => false])
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? 'Sign in' }} · Lifna Pilot{{ \App\Services\Demo\DemoMode::active() ? ' (demo)' : '' }}</title>
    <x-lifna::theme-script />
    <x-favicon />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-canvas font-sans text-fg antialiased">
    <main class="flex min-h-screen flex-col items-center justify-center px-4 py-12">
        <a href="{{ url('/') }}" class="mb-8"><x-lifna-brand::logo product="pilot" /></a>
        <div @class(['w-full', 'max-w-3xl' => $wide, 'max-w-md' => ! $wide])>
            @if (\App\Services\Demo\DemoMode::active())
                <x-lifna::alert tone="warning" class="mb-4" title="Demonstration environment" data-demo-label>
                    Sign in with a test account. Git hosts, Jira, Claude, previews and email are simulated, and nothing leaves this server.
                </x-lifna::alert>
            @endif
            {{ $slot }}
        </div>
        <p class="mt-8 max-w-md text-center text-xs text-fg-muted">
            Open-source AI development with humans in control.
            <span aria-hidden="true">·</span>
            <a href="{{ route('terms') }}" class="font-medium text-fg-muted underline-offset-2 hover:text-fg hover:underline">Terms</a>
            <span aria-hidden="true">·</span>
            <a href="{{ route('privacy') }}" class="font-medium text-fg-muted underline-offset-2 hover:text-fg hover:underline">Privacy</a>
        </p>
    </main>
    <x-form-errors />
    <x-notification-sync />
</body>
</html>
