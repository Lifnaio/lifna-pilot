{{-- A note between people. Styled apart from agent messages because the agent never reads it. --}}
<div class="flex gap-3" data-task-note>
    <x-avatar :user="$note->author" class="h-8 w-8 rounded-full bg-warning-soft text-xs font-semibold text-warning-fg" />
    <div class="min-w-0 flex-1">
        <p class="text-xs text-fg-muted"><span class="font-medium text-fg-muted">{{ $note->author?->name ?? 'A former member' }}</span> · note to {{ collect($note->mentioned_user_ids)->map(fn ($id) => $noteNames[$id] ?? 'a former member')->join(', ', ' and ') }} · {{ $note->created_at->diffForHumans() }}</p>
        <div class="mt-1 whitespace-pre-line rounded-card rounded-tl-sm bg-warning-soft px-4 py-3 text-sm text-fg ring-1 ring-warning-line">{!! $note->bodyHtml(collect($note->mentioned_user_ids)->map(fn ($id) => $noteNames[$id] ?? null)->filter()->all()) !!}</div>
        <p class="mt-1 flex items-center gap-1 text-[11px] text-fg-subtle"><iconify-icon icon="lucide:eye-off"></iconify-icon> Only people see notes. The agent doesn't.</p>
    </div>
</div>
