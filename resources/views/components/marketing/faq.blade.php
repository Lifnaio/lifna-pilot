@props(['items', 'alt' => false])
<section aria-labelledby="questions-h" @class([
    'border-t border-line',
    'bg-canvas' => $alt,
    'bg-surface' => !$alt,
])>
    <div class="mx-auto max-w-3xl px-6 py-16 sm:py-20">
        <h2 id="questions-h" class="text-2xl font-semibold tracking-tight">Questions</h2>
        <div class="mt-6 border-b border-line">
            @foreach ($items as [$q, $a])
                <details class="group border-t border-line">
                    <summary class="cursor-pointer list-none py-4 pr-8 text-[15px] font-medium [&::-webkit-details-marker]:hidden"><span
                            class="mr-2 inline-block text-fg-subtle transition-transform group-open:rotate-90" aria-hidden="true">›</span>{{ $q }}
                    </summary>
                    <p class="pb-5 pl-5 text-sm leading-relaxed text-fg-muted">{{ $a }}</p>
                </details>
            @endforeach
        </div>
    </div>
</section>
@push('marketing-schema')
    <script type="application/ld+json">{!! json_encode(['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => collect($items)->map(fn ($i) => ['@type' => 'Question', 'name' => $i[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $i[1]]])->all()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) !!}</script>
@endpush
