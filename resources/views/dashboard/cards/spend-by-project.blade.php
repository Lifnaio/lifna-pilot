<x-lifna::card :level="2" title="Spend by group" :subtitle="now()->format('F').' so far'" padding="p-0" data-spend-by-project>
    @php($top = max(0.01, (float) ($spend['projects']->max('cost') ?? 0)))
    @forelse ($spend['projects'] as $row)
        <div class="border-t border-line px-5 py-3 first:border-t-0">
            <div class="flex items-center justify-between gap-3 text-sm">
                <span class="truncate font-medium text-fg">{{ $row['label'] ?? 'Deleted group' }}</span>
                <span class="text-fg-muted" data-project-spend>{{ $money($row['cost']) }}</span>
            </div>
            <div class="mt-1.5 h-1.5 rounded-full bg-subtle">
                <div class="h-1.5 rounded-full bg-accent" style="width: {{ round(100 * $row['cost'] / $top) }}%"></div>
            </div>
        </div>
    @empty
        <p class="px-5 pb-5 text-sm text-fg-muted">No AI spend yet this month.</p>
    @endforelse
    <div class="border-t border-line px-5 py-3">
        <a href="{{ route('reports.spend') }}" class="inline-flex items-center gap-1 text-sm font-medium text-accent-fg hover:text-fg">Usage and spend <iconify-icon icon="lucide:arrow-right"></iconify-icon></a>
    </div>
</x-lifna::card>
