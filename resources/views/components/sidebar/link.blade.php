@props(['href', 'icon', 'active' => false, 'nested' => false])
<a href="{{ $href }}" @if ($active) aria-current="page" @endif title="{{ trim($slot) }}"
    @class([
        'group relative flex items-center gap-2.5 rounded-control px-2.5 text-sm transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-accent',
        'group-data-[collapsed=true]/sidebar:justify-center group-data-[collapsed=true]/sidebar:px-0',
        'h-8' => ! $nested,
        'h-7 pl-10 group-data-[collapsed=true]/sidebar:hidden' => $nested,
        'bg-subtle font-medium text-fg' => $active,
        'text-fg-muted hover:bg-subtle hover:text-fg' => ! $active,
    ])>
    @if ($active)
        {{-- Matches <x-lifna::nav-item>: "you are here" is a short accent rail, never a filled colour block. --}}
        <span class="absolute bottom-2 left-0 top-2 w-[2px] rounded-r-full bg-accent" aria-hidden="true"></span>
    @endif
    @unless ($nested)
        <iconify-icon icon="{{ $icon }}" @class(['flex-shrink-0 text-base', 'text-fg' => $active, 'text-fg-subtle group-hover:text-fg-muted' => ! $active])></iconify-icon>
    @endunless
    <span class="min-w-0 flex-1 truncate group-data-[collapsed=true]/sidebar:hidden">{{ $slot }}</span>
    {{ $trailing ?? '' }}
</a>
