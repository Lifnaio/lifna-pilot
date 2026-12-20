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
                <h3 class="text-[15px] font-semibold">{{ $item['title'] }}</h3>
                @isset($item['status'])
                    <x-marketing.status :status="$item['status']" class="mt-0.5" />
                @endisset
            </div>
            <p class="mt-1.5 text-sm leading-relaxed text-fg-muted">{{ $item['text'] }}</p>
            @isset($item['link'])
                <a href="{{ $item['link'][1] }}"
                    class="mt-2 inline-block text-sm underline decoration-line-strong underline-offset-4 hover:decoration-fg">{{ $item['link'][0] }}</a>
            @endisset
        </li>
    @endforeach
</ul>
