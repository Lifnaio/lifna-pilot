{{-- Every website against every check in a section. A check that isn't reporting says so in words, and links to why. --}}
@props(['category', 'capabilities', 'sites'])
<x-lifna::table :caption="$category->label().' checks by website'">
    <thead class="border-b border-line text-left text-xs text-fg-muted">
        <tr><th scope="col" class="px-4 py-2 font-medium">Website</th>
            @foreach ($capabilities as $capability)<th scope="col" class="px-4 py-2 font-medium">{{ $capability['label'] }}</th>@endforeach</tr>
    </thead>
    <tbody class="divide-y divide-line">
        @foreach ($sites as $site)
            <tr class="align-top">
                <td class="px-4 py-3 font-medium text-fg" data-primary data-label="Website">{{ $site->name }}</td>
                @foreach ($capabilities as $key => $capability)
                    <td class="px-4 py-3" data-label="{{ $capability['label'] }}">
                        <a href="{{ route('monitoring.capability', [$category, $key, 'site' => $site->key]) }}" class="inline-flex underline-offset-2 hover:underline"><x-monitoring.status :of="$site->state($key)" class="whitespace-nowrap" /><span class="sr-only">: {{ $capability['label'] }} on {{ $site->name }}</span></a>
                    </td>
                @endforeach
            </tr>
        @endforeach
    </tbody>
</x-lifna::table>
