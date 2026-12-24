{{-- One setting in a card, folded to what it is set to. Not x-lifna::disclosure: these sit inside one, whose open state would reach their arrows. --}}
@props(['title', 'summary' => null, 'badge' => null, 'tone' => 'neutral', 'open' => false])
<details {{ $attributes->class('group/row border-t border-line') }} data-summary-row @if ($open) open @endif>
    <summary class="flex min-h-11 cursor-pointer list-none items-start gap-3 px-4 py-3 outline-none hover:bg-subtle/60 focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-accent/40 sm:px-5 [&::-webkit-details-marker]:hidden">
        <iconify-icon icon="lucide:chevron-right" class="-ml-0.5 mt-0.5 flex-shrink-0 text-base text-fg-muted transition-transform group-open/row:rotate-90 motion-reduce:transition-none" aria-hidden="true"></iconify-icon>
        <span class="min-w-0 flex-1 sm:flex sm:gap-4">
            <span class="block text-sm font-medium text-fg sm:w-40 sm:flex-shrink-0">{{ $title }}</span>
            @if (filled($summary))
                <span class="block min-w-0 text-sm text-fg-muted [overflow-wrap:anywhere]">{{ $summary }}</span>
            @endif
        </span>
        {{-- The line describes what is saved, so a change says so until it is. --}}
        <x-lifna::badge tone="info" class="hidden" data-row-changed>Not saved</x-lifna::badge>
        @if ($badge)
            <x-lifna::badge :tone="$tone" data-row-badge>{{ $badge }}</x-lifna::badge>
        @endif
    </summary>
    <div class="space-y-5 px-4 pb-5 pt-1 sm:pl-12 sm:pr-5">{{ $slot }}</div>
</details>
