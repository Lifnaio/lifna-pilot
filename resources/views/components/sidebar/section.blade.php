@props(['label'])
<div>
    <div class="flex items-center justify-between px-2.5 pb-1.5 group-data-[collapsed=true]/sidebar:hidden">
        <p class="truncate text-xs font-medium text-fg-muted">{{ $label }}</p>
        {{ $action ?? '' }}
    </div>
    <div class="space-y-px">{{ $slot }}</div>
</div>
