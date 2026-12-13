@php($status = $comment->status)
<div @class([
    'mt-3 overflow-hidden rounded-2xl ring-2',
    'ring-purple-300' => $status === 'proposed',
    'ring-emerald-300' => $status === 'posted',
    'ring-slate-200 opacity-70' => $status === 'superseded',
])>
    <div @class([
        'flex flex-wrap items-center gap-2 px-4 py-2.5 text-sm',
        'bg-purple-50 text-purple-900' => $status === 'proposed',
        'bg-emerald-50 text-emerald-900' => $status === 'posted',
        'bg-slate-50 text-slate-600' => $status === 'superseded',
    ])>
        <iconify-icon icon="lucide:message-square-quote"></iconify-icon>
        <span class="font-semibold">Comment for {{ $task->external_id }}</span>
        <span>·</span>
        <span>
            @switch($status)
                @case('proposed') Draft, not posted yet @break
                @case('posted') Posted by {{ $comment->poster?->name ?? 'a former member' }} {{ $comment->posted_at?->diffForHumans() }} @break
                @default Replaced by a newer draft
            @endswitch
        </span>
    </div>

    @if ($status === 'proposed' && $canApprove)
        <form method="POST" action="{{ route('projects.tasks.jira-comments.post', [$project, $task, $comment]) }}" class="bg-white">
            @csrf
            <label for="jira-comment-{{ $comment->id }}" class="sr-only">Comment to post on {{ $task->external_id }}</label>
            <textarea id="jira-comment-{{ $comment->id }}" name="body" rows="8" maxlength="20000" required
                class="block w-full border-0 px-4 py-3 text-sm leading-relaxed text-slate-800 focus:ring-0">{{ old('body', $comment->body) }}</textarea>
            <div class="flex flex-wrap items-center gap-3 border-t border-slate-100 bg-slate-50 px-4 py-3">
                <x-lifna::button size="sm" icon="lucide:send" onclick="return confirm('Post this comment to {{ $task->external_id }} as you? It is added as an internal note.')">Post to Jira</x-lifna::button>
                <p class="text-xs text-slate-500">Edit it first if you like. It's posted as you, as an internal note on service desk tickets.</p>
            </div>
        </form>
    @else
        <div class="whitespace-pre-line bg-white px-4 py-3 text-sm leading-relaxed text-slate-800">{{ $status === 'posted' ? $comment->posted_body : $comment->body }}</div>
        @if ($status === 'proposed')
            <p class="border-t border-slate-100 bg-slate-50 px-4 py-3 text-xs text-slate-500">Waiting for someone who can approve plans to review and post it.</p>
        @endif
    @endif
</div>
