{{-- New comments on the ticket aren't reaching the task (JiraCommentAlerts::unreadable). --}}
<x-task.decision id="jira-unreadable" kicker="Jira" title="Pilot can't read comments on {{ $task->external_id }}" data-jira-unreadable
    :lead="$jiraUnreadable['text'].($task->jira_comments_read_at ? ' Pilot last read them '.$ago($task->jira_comments_read_at).'.' : '').' It catches up on anything it missed once it can read them again.'">
    @if ($jiraUnreadable['action'])
        <x-slot:actions>
            <x-lifna::button :href="route('settings.jira')" icon="lucide:link" class="max-sm:h-10">{{ $jiraUnreadable['action'] }}</x-lifna::button>
        </x-slot:actions>
    @endif
</x-task.decision>
