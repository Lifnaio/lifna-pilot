{{-- A hand-over between people (TaskActivity), as one quiet line in the conversation. --}}
<p class="flex min-h-10 items-center gap-2.5 py-1 text-sm text-fg-muted" data-activity-line>
    <span class="flex h-5 w-5 flex-shrink-0 items-center justify-center" aria-hidden="true"><iconify-icon icon="lucide:corner-down-right" class="text-sm"></iconify-icon></span>
    <span class="min-w-0">{{ $line['text'] }} <span class="text-xs">· {{ $line['at']->diffForHumans() }}</span></span>
</p>
