@props(['label'])
<div>
    <div class="mb-2 flex items-center justify-between px-3 group-data-[collapsed=true]/sidebar:hidden">
        <p class="truncate text-xs font-medium uppercase tracking-wide text-slate-500">{{ $label }}</p>
        {{ $action ?? '' }}
    </div>
    <div class="space-y-1">{{ $slot }}</div>
</div>
