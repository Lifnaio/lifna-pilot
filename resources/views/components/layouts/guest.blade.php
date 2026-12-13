<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? 'Sign in' }} · Lifna Pilot</title>
    <x-favicon />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-canvas font-sans text-slate-900 antialiased">
    <main class="flex min-h-screen flex-col items-center justify-center px-4 py-12">
        <a href="{{ url('/') }}" class="mb-8"><x-logo /></a>
        <div class="w-full max-w-md">
            {{ $slot }}
        </div>
        <p class="mt-8 max-w-md text-center text-xs text-slate-500">
            Open-source AI development with humans in control.
        </p>
    </main>
</body>
</html>
