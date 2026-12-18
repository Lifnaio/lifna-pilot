<x-lifna::chart-panel :columns="1">
    <x-lifna::chart type="bar" title="AI spend" height="h-20"
        :series="[['label' => 'Spend', 'values' => array_column($spend['daily'], 'cost'), 'tone' => 'purple']]"
        :labels="array_map(fn ($day) => \Illuminate\Support\Carbon::parse($day['date'])->format('D j M'), $spend['daily'])"
        :stats="[['label' => now()->format('F').' so far', 'value' => $money($spend['month'])]]"
        :format="$money"
        description="Daily AI spend this month. Usage and spend has the full figures." />
    <x-slot:footer>
        @if ($spend['budget'])
            <x-lifna::usage-meter class="w-full" label="Monthly budget" :used="$spend['month']" :quota="$spend['budget']" :unit="\App\Services\Reports\AiCurrency::code()" :decimals="2" />
        @endif
        <a href="{{ route('reports.spend') }}" class="inline-flex items-center gap-1 font-medium text-purple-700 hover:text-purple-800">Usage and spend <iconify-icon icon="lucide:arrow-right"></iconify-icon></a>
    </x-slot:footer>
</x-lifna::chart-panel>
