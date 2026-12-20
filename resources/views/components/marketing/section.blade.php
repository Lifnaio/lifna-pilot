@props(['n' => null, 'id', 'title' => null, 'intro' => null, 'alt' => false])
<section id="{{ $id }}" @if ($title) aria-labelledby="{{ $id }}-h" @endif @class([
    'border-t border-line',
    'bg-canvas' => $alt,
    'bg-surface' => !$alt,
])>
    <div class="mx-auto max-w-6xl px-6 py-16 sm:py-20">
        @if ($title)
            <div class="flex items-baseline gap-4">
                @if ($n)
                    <span class="font-mono text-[13px] text-fg-subtle" aria-hidden="true">{{ str_pad((string) $n, 2, '0', STR_PAD_LEFT) }}</span>
                @endif
                <h2 id="{{ $id }}-h" class="text-2xl font-semibold tracking-tight sm:text-[28px]">{{ $title }}</h2>
            </div>
            @if ($intro)
                <p class="mt-3 max-w-2xl text-[15px] leading-relaxed text-fg-muted">{{ $intro }}</p>
            @endif
        @endif
        {{ $slot }}
    </div>
</section>
