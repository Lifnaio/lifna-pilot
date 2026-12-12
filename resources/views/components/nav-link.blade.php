@props(['href', 'icon', 'active' => false])
<a href="{{ $href }}" @if ($active) aria-current="page" @endif
    @class([
        'flex items-center gap-3 rounded-lg px-3 py-2 text-sm font-medium transition-colors',
        'bg-purple-50 text-purple-900' => $active,
        'text-slate-600 hover:bg-slate-100 hover:text-slate-900' => ! $active,
    ])>
    <iconify-icon icon="{{ $icon }}" @class(['text-base', 'text-purple-700' => $active, 'text-slate-400' => ! $active])></iconify-icon>
    {{ $slot }}
</a>
