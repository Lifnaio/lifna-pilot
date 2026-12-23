{{-- A note between people. Marked apart from messages to the agent because the agent never reads it. --}}
<x-task.message :author="$note->author?->name ?? 'A former member'" :user="$note->author" :time="$note->created_at->diffForHumans()" data-task-note :data-message="'note-'.$note->id">
    <x-slot:meta>note to {{ collect($note->mentioned_user_ids)->map(fn ($id) => $noteNames[$id] ?? 'a former member')->join(', ', ' and ') }}</x-slot:meta>
    <div class="whitespace-pre-line break-words border-l-2 border-line-strong pl-3">{!! $note->bodyHtml(collect($note->mentioned_user_ids)->map(fn ($id) => $noteNames[$id] ?? null)->filter()->all()) !!}</div>
    <p class="mt-1 flex items-center gap-1 text-xs text-fg-muted"><iconify-icon icon="lucide:eye-off" aria-hidden="true"></iconify-icon> Only people see notes. The agent doesn't.</p>
</x-task.message>
