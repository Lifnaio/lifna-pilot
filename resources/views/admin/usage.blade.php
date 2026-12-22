<x-layouts.app title="AI usage · Super admin" admin="usage">
    <x-lifna::page-header title="AI usage" subtitle="Estimated from token counts and the prices in Pilot's configuration" />
    @php($money = fn (float $v) => \App\Services\Reports\AiCurrency::format($v))

    <div class="mb-6 grid grid-cols-2 overflow-hidden rounded-card border border-line bg-surface shadow-surface [&>*+*]:border-l [&>*]:border-line">
        @foreach ([['This month', $usage['month']], ['Last month', $usage['last_month']]] as [$label, $value])
            <div class="px-4 py-3.5">
                <div class="text-xs text-fg-muted">{{ $label }}</div>
                <div class="mt-1 font-mono text-lg font-medium tabular-nums tracking-tight text-fg">{{ $money($value) }}</div>
            </div>
        @endforeach
    </div>

    <x-lifna::card :level="2" padding="p-0" title="By team and workspace" subtitle="Highest this month first. Counts only: no task content is shown here.">
        @if ($usage['rows']->isEmpty())
            <div class="px-5 pb-5"><x-lifna::empty-state icon="lucide:chart-column" title="No AI usage yet" description="Teams appear here once the agent replies to their tasks." /></div>
        @else
            <x-lifna::table caption="AI usage by team and workspace" :stack="false" class="!rounded-none !border-0 !shadow-none" data-admin-usage>
                <thead class="border-y border-line bg-subtle text-left text-xs text-fg-muted">
                    <tr><th scope="col" class="w-full px-5 py-2 font-medium">Team</th><th scope="col" class="whitespace-nowrap px-3 py-2 text-right font-medium max-[22em]:px-1.5">This month</th><th scope="col" class="whitespace-nowrap px-5 py-2 text-right font-medium max-[22em]:pl-1.5 max-[22em]:pr-4">Last month</th></tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @foreach ($usage['rows'] as $row)
                        <tr>
                            <td class="px-5 py-2.5"><a href="{{ route('admin.teams.show', $row['organisation']) }}" class="text-fg hover:underline">{{ $row['organisation']->name }}</a>@if ($row['organisation']->personal)<span class="text-fg-muted"> · personal</span>@endif</td>
                            <td class="px-3 py-2.5 text-right font-mono max-[22em]:px-1.5 tabular-nums text-fg">{{ $money($row['cost']) }}</td>
                            <td class="px-5 py-2.5 text-right font-mono max-[22em]:pl-1.5 max-[22em]:pr-4 tabular-nums text-fg-muted">{{ $money($row['last']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-lifna::table>
        @endif
    </x-lifna::card>
</x-layouts.app>
