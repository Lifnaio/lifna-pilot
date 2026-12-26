{{-- One panel split by hairlines, as <x-lifna::stats> does; kept local for the overnight note and the spend link.
     Every figure is team-wide (tasks this person can open), and says so, unlike the personal lists above.
     With no tasks open, the two counts of open work are left out: they could only be zero. --}}
<div class="grid {{ $quiet && ! $spend ? 'grid-cols-1' : 'grid-cols-2' }} overflow-hidden rounded-card border border-line bg-surface shadow-surface [&>*:nth-child(even)]:border-l [&>*:nth-child(n+3)]:border-t [&>*]:border-line" data-stats>
    @unless ($quiet)
    <div class="px-4 py-3.5">
        <p class="text-xs text-fg-muted">Team tasks in progress</p>
        <p class="mt-1 font-mono text-lg font-medium tabular-nums tracking-tight text-fg" data-stat="active">{{ $stats['active'] }}</p>
        @if ($stats['overnight'])
            <p class="mt-0.5 flex items-center gap-1 text-2xs text-fg-subtle"><iconify-icon icon="lucide:moon"></iconify-icon> {{ $stats['overnight'] }} planning overnight</p>
        @endif
    </div>
    <div class="px-4 py-3.5">
        <p class="text-xs text-fg-muted">Team pull requests open</p>
        <p class="mt-1 font-mono text-lg font-medium tabular-nums tracking-tight text-fg" data-stat="pull-requests">{{ $stats['pull_requests'] }}</p>
    </div>
    @endunless
    <div class="px-4 py-3.5">
        <p class="text-xs text-fg-muted">Team merges this month</p>
        <p class="mt-1 font-mono text-lg font-medium tabular-nums tracking-tight text-fg" data-stat="merged">{{ $stats['merged'] }}</p>
    </div>
    @if ($spend)
        <a href="{{ route('reports.spend') }}" class="block px-4 py-3.5 transition-colors hover:bg-subtle">
            <p class="text-xs text-fg-muted">Estimated AI spend this month</p>
            <p class="mt-1 font-mono text-lg font-medium tabular-nums tracking-tight text-fg" data-stat="spend">{{ $money($spend['month']) }}</p>
            @if ($spend['budget'])
                <p class="mt-0.5 text-2xs text-fg-subtle">of {{ $money($spend['budget']) }} budget</p>
            @endif
        </a>
    @endif
</div>
