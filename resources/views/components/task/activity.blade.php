@props([
    'source', // "GitHub", "Jira"
    'icon',
    'time' => null,
    'summary' => null, // one line shown while folded
    'open' => false,
])
{{-- Activity from outside Pilot folds to one line: it is context, and the team's own messages and decisions come first. --}}
<details {{ $attributes->merge(['class' => 'group/activity border-y border-line']) }} @if ($open) open @endif>
    <summary class="flex min-h-10 cursor-pointer list-none items-center gap-2 py-1.5 text-sm [&::-webkit-details-marker]:hidden">
        <iconify-icon icon="lucide:chevron-right" class="flex-shrink-0 text-sm text-fg-muted transition-transform group-open/activity:rotate-90" aria-hidden="true"></iconify-icon>
        <iconify-icon icon="{{ $icon }}" class="flex-shrink-0 text-base text-fg-muted" aria-hidden="true"></iconify-icon>
        <span class="flex-shrink-0 font-medium text-fg">{{ $source }}</span>
        <span class="min-w-0 flex-1 truncate text-fg-muted group-open/activity:invisible">{{ $summary }}</span>
        @if ($time)
            <span class="flex-shrink-0 text-xs text-fg-muted">{{ $time }}</span>
        @endif
    </summary>
    <div class="pilot-prose pb-3 pl-6 text-sm leading-6 text-fg">{{ $slot }}</div>
</details>
