{{-- Findings as a table; on phones each row becomes a labelled block. Task status is its own column, never merged with the finding's. --}}
@props(['findings', 'caption', 'actions' => null, 'compact' => false])
{{-- Positioned, so the hidden "Actions" heading scrolls with the table instead of widening the page. --}}
<x-lifna::table :caption="$caption" {{ $attributes->class(['relative']) }}>
    <thead class="border-b border-line text-left text-xs text-fg-muted">
        <tr>
            <th scope="col" class="px-4 py-2 font-medium">Finding</th>
            <th scope="col" class="px-4 py-2 font-medium">Severity</th>
            <th scope="col" class="px-4 py-2 font-medium">Status</th>
            @unless ($compact)<th scope="col" class="px-4 py-2 font-medium sm:max-lg:hidden">First seen</th>@endunless
            <th scope="col" class="px-4 py-2 font-medium">Last seen</th>
            <th scope="col" class="px-4 py-2 font-medium">Task or ticket</th>
            @if ($actions !== null)<th scope="col" class="w-12 px-2 py-2"><span class="sr-only">Actions</span></th>@endif
        </tr>
    </thead>
    <tbody class="divide-y divide-line">
        @foreach ($findings as $finding)
            <tr class="align-top" data-finding="{{ $finding->key }}">
                <td class="px-4 py-3 sm:min-w-[16rem]" data-primary data-label="Finding">
                    <a href="{{ $finding->url() }}" class="font-medium text-fg underline-offset-2 hover:underline">{{ $finding->title }}</a>
                    <span class="mt-0.5 block text-xs text-fg-muted">{{ $finding->capabilityLabel() }} · {{ $finding->where() }}</span>
                </td>
                <td class="px-4 py-3" data-label="Severity"><x-monitoring.severity :of="$finding->severity" /></td>
                <td class="whitespace-nowrap px-4 py-3" data-label="Status"><x-monitoring.status :of="$finding->status" />
                    @if ($finding->snoozedUntil)<span class="block text-xs text-fg-muted">Until {{ $finding->snoozedUntil->format('j M') }}</span>@endif
                </td>
                @unless ($compact)<td class="whitespace-nowrap px-4 py-3 text-fg-muted sm:max-lg:hidden" data-label="First seen"><time datetime="{{ $finding->firstSeen->toIso8601String() }}">{{ $finding->firstSeen->diffForHumans(short: true) }}</time></td>@endunless
                <td class="whitespace-nowrap px-4 py-3 text-fg-muted" data-label="Last seen"><time datetime="{{ $finding->lastSeen->toIso8601String() }}">{{ $finding->lastSeen->diffForHumans(short: true) }}</time>
                    @if ($finding->occurrences > 1)<span class="block text-xs">{{ number_format($finding->occurrences) }} times</span>@endif
                </td>
                <td class="px-4 py-3" data-label="Task or ticket"><x-monitoring.linked :finding="$finding" /></td>
                @if ($actions !== null)
                    <td class="px-2 py-2 text-right max-sm:text-left" data-label="Actions"><x-monitoring.row-actions :finding="$finding" :actions="$actions[$finding->key] ?? []" /></td>
                @endif
            </tr>
        @endforeach
    </tbody>
</x-lifna::table>
