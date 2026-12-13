@props(['href', 'icon', 'active' => false, 'nested' => false])
<a href="{{ $href }}" @if ($active) aria-current="page" @endif title="{{ trim($slot) }}"
    @class([
        'group flex items-center gap-3 rounded-lg px-3 text-sm font-medium transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-300',
        'group-data-[collapsed=true]/sidebar:justify-center group-data-[collapsed=true]/sidebar:px-0',
        'py-2' => ! $nested,
        'py-1.5 pl-11 group-data-[collapsed=true]/sidebar:hidden' => $nested,
        'bg-purple-100/90 text-purple-700' => $active,
        'text-slate-900 hover:bg-white/70' => ! $active,
    ])>
    @unless ($nested)
        <span @class(['flex h-6 w-6 flex-shrink-0 items-center justify-center', 'text-purple-700' => $active, 'text-slate-800' => ! $active])>
            <iconify-icon icon="{{ $icon }}" class="text-lg"></iconify-icon>
        </span>
    @endunless
    <span class="truncate group-data-[collapsed=true]/sidebar:hidden">{{ $slot }}</span>
    {{ $trailing ?? '' }}
</a>
