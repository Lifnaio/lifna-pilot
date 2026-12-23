@props(['id', 'title', 'count' => null, 'note' => null])
<div class="mb-2 flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
    <h2 id="{{ $id }}" class="text-sm font-semibold text-fg">{{ $title }}@if ($count !== null) <span class="ml-1 font-mono text-xs font-normal text-fg-muted">{{ $count }}</span>@endif</h2>
    @if (trim($slot) !== '')<div class="text-sm">{{ $slot }}</div>@endif
</div>
@if ($note)<p class="-mt-1 mb-2 max-w-3xl text-sm text-fg-muted">{{ $note }}</p>@endif
