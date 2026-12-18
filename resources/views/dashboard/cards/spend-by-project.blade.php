<x-lifna::card title="Spend by project" :subtitle="now()->format('F').' so far'" padding="p-0" data-spend-by-project>
    @php($top = max(0.01, (float) ($spend['projects']->max('cost') ?? 0)))
    @forelse ($spend['projects'] as $row)
        <div class="border-t border-slate-100 px-5 py-3 first:border-t-0">
            <div class="flex items-center justify-between gap-3 text-sm">
                <span class="truncate font-medium text-slate-800">{{ $row['label'] ?? 'Deleted project' }}</span>
                <span class="text-slate-600" data-project-spend>{{ $money($row['cost']) }}</span>
            </div>
            <div class="mt-1.5 h-1.5 rounded-full bg-slate-100">
                <div class="h-1.5 rounded-full bg-purple-500" style="width: {{ round(100 * $row['cost'] / $top) }}%"></div>
            </div>
        </div>
    @empty
        <p class="px-5 pb-5 text-sm text-slate-500">No AI spend yet this month.</p>
    @endforelse
    <div class="border-t border-slate-100 px-5 py-3">
        <a href="{{ route('reports.spend') }}" class="inline-flex items-center gap-1 text-sm font-medium text-purple-700 hover:text-purple-800">Usage and spend <iconify-icon icon="lucide:arrow-right"></iconify-icon></a>
    </div>
</x-lifna::card>
