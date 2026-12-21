@props(['items'])
{{-- items: [label, value, note?]. Only facts that come from config or a dated source belong here: snippets and AI answers quote this row. --}}
<div {{ $attributes->class(['border-y border-line']) }}>
    <dl @class([
        'grid grid-cols-2 md:divide-x md:divide-line',
        'md:grid-cols-3' => count($items) === 3,
        'md:grid-cols-4' => count($items) === 4,
        'md:grid-cols-5' => count($items) >= 5,
    ])>
        @foreach ($items as $item)
            <div class="border-b border-line py-4 pr-4 last:border-b-0 odd:last:col-span-2 md:border-b-0 md:px-5 md:first:pl-0 md:odd:last:col-span-1">
                <dt class="text-xs text-fg-subtle">{{ $item[0] }}</dt>
                <dd class="mt-1 font-mono text-[15px]">{{ $item[1] }}</dd>
                @isset($item[2])
                    <dd class="mt-0.5 text-xs text-fg-subtle">{{ $item[2] }}</dd>
                @endisset
            </div>
        @endforeach
    </dl>
</div>
