{{-- Stand-in for lifna-ui's disclosure pattern (Lifnaio/lifna-ui#13), copied unchanged. Replace <x-ui.disclosure> with <x-lifna::disclosure> and delete this file once a lifna-ui release includes it. --}}
@props([
    'title',
    'summary' => null, // one line on what is inside, read while it is folded
    'open' => false,
    'id' => null,
    'level' => 3, // heading level of the title: 2 for a page's top-level sections
    'framed' => true, // false inside something that already draws a card, such as a list row
])
@php
    $id ??= \Lifnaio\LifnaUi\Id::make('disclosure');
    $tag = 'h'.max(2, min(6, (int) $level));
@endphp
{{-- A section folded to its title and a one-line summary, so a long page of settings or details reads at a glance.
     Native <details>: Enter and Space toggle it, and it opens by itself when find-in-page or a link to an id inside lands there.
     Pass open for anything the reader must not miss, such as a blocker or a field with an error. --}}
<details id="{{ $id }}" data-lifna-disclosure @if ($open) open @endif
    {{ $attributes->merge(['class' => 'group/disclosure scroll-mt-20 '.($framed ? 'overflow-hidden rounded-card border border-line bg-surface shadow-surface' : '')]) }}>
    <summary class="flex min-h-11 cursor-pointer list-none flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2.5 outline-none hover:bg-subtle/60 focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-accent/40 group-open/disclosure:border-b group-open/disclosure:border-line sm:px-5 [&::-webkit-details-marker]:hidden">
        <iconify-icon icon="lucide:chevron-right" class="-ml-0.5 flex-shrink-0 text-base text-fg-muted transition-transform group-open/disclosure:rotate-90 motion-reduce:transition-none" aria-hidden="true"></iconify-icon>
        <{{ $tag }} id="{{ $id }}-title" class="text-sm font-semibold text-fg">{{ $title }}</{{ $tag }}>
        @if (filled($summary))
            <span class="min-w-[8rem] flex-1 text-sm text-fg-muted [overflow-wrap:anywhere]" data-lifna-disclosure-summary>{{ $summary }}</span>
        @else
            <span class="flex-1"></span>
        @endif
        @isset($aside)
            <span class="flex flex-shrink-0 items-center gap-2">{{ $aside }}</span>
        @endisset
    </summary>
    <div>{{ $slot }}</div>
</details>
