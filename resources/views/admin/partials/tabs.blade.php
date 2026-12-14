<nav class="-mt-2 mb-6 flex gap-1 border-b border-slate-200" aria-label="Super admin sections">
    @foreach ([
        ['admin.overview', 'Overview', 'lucide:layout-dashboard', 'overview'],
        ['admin.teams', 'Teams', 'lucide:building-2', 'teams'],
        ['admin.users', 'People', 'lucide:users', 'users'],
    ] as [$route, $label, $icon, $key])
        <a href="{{ route($route) }}" @if ($key === $current) aria-current="page" @endif
            @class([
                '-mb-px inline-flex items-center gap-2 border-b-2 px-3 py-2.5 text-sm font-medium',
                'border-purple-700 text-purple-800' => $key === $current,
                'border-transparent text-slate-500 hover:border-slate-300 hover:text-slate-800' => $key !== $current,
            ])>
            <iconify-icon icon="{{ $icon }}"></iconify-icon>{{ $label }}
        </a>
    @endforeach
</nav>
