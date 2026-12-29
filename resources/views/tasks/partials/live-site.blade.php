@php
    $logsHint = $logsNotSetUp !== null
        ? $logsNotSetUp.' is connected for the team, but '.$task->repository->full_name.' has no log filters saved, so the agent can\'t search its error logs.'
        : null;
@endphp
@if ($liveSite !== null)
    @php
        $repository = $task->repository;
        $what = implode(' and ', array_filter([
            $repository->log_provider !== null ? 'search its error logs' : null,
            $repository->watch_site ? 'read what site watching has seen' : null,
        ]));
    @endphp
    <x-task.details-card :title="$liveSiteLabel" data-live-site="{{ $liveSite ? 'on' : 'off' }}" collapsible :open="false" :summary="$liveSite ? 'On' : 'Off'">
        <div class="space-y-3 px-3.5 py-3 text-sm">
            <p class="flex items-center gap-2 text-fg">
                <x-lifna::status-dot :tone="$liveSite ? 'success' : 'neutral'" /> {{ $liveSite ? 'On for this task' : 'Off for this task' }}
            </p>
            <p class="text-fg-muted">{{ $liveSite ? 'The agent can' : 'Turned on, the agent can' }} {{ $what }} for {{ $repository->hosting_site_name ?? $repository->full_name }}.</p>
            @if ($canChat)
                <form method="POST" action="{{ route('projects.tasks.live-site', [$project, $task]) }}">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="live_site" value="{{ $liveSite ? 0 : 1 }}">
                    <x-lifna::button size="sm" :variant="$liveSite ? 'secondary' : 'primary'" :icon="$liveSite ? 'lucide:eye-off' : 'lucide:activity'">{{ ($liveSite ? 'Turn off ' : 'Turn on ').$liveSiteShortLabel }}</x-lifna::button>
                </form>
            @endif
            @include('tasks.partials.live-site-logs-hint')
            @if ($task->live_site === null)
                <p class="text-xs text-fg-muted">{{ $liveSite ? 'Turned on by the task\'s workflow.' : 'Off by default.' }}</p>
            @endif
        </div>
    </x-task.details-card>
@elseif ($logsHint !== null)
    <x-task.details-card title="Live server logs" data-live-site="not-set-up" collapsible :open="false" summary="Not set up">
        <div class="space-y-3 px-3.5 py-3 text-sm">
            <p class="flex items-center gap-2 text-fg">
                <x-lifna::status-dot tone="neutral" /> Not set up for this repository
            </p>
            @include('tasks.partials.live-site-logs-hint')
        </div>
    </x-task.details-card>
@endif
