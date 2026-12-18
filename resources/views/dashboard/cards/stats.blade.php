<div class="grid grid-cols-2 gap-4" data-stats>
    <x-lifna::card padding="p-5">
        <p class="text-xs font-medium text-slate-500">Tasks in progress</p>
        <p class="mt-1 text-2xl font-semibold text-slate-900" data-stat="active">{{ $stats['active'] }}</p>
        @if ($stats['overnight'])
            <p class="mt-1 flex items-center gap-1 text-xs text-indigo-700"><iconify-icon icon="lucide:moon"></iconify-icon> {{ $stats['overnight'] }} planning overnight</p>
        @endif
    </x-lifna::card>
    <x-lifna::card padding="p-5">
        <p class="text-xs font-medium text-slate-500">Pull requests open</p>
        <p class="mt-1 text-2xl font-semibold text-slate-900" data-stat="pull-requests">{{ $stats['pull_requests'] }}</p>
    </x-lifna::card>
    <x-lifna::card padding="p-5">
        <p class="text-xs font-medium text-slate-500">Merged this month</p>
        <p class="mt-1 text-2xl font-semibold text-slate-900" data-stat="merged">{{ $stats['merged'] }}</p>
    </x-lifna::card>
    @if ($spend)
        <a href="{{ route('reports.spend') }}" class="block rounded-xl border border-slate-200 bg-white p-5 shadow-sm shadow-slate-200/50 hover:border-purple-200">
            <p class="text-xs font-medium text-slate-500">AI spend this month</p>
            <p class="mt-1 text-2xl font-semibold text-slate-900" data-stat="spend">{{ $money($spend['month']) }}</p>
            @if ($spend['budget'])
                <p class="mt-1 text-xs text-slate-500">of {{ $money($spend['budget']) }} budget</p>
            @endif
        </a>
    @endif
</div>
