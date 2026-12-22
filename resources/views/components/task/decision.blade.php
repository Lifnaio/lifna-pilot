@props([
    'kicker', // what kind of decision, as a badge: "Check failing", "Suggested ticket update"
    'title',
    'tone' => 'warning', // the badge's tone only: warning needs a decision, danger is a failure, neutral waits on people
    'lead' => null, // one or two sentences under the title
    'label' => null, // the region's name when several decisions can share a title, so each landmark stays unique
])
{{-- The one thing the conversation is waiting for, as designed: a neutral card whose badge carries the meaning (colour
     never fills or outlines the card), detail sections under a divider, and the actions pinned at the bottom of the
     conversation so the composer never covers them. A candidate for lifna-ui once a second product needs it. --}}
<section {{ $attributes->merge(['class' => 'scroll-mt-4 rounded-card border border-line bg-surface shadow-surface']) }} aria-label="{{ $label ?? $title }}" data-decision>
    <div class="px-4 py-3.5">
        <p><x-lifna::badge :tone="$tone">{{ $kicker }}</x-lifna::badge></p>
        <h2 class="mt-2 text-base font-semibold text-fg">{{ $title }}</h2>
        @if ($lead)
            <p class="mt-1 text-sm leading-6 text-fg-muted">{{ $lead }}</p>
        @endif
    </div>
    @if (! $slot->isEmpty())
        <div class="space-y-3 border-t border-line px-4 py-3 text-sm">{{ $slot }}</div>
    @endif
    @isset($actions)
        <div {{ $actions->attributes->class(['sticky bottom-0 z-10 flex flex-wrap items-center gap-2 rounded-b-card border-t border-line bg-subtle px-4 py-3']) }}>{{ $actions }}</div>
    @endisset
</section>
