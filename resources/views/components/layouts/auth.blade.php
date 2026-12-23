@props(['title', 'heading' => null, 'subtitle' => null])
{{-- Sign-in, registration, password, two-factor and invitation pages: the shared lifna-ui auth-shell (approved
     21 Dec), with the demonstration label above the heading where it applies. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} · Lifna Pilot{{ \App\Services\Demo\DemoMode::active() ? ' (demo)' : '' }}</title>
    <x-lifna::theme-script />
    <x-favicon />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-dvh bg-canvas font-sans text-fg antialiased">
    <x-lifna::auth-shell :title="$heading ?? $title" :subtitle="$subtitle" :home="url('/')" label="Lifna Pilot, home">
        <x-slot:mark><x-lifna-brand::logo product="pilot" size="lg" /></x-slot:mark>
        @if (\App\Services\Demo\DemoMode::active())
            <x-slot:notice>
                <x-lifna::alert tone="neutral" icon="lucide:flask-conical" :live="false" title="Demonstration environment" data-demo-label>
                    Sign in with a test account. Git hosts, Jira, Claude, previews and email are simulated, and nothing leaves this server.
                </x-lifna::alert>
            </x-slot:notice>
        @endif
        {{ $slot }}
        @isset($after)
            <x-slot:after>{{ $after }}</x-slot:after>
        @endisset
        <x-slot:footer>
            <a href="{{ route('terms') }}" class="hover:text-fg hover:underline">Terms</a>
            <span aria-hidden="true"> · </span>
            <a href="{{ route('privacy') }}" class="hover:text-fg hover:underline">Privacy</a>
            <span aria-hidden="true"> · </span>
            <span>Open-source AI development with humans in control</span>
        </x-slot:footer>
    </x-lifna::auth-shell>
    <x-form-errors />
    <x-notification-sync />
</body>
</html>
