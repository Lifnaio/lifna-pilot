@props(['title', 'collapsible' => false, 'open' => true, 'summary' => null])
{{-- One card in Task details, as designed: a title row with an optional verdict on the right, then the body. Neutral
     always; colour only marks the verdict. A collapsible card folds to that title row, with a short summary beside
     the title, so the panel reads at a glance; cards that hold a blocker are passed open so it is never hidden. --}}
<section {{ $attributes->merge(['class' => 'overflow-hidden rounded-card border border-line bg-surface shadow-surface']) }}>
    @if ($collapsible)
        <details class="group/card" @if ($open) open @endif data-details-card>
            <summary class="flex min-h-11 cursor-pointer list-none flex-wrap items-center gap-x-3 gap-y-1 px-3.5 py-2.5 hover:bg-subtle/60 group-open/card:border-b group-open/card:border-line [&::-webkit-details-marker]:hidden">
                <iconify-icon icon="lucide:chevron-right" class="-ml-0.5 flex-shrink-0 text-sm text-fg-muted transition-transform group-open/card:rotate-90" aria-hidden="true"></iconify-icon>
                <h3 class="text-sm font-semibold text-fg">{{ $title }}</h3>
                @if (filled($summary))
                    <span class="min-w-[7rem] flex-1 text-xs text-fg-muted [overflow-wrap:anywhere]" data-details-summary>{{ $summary }}</span>
                @else
                    <span class="flex-1"></span>
                @endif
                {{ $verdict ?? '' }}
            </summary>
            {{ $slot }}
        </details>
    @else
        <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 border-b border-line px-3.5 py-2.5">
            <h3 class="text-sm font-semibold text-fg">{{ $title }}</h3>
            {{ $verdict ?? '' }}
        </div>
        {{ $slot }}
    @endif
</section>
