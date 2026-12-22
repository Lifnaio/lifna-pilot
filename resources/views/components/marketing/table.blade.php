@props(['cols', 'rows', 'mono' => []])
{{-- A table on wide screens; each row becomes a short labelled list on phones, so nothing scrolls sideways. --}}
<ul class="mt-8 border-b border-line md:hidden">
    @foreach ($rows as $row)
        <li class="border-t border-line py-4">
            <div class="flex items-start justify-between gap-3">
                <span @class([
                    'font-semibold',
                    'font-mono text-sm font-medium' => in_array(0, $mono),
                ])>{{ $row['cells'][0] }}</span>
                @isset($row['status'])
                    <x-marketing.status :status="$row['status']" class="mt-0.5" />
                @endisset
            </div>
            <dl class="mt-2 space-y-1 text-sm">
                @foreach (array_slice($row['cells'], 1) as $k => $cell)
                    <div class="flex gap-2">
                        <dt class="w-24 shrink-0 text-fg-subtle">{{ $cols[$k + 1] }}</dt>
                        <dd @class([
                            'font-mono text-[13px]' => in_array($k + 1, $mono),
                            'text-fg-muted' => !in_array($k + 1, $mono),
                        ])>{{ $cell }}</dd>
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
                    @foreach ($row['cells'] as $k => $cell)
                        @if ($k === 0)
                            <th scope="row" @class([
                                'py-4 pr-4 text-left font-semibold',
                                'font-mono text-sm font-medium' => in_array(0, $mono),
                            ])>{{ $cell }}</th>
                        @else
                            <td @class([
                                'px-4 py-4',
                                'whitespace-nowrap font-mono text-[13px]' => in_array($k, $mono),
                                'text-fg-muted' => !in_array($k, $mono),
                            ])>{{ $cell }}</td>
                        @endif
                    @endforeach
                    @isset($row['status'])
                        <td class="py-4 pl-4"><x-marketing.status :status="$row['status']" /></td>
                    @endisset
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
