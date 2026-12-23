{{-- What a check collected, as Monitoring::panel() gives it: figures, charts, tables and notes, in one plain order. --}}
@props(['blocks'])
<div class="space-y-6">
    @foreach ($blocks as $block)
        @switch ($block['type'])
            @case ('stats')
                <x-lifna::stats :items="$block['items']" />
                @break
            @case ('callout')
                <x-lifna::alert :tone="$block['tone']" :title="$block['title']" :live="false">{{ $block['text'] }}</x-lifna::alert>
                @break
            @case ('chart')
                {{-- With few points the chart's hover areas reach past its edges. Clipped, they can't widen the page, and the margin leaves room for the tooltip. --}}
                <div class="-mx-4 overflow-x-clip px-4">
                    <x-lifna::chart :title="$block['title']" :type="$block['kind']" :series="$block['series']" :labels="$block['labels']" :description="$block['says']" axis height="h-32" :level="2"
                        :format="fn ($value) => $block['unit'] === '£' ? '£'.number_format($value) : number_format($value, floor($value) == $value ? 0 : 1).($block['unit'] ? ' '.$block['unit'] : '')" />
                </div>
                @break
            @case ('empty')
                <section>
                    <h2 class="mb-2 text-sm font-semibold text-fg">{{ $block['title'] }}</h2>
                    <div class="rounded-card border border-dashed border-line-control px-4 py-4 text-sm">
                        <p class="font-medium text-fg">{{ $block['heading'] }}</p>
                        <p class="mt-0.5 text-fg-muted">{{ $block['text'] }}</p>
                    </div>
                </section>
                @break
            @case ('table')
                <section>
                    <h2 class="mb-2 text-sm font-semibold text-fg">{{ $block['title'] }}</h2>
                    <x-lifna::table :caption="$block['title']">
                        <thead class="border-b border-line text-left text-xs text-fg-muted">
                            <tr>@foreach ($block['columns'] as $column)<th scope="col" class="px-4 py-2 font-medium">{{ $column }}</th>@endforeach</tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            @foreach ($block['rows'] as $row)
                                <tr class="align-top">
                                    @foreach ($row as $i => $cell)
                                        @php($cell = is_array($cell) ? $cell : ['text' => $cell, 'sub' => null, 'tone' => null, 'mono' => false])
                                        <td @class(['px-4 py-2.5', 'text-fg' => $i === 0 || $cell['tone'], 'text-fg-muted' => $i > 0 && ! $cell['tone']]) data-label="{{ $block['columns'][$i] ?? '' }}" @if ($i === 0) data-primary @endif>
                                            <span class="flex items-start gap-1.5">
                                                @if ($cell['tone'])<span aria-hidden="true" class="mt-1.5 inline-flex flex-shrink-0"><x-lifna::status-dot :tone="$cell['tone']" size="sm" :pulse="false" /></span>@endif
                                                <span class="min-w-0"><span @class(['[overflow-wrap:anywhere]', 'font-mono text-xs' => $cell['mono'], 'font-medium' => $i === 0 && ! $cell['mono']])>{{ $cell['text'] }}</span>
                                                    @if ($cell['sub'])<span class="block text-xs text-fg-muted">{{ $cell['sub'] }}</span>@endif
                                                </span>
                                            </span>
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </x-lifna::table>
                    @if ($block['note'])<p class="mt-2 text-xs text-fg-muted">{{ $block['note'] }}</p>@endif
                </section>
                @break
        @endswitch
    @endforeach
</div>
