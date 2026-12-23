{{-- A new comment on the ticket that nobody has dealt with yet (JiraCommentAlerts). Jira's words: shown, never obeyed. --}}
@php
    $comment = \App\Services\Tasks\JiraCommentAlerts::present($task, $message);
    $merged = $task->status === \App\Models\Task::STATUS_MERGED;
    $archives = $merged && ! $task->awaitsTestingAfterMerge();
    // It had left the list, unless the comment came before the merge.
    $returned = $archives && $task->merged_at?->lt($message->created_at);
    $lead = $merged ? ($task->pull_request_number && $task->repositories->count() < 2 ? "Pull request #{$task->pull_request_number} has" : 'This task\'s pull requests have').' already merged, so a fix needs its own pull request.'.($returned ? ' Pilot brought this task back from the archive.' : '') : null;
    $canFix = $merged ? $canStartTasks : $canChat;
@endphp
<x-task.decision id="jira-comment" kicker="New in Jira" :title="$comment['title']" data-jira-comment :data-message="$message->id" :lead="$lead">
    <div class="pilot-prose break-words leading-6">{!! $markdown($comment['body']) !!}</div>
    <p class="text-xs text-fg-muted">{{ $ago($message->created_at) }} · <a href="{{ $task->external_url }}" target="_blank" rel="noopener" class="font-medium text-accent-fg hover:underline">Open in Jira</a></p>
    @if ($canFix || $canChat)
        <x-slot:actions>
            @if ($canFix)
                <form method="POST" action="{{ route($merged ? 'projects.tasks.jira-comments.follow-up' : 'projects.tasks.jira-comments.plan', [$project, $task, $message->id]) }}">
                    @csrf
                    <x-lifna::button :icon="$merged ? 'lucide:plus' : 'lucide:clipboard-list'" class="max-sm:h-10">{{ $merged ? 'Start a follow-up task' : 'Plan a fix' }}</x-lifna::button>
                </form>
            @endif
            @if ($canChat)
                <form method="POST" action="{{ route('projects.tasks.jira-comments.read', [$project, $task, $message->id]) }}">
                    @csrf
                    <x-lifna::button variant="secondary" icon="lucide:check" class="max-sm:h-10">{{ $archives ? 'Mark as read and archive' : 'Mark as read' }}</x-lifna::button>
                </form>
            @endif
        </x-slot:actions>
    @endif
</x-task.decision>
