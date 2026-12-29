{{-- The page in four numbers. The first three jump to their lists below, so each says whose tasks it counts. --}}
@php
    $summary = [
        ['needs-you', 'Needs you', $dashboard['waitingCount'], 'yours', '#needs-you'],
        ['working', 'Pilot is working', $dashboard['workingCount'], 'across the team', '#working'],
        ['with-others', 'With someone else', $dashboard['withOthersCount'], 'across the team', '#with-others'],
        ['pull-requests', 'Pull requests open', $dashboard['stats']['pull_requests'], 'across the team', null],
    ];
@endphp
<ul class="grid grid-cols-2 overflow-hidden rounded-card border border-line bg-surface shadow-surface sm:grid-cols-4 [&>*]:-ml-px [&>*]:-mt-px [&>*]:border-l [&>*]:border-t [&>*]:border-line" aria-label="Summary" data-summary>
    @foreach ($summary as [$key, $label, $count, $whose, $target])
        <li class="relative px-4 py-3 {{ $target ? 'transition-colors hover:bg-subtle' : '' }}">
            <p class="text-xs text-fg-muted">
                @if ($target)
                    <a href="{{ $target }}" class="after:absolute after:inset-0 focus-visible:outline-none focus-visible:after:outline focus-visible:after:outline-2 focus-visible:after:-outline-offset-2 focus-visible:after:outline-accent">{{ $label }}</a>
                @else
                    {{ $label }}
                @endif
            </p>
            <p class="mt-1 flex flex-wrap items-baseline gap-x-2">
                <span class="font-mono text-lg font-medium tabular-nums tracking-tight text-fg" data-stat="{{ $key }}">{{ $count }}</span>
                <span class="text-xs text-fg-muted">{{ $whose }}</span>
            </p>
            @if ($key === 'working' && $dashboard['stats']['overnight'])
                <p class="mt-0.5 flex items-center gap-1 text-xs text-fg-muted"><iconify-icon icon="lucide:moon" aria-hidden="true"></iconify-icon> {{ $dashboard['stats']['overnight'] }} planning overnight</p>
            @endif
        </li>
    @endforeach
</ul>
