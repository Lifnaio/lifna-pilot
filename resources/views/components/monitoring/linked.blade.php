@props(['finding'])
@if ($finding->task)
    <a href="{{ route('projects.tasks.show', [$finding->task->project_id, $finding->task]) }}" class="font-medium text-fg underline-offset-2 hover:underline">{{ Str::limit($finding->task->title, 48) }}</a>
    <span class="block text-xs text-fg-muted">{{ $finding->task->statusLabel() }}</span>
@elseif ($finding->taskStarted)
    <span class="text-xs text-fg-muted">A task you can't open</span>
@endif
@if ($finding->ticket)
    <span class="block"><x-lifna::link :href="$finding->ticket['url']" external subtle>{{ $finding->ticket['id'] }}</x-lifna::link></span>
@endif
@if (! $finding->taskStarted && ! $finding->ticket)
    <span class="text-xs text-fg-muted">None</span>
@endif
