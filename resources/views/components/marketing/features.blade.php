@props(['items', 'columns' => 3])
<ul @class([
    'mt-8 grid gap-x-8 gap-y-2',
    'sm:grid-cols-2' => $columns >= 2,
    'lg:grid-cols-3' => $columns === 3,
    'lg:grid-cols-4' => $columns === 4,
])>
    @foreach ($items as $item)
        <li class="border-t border-line py-5">
            <div class="flex items-start justify-between gap-3">
                <h3 class="flex items-center gap-2 text-[15px] font-semibold">
                    {{-- Official marks of the services the item names; decorative, since the text names them. --}}
                    @foreach ($item['brands'] ?? [] as $brand)
                        <x-lifna::brand-logo :brand="$brand" size="sm" />
                    @endforeach
                    <span>{{ $item['title'] }}</span>
                </h3>
                @isset($item['status'])
                    <x-marketing.status :status="$item['status']" class="mt-0.5" />
                @endisset
            </div>
            <p class="mt-1.5 text-sm leading-relaxed text-fg-muted">{{ $item['text'] }}</p>
            @isset($item['link'])
                <a href="{{ $item['link'][1] }}"
                    class="mt-2 inline-flex items-center gap-1.5 text-sm underline decoration-line-strong underline-offset-4 hover:decoration-fg">
                    @if (($item['link'][2] ?? null) === 'cloud')
                        <x-lifna-brand::product-icon product="cloud" :size="16" aria-hidden="true" />
                    @elseif (isset($item['link'][2]))
                        <x-lifna::brand-logo :brand="$item['link'][2]" size="sm" />
                    @endif
                    {{ $item['link'][0] }}
                </a>
            @endisset
        </li>
    @endforeach
</ul>
