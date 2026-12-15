{{-- A note between people. Styled apart from agent messages because the agent never reads it. --}}
<div class="flex gap-3" data-task-note>
    <span class="flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-full bg-amber-100 text-xs font-semibold text-amber-800">{{ mb_strtoupper(mb_substr($note->author?->name ?? '?', 0, 1)) }}</span>
    <div class="min-w-0 flex-1">
        <p class="text-xs text-slate-500"><span class="font-medium text-slate-700">{{ $note->author?->name ?? 'A former member' }}</span> · note to {{ collect($note->mentioned_user_ids)->map(fn ($id) => $noteNames[$id] ?? 'a former member')->join(', ', ' and ') }} · {{ $note->created_at->diffForHumans() }}</p>
        <div class="mt-1 whitespace-pre-line rounded-2xl rounded-tl-sm bg-amber-50 px-4 py-3 text-sm text-slate-800 ring-1 ring-amber-200">{!! $note->bodyHtml(collect($note->mentioned_user_ids)->map(fn ($id) => $noteNames[$id] ?? null)->filter()->all()) !!}</div>
        <p class="mt-1 flex items-center gap-1 text-[11px] text-slate-400"><iconify-icon icon="lucide:eye-off"></iconify-icon> Only people see notes. The agent doesn't.</p>
    </div>
</div>
