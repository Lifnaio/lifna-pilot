@props(['label'])
<div>
    <div class="flex items-center justify-between px-2.5 pb-1.5 group-data-[collapsed=true]/sidebar:hidden">
        <p class="truncate font-mono text-2xs uppercase tracking-[0.08em] text-fg-subtle">{{ $label }}</p>
        {{ $action ?? '' }}
    </div>
    <div class="space-y-px">{{ $slot }}</div>
</div>
