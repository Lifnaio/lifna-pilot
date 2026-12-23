@php
    $status = $comment->status;
    [$tone, $label] = match ($status) {
        'proposed' => ['warning', 'Draft, not posted yet'],
        'posted' => ['success', 'Posted'],
        // The newest draft was dropped rather than replaced when its task finished without a comment, or went back to a plan.
        default => ['neutral', $comment->is($jiraComments->last()) ? 'Not posted' : 'Replaced by a newer draft'],
    };
@endphp
<section class="mt-3 rounded-card border border-line bg-surface shadow-surface" aria-label="Comment for {{ $task->external_id }}" data-jira-comment="{{ $status }}">
    <header class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-3">
        <h3 class="text-sm font-semibold text-fg">Comment for {{ $task->external_id }}</h3>
        <x-lifna::badge :tone="$tone">{{ $label }}</x-lifna::badge>
        @if ($status === 'posted')
            <p class="text-xs text-fg-muted">Posted by {{ $comment->poster?->name ?? 'a former member' }} {{ $comment->posted_at?->diffForHumans() }}</p>
        @endif
    </header>

    @if ($status === 'proposed' && $canApprove)
        <form method="POST" action="{{ route('projects.tasks.jira-comments.post', [$project, $task, $comment]) }}">
            @csrf
            <div class="border-t border-line px-4 py-3">
                <label for="jira-comment-{{ $comment->id }}" class="sr-only">Comment to post on {{ $task->external_id }}</label>
                <x-lifna::textarea id="jira-comment-{{ $comment->id }}" name="body" rows="8" maxlength="20000" required>{{ old('body', $comment->body) }}</x-lifna::textarea>
            </div>
            <div class="sticky bottom-0 z-10 flex flex-wrap items-center gap-3 rounded-b-card border-t border-line bg-surface px-4 py-3">
                <x-lifna::button size="sm" icon="lucide:send" class="max-sm:h-10" data-confirm="Post this comment to {{ $task->external_id }} as you? It is added as an internal note.">Post to Jira</x-lifna::button>
                {{-- Only in place of a rejected plan: a support ticket's comment is what its task is for. --}}
                @if ($inPlaceOfPlan = $task->takesCommentInsteadOfPlan())
                    <x-lifna::button size="sm" variant="ghost" class="max-sm:h-10" :formaction="route('projects.tasks.plans.finish', [$project, $task, $latestPlanId])" formnovalidate data-finish-without-comment>Finish without posting</x-lifna::button>
                @endif
                <p @class(['text-xs text-fg-muted', 'w-full' => $inPlaceOfPlan])>Edit it first if you like. It's posted as you, as an internal note on service desk tickets.</p>
            </div>
        </form>
    @else
        <div class="whitespace-pre-line border-t border-line px-4 py-3 text-sm leading-6 text-fg">{{ $status === 'posted' ? $comment->posted_body : $comment->body }}</div>
        @if ($status === 'proposed')
            <p class="border-t border-line px-4 py-3 text-xs text-fg-muted">Waiting for someone who can approve plans to review and post it.</p>
        @endif
    @endif
</section>
