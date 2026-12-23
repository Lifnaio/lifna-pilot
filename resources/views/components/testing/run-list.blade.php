@props(['runs', 'caption' => 'Test runs'])
<x-lifna::table :caption="$caption" {{ $attributes }}>
    <thead class="border-b border-line text-left text-xs text-fg-muted"><tr>
        @foreach (['Run', 'Result', 'Where', 'Commit', 'Started', 'Took'] as $column)<th scope="col" class="px-4 py-2 font-medium">{{ $column }}</th>@endforeach
    </tr></thead>
    <tbody class="divide-y divide-line">
        @foreach ($runs as $run)
            @php($counts = $run->counts())
            <tr class="align-top" data-run="{{ $run->key }}">
                <td class="px-4 py-3 sm:min-w-[14rem]" data-primary data-label="Run"><a href="{{ route('testing.runs.show', $run->key) }}" class="font-medium text-fg underline-offset-2 hover:underline">{{ $run->name }}</a>
                    <span class="mt-0.5 block text-xs text-fg-muted">{{ \App\Services\Testing\Suites::label($run->suite) }} · {{ $run->trigger }}</span></td>
                <td class="px-4 py-3" data-label="Result"><span><x-monitoring.status :of="$run" class="whitespace-nowrap" />@if ($counts['total'])<span class="block text-xs text-fg-muted">{{ $counts['failed'] ? number_format($counts['failed']).' failed of ' : '' }}{{ $counts['failed'] ? number_format($counts['total']) : number_format($counts['passed']).' passed' }}</span>@endif</span></td>
                <td class="px-4 py-3 text-fg-muted" data-label="Where"><span>{{ $run->site ?? $run->repository->shortName() }}@if ($run->environment)<span class="block text-xs">{{ $run->environment }}</span>@endif</span></td>
                <td class="px-4 py-3 text-fg-muted" data-label="Commit"><span><code class="font-mono text-xs">{{ $run->commit }}</code><span class="block text-xs [overflow-wrap:anywhere]">{{ $run->branch }}</span></span></td>
                <td class="whitespace-nowrap px-4 py-3 text-fg-muted" data-label="Started"><time datetime="{{ $run->startedAt->toIso8601String() }}">{{ $run->startedAt->diffForHumans(short: true) }}</time></td>
                <td class="whitespace-nowrap px-4 py-3 text-fg-muted" data-label="Took">{{ $run->duration }}</td>
            </tr>
        @endforeach
    </tbody>
</x-lifna::table>
