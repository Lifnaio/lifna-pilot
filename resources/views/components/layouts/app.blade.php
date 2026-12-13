<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? 'Dashboard' }} · Lifna Pilot</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-canvas font-sans text-slate-900 antialiased">
    <div class="flex min-h-screen">
        <aside class="sticky top-0 flex h-screen w-64 flex-shrink-0 flex-col border-r border-slate-200 bg-white">
            <div class="flex h-16 items-center px-5">
                <a href="{{ route('dashboard') }}"><x-logo /></a>
            </div>

            @if ($currentOrganisation)
                <div class="px-3 pb-3">
                    <details data-org-switcher class="group relative">
                        <summary class="flex cursor-pointer list-none items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm hover:bg-slate-50 [&::-webkit-details-marker]:hidden">
                            <iconify-icon icon="{{ $currentOrganisation->personal ? 'lucide:user' : 'lucide:building-2' }}" class="text-slate-500"></iconify-icon>
                            <span class="min-w-0 flex-1 truncate font-medium text-slate-800">{{ $currentOrganisation->name }}</span>
                            <iconify-icon icon="lucide:chevrons-up-down" class="text-slate-400"></iconify-icon>
                        </summary>
                        <div class="absolute left-0 right-0 top-full z-50 mt-1.5 rounded-xl border border-slate-200 bg-white p-1.5 shadow-lg shadow-slate-200/80">
                            <p class="px-3 pb-1 pt-1.5 text-xs font-medium uppercase tracking-wide text-slate-400">Organisations</p>
                            @foreach ($organisations as $org)
                                <form method="POST" action="{{ route('organisations.switch', $org) }}">
                                    @csrf
                                    <button type="submit" @class([
                                        'flex w-full items-center gap-2 rounded-lg px-3 py-2 text-left text-sm font-medium transition-colors',
                                        'bg-purple-50 text-purple-900' => $org->is($currentOrganisation),
                                        'text-slate-700 hover:bg-slate-50' => ! $org->is($currentOrganisation),
                                    ])>
                                        <span class="min-w-0 flex-1 truncate">{{ $org->name }}</span>
                                        @if ($org->is($currentOrganisation))
                                            <iconify-icon icon="lucide:check" class="text-purple-700"></iconify-icon>
                                        @endif
                                    </button>
                                </form>
                            @endforeach
                        </div>
                    </details>
                </div>
            @endif

            <nav class="flex-1 space-y-1 px-3" aria-label="Main">
                <x-nav-link :href="route('dashboard')" icon="lucide:layout-dashboard" :active="request()->routeIs('dashboard')">Dashboard</x-nav-link>
                <x-nav-link :href="route('projects.index')" icon="lucide:folder-git-2" :active="request()->routeIs('projects.*')">Projects</x-nav-link>
            </nav>

            <div class="border-t border-slate-200 p-3">
                <div class="flex items-center gap-3 px-2 py-1">
                    <div class="flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-full bg-purple-100 text-sm font-semibold text-purple-700">
                        {{ mb_strtoupper(mb_substr(auth()->user()->name, 0, 1)) }}
                    </div>
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-sm font-medium text-slate-800">{{ auth()->user()->name }}</p>
                        <p class="truncate text-xs text-slate-500">{{ auth()->user()->email }}</p>
                    </div>
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit" class="rounded-md p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-700" title="Log out" aria-label="Log out">
                            <iconify-icon icon="lucide:log-out"></iconify-icon>
                        </button>
                    </form>
                </div>
            </div>
        </aside>

        <main class="min-w-0 flex-1 px-8 py-8">
            <div class="mx-auto max-w-5xl">
                @if (session('status'))
                    <x-lifna::alert tone="success" class="mb-6">{{ session('status') }}</x-lifna::alert>
                @endif
                @if (session('error'))
                    <x-lifna::alert tone="danger" class="mb-6">{{ session('error') }}</x-lifna::alert>
                @endif
                {{ $slot }}
            </div>
        </main>
    </div>
    <script>
        document.addEventListener('click', (event) => {
            document.querySelectorAll('[data-org-switcher][open]').forEach((menu) => {
                if (!menu.contains(event.target)) menu.open = false;
            });
        });
    </script>
</body>
</html>
