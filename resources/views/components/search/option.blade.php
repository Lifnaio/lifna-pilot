@props(['id', 'href', 'icon', 'hint' => null, 'detail' => null])
{{-- One result, marked up as lifna-ui's command palette marks its own, so its arrow keys, Enter and count work on both. --}}
<a href="{{ $href }}" role="option" id="{{ $id }}" aria-selected="false" tabindex="-1" {{ $attributes->class('flex min-h-9 w-full items-center gap-2.5 rounded-control px-2.5 py-1.5 text-left text-sm text-fg hover:bg-subtle aria-selected:bg-subtle [@media(pointer:coarse)]:min-h-11') }}>
    <iconify-icon icon="{{ $icon }}" class="flex-shrink-0 text-base text-fg-muted" aria-hidden="true"></iconify-icon>
    <span class="min-w-0 flex-1">
        <span class="block truncate">{{ $slot }}</span>
        @if ($detail)<span class="block truncate text-xs text-fg-muted">{{ $detail }}</span>@endif
    </span>
    @if ($hint)<span class="flex-shrink-0 font-mono text-xs text-fg-muted">{{ $hint }}</span>@endif
</a>
