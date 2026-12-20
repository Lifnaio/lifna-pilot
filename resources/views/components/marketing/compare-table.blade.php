@props(['cols', 'rows', 'sources' => []])
@php
    // A cell is text, or [text, source number] when a competitor figure needs its source. Every competitor claim carries one,
    // so a reader can check it and the comparison stays fair.
    $text = fn($cell) => is_array($cell) ? $cell[0] : $cell;
    $source = fn($cell) => is_array($cell) ? $cell[1] : null;
@endphp
<ul class="mt-8 border-b border-line md:hidden">
    @foreach ($rows as $row)
        <li class="border-t border-line py-4">
            <span class="font-semibold">{{ $text($row[0]) }}</span>
            <dl class="mt-2 space-y-1 text-sm">
                @foreach (array_slice($row, 1) as $k => $cell)
                    <div class="flex gap-2">
                        <dt class="w-28 shrink-0 text-fg-subtle">{{ $cols[$k + 1] }}</dt>
                        <dd class="text-fg-muted">{{ $text($cell) }}@if ($source($cell))
                                <sup class="ml-0.5 font-mono text-[11px] text-fg-subtle">[{{ $source($cell) }}]</sup>
                            @endif
                        </dd>
                    </div>
                @endforeach
            </dl>
        </li>
    @endforeach
</ul>
<div class="mt-8 hidden md:block">
    <table class="w-full border-collapse text-[15px]">
        <thead>
            <tr class="text-left text-[13px] text-fg-subtle">
                @foreach ($cols as $k => $col)
                    <th scope="col" @class(['py-2.5 font-medium', 'pr-4' => $k === 0, 'px-4' => $k > 0])>{{ $col }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $row)
                <tr class="border-t border-line align-top">
                    <th scope="row" class="py-4 pr-4 text-left font-semibold">{{ $text($row[0]) }}</th>
                    @foreach (array_slice($row, 1) as $cell)
                        <td class="px-4 py-4 text-fg-muted">{{ $text($cell) }}@if ($source($cell))
                                <sup class="ml-0.5 font-mono text-[11px] text-fg-subtle">[{{ $source($cell) }}]</sup>
                            @endif
                        </td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
@if ($sources)
    <ol class="mt-6 space-y-1 text-xs text-fg-subtle">
        @foreach ($sources as $n => [$label, $url, $checked])
            <li>[{{ $n + 1 }}] <a href="{{ $url }}" class="underline decoration-line-strong underline-offset-4 hover:decoration-fg"
                    rel="nofollow noopener">{{ $label }}</a>, checked {{ \Illuminate\Support\Carbon::parse($checked)->format('j M Y') }}</li>
        @endforeach
    </ol>
@endif
