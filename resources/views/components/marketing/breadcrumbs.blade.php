@props(['items'])
{{-- items: [label, url] pairs from the top level down; the last one is the current page and is not linked. --}}
<nav aria-label="Breadcrumb" class="mx-auto max-w-6xl px-6 pt-6">
    <ol class="flex flex-wrap items-center gap-1.5 text-[13px] text-fg-subtle">
        @foreach ($items as $i => [$label, $url])
            @if ($loop->last)
                <li aria-current="page" class="text-fg-muted">{{ $label }}</li>
            @else
                <li><a href="{{ $url }}" class="hover:text-fg">{{ $label }}</a></li>
                <li aria-hidden="true">/</li>
            @endif
        @endforeach
    </ol>
</nav>
@push('marketing-schema')
    <script type="application/ld+json">{!! json_encode(['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => collect($items)->values()->map(fn ($item, $i) => ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $item[0], 'item' => $item[1]])->all()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) !!}</script>
@endpush
